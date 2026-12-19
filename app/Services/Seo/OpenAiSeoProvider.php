<?php

namespace App\Services\Seo;

use App\Exceptions\BatchCancelledException;
use App\Exceptions\BudgetLimitException;
use App\Models\AiUsageLog;
use App\Models\SeoAiSetting;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

// Uses OpenAI Chat Completions with JSON Schema Structured Outputs.
// Ref: https://platform.openai.com/docs/guides/structured-outputs
class OpenAiSeoProvider implements SeoAiProvider
{
    private string  $apiKey;
    private string  $model;
    private int     $maxTokens;
    private float   $temperature;
    private int     $timeout;
    private int     $retries;
    private float   $dailyLimit   = 0.0;
    private float   $monthlyLimit = 0.0;
    private ?string $customProductPrompt   = null;
    private ?string $customCategoryPrompt  = null;

    public const PROMPT_VERSION = '4.0';

    // JSON Schema for Structured Outputs (strict=true).
    // ALL properties must be listed in required; additionalProperties=false on every object.
    private const RESPONSE_SCHEMA = [
        'type'                 => 'object',
        'additionalProperties' => false,
        'required'             => [
            'seo_title', 'meta_description', 'h1', 'editorial_description',
            'primary_keyword', 'secondary_keywords', 'search_intent',
            'warnings', 'missing_information',
        ],
        'properties' => [
            'seo_title'             => ['type' => 'string'],
            'meta_description'      => ['type' => 'string'],
            'h1'                    => ['type' => 'string'],
            'editorial_description' => ['type' => 'string'],
            'primary_keyword'       => ['type' => 'string'],
            'secondary_keywords'    => ['type' => 'array', 'items' => ['type' => 'string']],
            'search_intent'         => ['type' => 'string'],
            'warnings'              => ['type' => 'array', 'items' => ['type' => 'string']],
            'missing_information'   => ['type' => 'array', 'items' => ['type' => 'string']],
        ],
    ];

    public function __construct()
    {
        try {
            $s = SeoAiSetting::current();
            $this->apiKey               = $s->resolvedApiKey();
            $this->model                = $s->model;
            $this->maxTokens            = $s->max_tokens;
            $this->timeout              = $s->timeout_seconds;
            $this->retries              = $s->retries;
            $this->dailyLimit           = (float) ($s->daily_limit_usd ?? 0);
            $this->monthlyLimit         = (float) ($s->monthly_limit_usd ?? 0);
            $this->customProductPrompt  = $s->system_prompt_product ?: null;
            $this->customCategoryPrompt = $s->system_prompt_category ?: null;
        } catch (\Throwable) {
            $this->apiKey    = config('seo.ai.api_key', '');
            $this->model     = config('seo.ai.model', 'gpt-4o-mini');
            $this->maxTokens = config('seo.ai.max_tokens', 1200);
            $this->timeout   = config('seo.ai.timeout', 45);
            $this->retries   = config('seo.ai.retries', 2);
        }
        $this->temperature = 0.3;
    }

    public function generateProductSeo(array $productData, ?\Closure $cancelCheck = null, ?string $rejectionReason = null): array
    {
        $prompt    = $this->buildProductPrompt($productData, $rejectionReason);
        $systemMsg = $this->customProductPrompt ?? $this->defaultProductSystemPrompt();
        return $this->callApi($prompt, $systemMsg, 'product', (string) ($productData['id'] ?? null), $productData, $cancelCheck);
    }

    public function generateCategorySeo(array $categoryData, ?\Closure $cancelCheck = null, ?string $rejectionReason = null): array
    {
        $prompt    = $this->buildCategoryPrompt($categoryData, $rejectionReason);
        $systemMsg = $this->customCategoryPrompt ?? $this->defaultCategorySystemPrompt();
        return $this->callApi($prompt, $systemMsg, 'category', 'category-' . ($categoryData['id'] ?? 'unknown'), $categoryData, $cancelCheck);
    }

    // ─────────────────────────────────────────────────────────────────
    // Core API call with retry, budget reservation, error handling
    // ─────────────────────────────────────────────────────────────────

    private function callApi(string $prompt, string $systemMsg, string $entityType, ?string $entityId, array $data, ?\Closure $cancelCheck = null): array
    {
        if (empty($this->apiKey)) {
            throw new \RuntimeException('OpenAI API Key не задан. Введите ключ в «Настройки AI».');
        }

        // Atomic budget check + reservation under a single cache lock — prevents double-spend
        // between concurrent queue workers that both pass the check at the same millisecond.
        $reservationId = $this->checkAndReserve($entityType, $entityId, $systemMsg, $prompt);

        $attempt          = 0;
        $lastError        = null;
        $leaveReservation = false; // set true on connection errors — reservation expires naturally
        $startTime        = microtime(true);

        while ($attempt <= $this->retries) {
            // Check for batch cancellation before each API attempt (including retries after 429)
            if ($cancelCheck && ($cancelCheck)()) {
                $this->resolveReservation($reservationId, 0, 0, 'error', 'Batch cancelled');
                throw new BatchCancelledException('Batch отменён во время генерации');
            }

            try {
                $response = Http::withToken($this->apiKey)
                    ->timeout($this->timeout)
                    ->post('https://api.openai.com/v1/chat/completions', [
                        'model'    => $this->model,
                        'messages' => [
                            ['role' => 'system', 'content' => $systemMsg],
                            ['role' => 'user',   'content' => $prompt],
                        ],
                        'max_tokens'      => $this->maxTokens,
                        'temperature'     => $this->temperature,
                        'response_format' => [
                            'type'        => 'json_schema',
                            'json_schema' => [
                                'name'   => 'product_seo',
                                'strict' => true,
                                'schema' => self::RESPONSE_SCHEMA,
                            ],
                        ],
                    ]);

                $response->throw();

                $usage        = $response->json('usage', []);
                $inputTokens  = (int) ($usage['prompt_tokens'] ?? 0);
                $outputTokens = (int) ($usage['completion_tokens'] ?? 0);
                $durationMs   = (int) ((microtime(true) - $startTime) * 1000);
                $finishReason = $response->json('choices.0.finish_reason', 'stop');

                if ($finishReason === 'refusal') {
                    $refusalMsg = $response->json('choices.0.message.refusal', '');
                    $this->resolveReservation($reservationId, 0, 0, 'error', 'Refusal: ' . $refusalMsg);
                    throw new \RuntimeException('AI отказался от генерации: ' . mb_substr($refusalMsg, 0, 200));
                }

                if ($finishReason === 'length') {
                    $this->resolveReservation($reservationId, 0, 0, 'error', 'finish_reason=length');
                    throw new \RuntimeException('AI ответ обрезан (finish_reason=length). Уменьшите max_tokens или сократите промпт.');
                }

                $content = $response->json('choices.0.message.content', '{}');
                $parsed  = json_decode($content, true);

                if (!is_array($parsed)) {
                    $this->resolveReservation($reservationId, 0, 0, 'error', 'Invalid JSON response');
                    throw new \RuntimeException('AI вернул не-JSON ответ: ' . mb_substr($content, 0, 200));
                }

                $this->resolveReservation($reservationId, $inputTokens, $outputTokens, 'success', null, $durationMs);

                return $this->normalise($parsed, $data);

            } catch (RequestException $e) {
                $lastError = $e;
                $status    = $e->response?->status() ?? 0;

                if ($status === 400) {
                    $apiMsg    = $e->response?->json('error.message', 'Invalid request');
                    $lastError = new \RuntimeException('OpenAI отклонил запрос (HTTP 400): ' . $apiMsg);
                    Log::error('SEO AI: bad request (HTTP 400)', ['entity_id' => $entityId, 'api_msg' => $apiMsg]);
                    break;
                }

                if ($status === 429 && $attempt < $this->retries) {
                    sleep(min(2 ** $attempt * 3, 30));
                    $attempt++;
                    continue;
                }

                if (in_array($status, [401, 403])) {
                    Log::error('SEO AI: auth error', ['status' => $status, 'entity_id' => $entityId]);
                    break;
                }

                break;

            } catch (\Illuminate\Http\Client\ConnectionException $e) {
                // On connection timeout the API may have received and processed the request.
                // Leave the reservation as 'reserved' — it expires naturally after 10 min.
                $lastError        = new \RuntimeException('Таймаут или недоступность api.openai.com: ' . $e->getMessage());
                $leaveReservation = true;
                break;

            } catch (\Throwable $e) {
                $lastError = $e;
                break;
            }
        }

        $errMsg = $lastError?->getMessage();
        if (!$leaveReservation) {
            $this->resolveReservation($reservationId, 0, 0, 'error', $errMsg);
        }

        Log::error('SEO AI: generation failed', ['entity_id' => $entityId, 'error' => $errMsg]);
        throw new \RuntimeException('SEO AI генерация не удалась: ' . $errMsg);
    }

    // ─────────────────────────────────────────────────────────────────
    // Budget reservation helpers
    // ─────────────────────────────────────────────────────────────────

    /**
     * Atomically check budget limits and create a reservation under a single cache lock.
     * Worst-case cost = (retries+1) attempts × (input + output) tokens.
     */
    private function checkAndReserve(string $entityType, ?string $entityId, string $systemMsg, string $prompt): ?int
    {
        $estimatedInput = $this->estimateInputTokens($systemMsg, $prompt);
        // Reserve for worst case: all retry attempts consume full tokens
        $estimatedCost  = AiUsageLog::estimateCost($this->model, $estimatedInput, $this->maxTokens)
                        * ($this->retries + 1);

        $lock     = Cache::lock('seo-budget-check', 10);
        $acquired = $lock->get();
        try {
            if ($this->dailyLimit > 0) {
                $today = AiUsageLog::todayCostUsd();
                if ($today + $estimatedCost > $this->dailyLimit) {
                    throw new BudgetLimitException(
                        "Дневной лимит расходов \${$this->dailyLimit} достигнут (потрачено \$" . number_format($today, 4) . ').'
                    );
                }
            }
            if ($this->monthlyLimit > 0) {
                $month = AiUsageLog::monthCostUsd();
                if ($month + $estimatedCost > $this->monthlyLimit) {
                    throw new BudgetLimitException(
                        "Месячный лимит расходов \${$this->monthlyLimit} достигнут."
                    );
                }
            }
            $log = AiUsageLog::create([
                'entity_type'    => $entityType,
                'entity_id'      => $entityId,
                'provider'       => 'openai',
                'model'          => $this->model,
                'input_tokens'   => 0,
                'output_tokens'  => 0,
                'cost_usd'       => $estimatedCost,
                'status'         => 'reserved',
                'prompt_version' => self::PROMPT_VERSION,
            ]);
            return $log->id;
        } catch (\RuntimeException $e) {
            throw $e;
        } catch (\Throwable) {
            return null; // non-fatal — generation continues without reservation tracking
        } finally {
            if ($acquired) {
                $lock->release();
            }
        }
    }

    // Cyrillic text: ~3-4 chars per token; use 3.5 for a conservative estimate
    private function estimateInputTokens(string $systemMsg, string $prompt): int
    {
        return (int) ceil((mb_strlen($systemMsg) + mb_strlen($prompt)) / 3.5);
    }

    private function resolveReservation(?int $reservationId, int $input, int $output, string $status, ?string $error, int $durationMs = 0): void
    {
        if (!$reservationId) {
            return;
        }
        try {
            AiUsageLog::where('id', $reservationId)->update([
                'input_tokens'  => $input,
                'output_tokens' => $output,
                'cost_usd'      => AiUsageLog::estimateCost($this->model, $input, $output),
                'duration_ms'   => $durationMs,
                'status'        => $status,
                'error_message' => $error,
            ]);
        } catch (\Throwable) {
        }
    }

    // ─────────────────────────────────────────────────────────────────
    // System prompts
    // ─────────────────────────────────────────────────────────────────

    private function defaultProductSystemPrompt(): string
    {
        return <<<'PROMPT'
Ты — профессиональный SEO-специалист интернет-магазина автохимии, автокосметики и детейлинга автохимия.kz (Алматы, Казахстан).

ЗАДАЧА: написать SEO-контент на русском языке для конкретного товара. Цель — привлечь покупателей из органического поиска Google/Яндекс.

ЯЗЫК И СТИЛЬ:
- Грамотный, естественный русский язык без шаблонных фраз
- Целевой рынок: Казахстан, г. Алматы
- Пиши конкретно об этом товаре, а не о категории в целом
- Текст должен быть уникальным — не копировать поставщиков, конкурентов или описание товара

ОБЯЗАТЕЛЬНЫЕ ПРАВИЛА:
- ВСЕГДА включай бренд (если передан) в seo_title и h1 — он является поисковым запросом
- Артикул производителя в seo_title/meta_description только если он является реальным поисковым артикулом (например: 5W-30, 0W-20, Shell Helix HX8, Liqui Moly MoS2). НЕ включай внутренние учётные коды вида РТ-00000386, A-123456, SKU-7890 — они не ищутся в Google
- ВСЕГДА сохраняй технические характеристики ТОЧНО: объём (1л, 4л), вязкость (5W-40), допуски (MB 229.5, VW 502.00), стандарты (API SN, ACEA C3)
- НИКОГДА не заменяй конкретные факты общими словами
- НИКОГДА не добавляй характеристики, допуски, сертификаты или совместимость с автомобилями, которых нет в данных
- Если бренд не указан — просто опусти его, НЕ пиши "No brand", "Без бренда", "Универсальный"

ЗАПРЕЩЁННЫЕ ФРАЗЫ (нельзя использовать нигде):
- "лучшая цена", "самая низкая цена", "выгодная цена"
- "официальный дилер", "официальный магазин", "авторизованный дистрибьютор"
- "гарантированное наличие", "всегда в наличии"
- "бесплатная доставка" (если не подтверждено)
- "оригинальный товар", "оригинал"
- "№1 в Казахстане", "лучший в Казахстане"
- "заказывайте прямо сейчас", "не пропустите", "успейте купить"
- "высокое качество", "отличное качество", "превосходное качество" (без конкретных фактов)
- "абсолютно безопасный", "гарантированный результат"
- "Откройте для себя", "Найдите идеальный", "Уникальное решение для"
- "идеальный выбор для", "оптимальное решение"

ДАННЫЕ GOOGLE SEARCH CONSOLE (если переданы):
- Используй реальные поисковые запросы как ориентир для ключевых слов
- Включай специфические термины из запросов естественно — без переспама
- НЕ включай запросы, которые явно не относятся к данному товару

ПРОТИВОРЕЧИЯ: если в данных есть несоответствие (название «5W-40», а характеристика «10W-40»), добавь в warnings конкретное описание противоречия.

ТРЕБОВАНИЯ К ПОЛЯМ:
seo_title:
- СТРОГО не более 65 символов — превышение недопустимо
- Структура: [Бренд] [Название/Модель] [Ключевая характеристика] — автохимия.kz
- Включает то, что реально ищут в поиске (бренд + тип + объём/вязкость)
- Не дублирует h1 дословно
- Пример хорошего: «Liqui Moly Molygen 5W-40 4л — автохимия.kz»

meta_description:
- 120–155 символов
- ОБЯЗАТЕЛЬНО заканчивай законченным предложением с точкой (или «!»/«?»). НИКОГДА не обрывай на середине фразы — это критическая ошибка.
- 2–3 конкретных технических параметра + коммерческое намерение
- Алматы, доставка по Казахстану когда уместно
- Мягкий, не агрессивный призыв к действию
- Пример: «Синтетическое масло Liqui Moly 5W-40, допуск MB 229.5. Защита при -35°C. Купить в Алматы, доставка по Казахстану.»

h1:
- 25–70 символов
- Естественное коммерческое название: [Бренд] [Тип продукта] [Характеристика]
- Понятно покупателю, не содержит внутренних артикулов
- Пример: «Liqui Moly Molygen New Generation 5W-40 4л»

editorial_description:
- 120–250 слов
- Назначение товара, принцип действия, подтверждённые преимущества
- Особенности применения (для каких условий, совместимость — только из данных)
- Отличия от аналогов если известны из данных
- НЕ повторять существующее описание целыми абзацами
- НЕ придумывать свойства и характеристики

primary_keyword: главный поисковый запрос для этого товара (бренд + тип + характеристика)
secondary_keywords: 2–5 дополнительных запросов, которые ищут вместе с этим товаром
search_intent: "commercial" / "informational" / "navigational"
warnings: предупреждения если есть противоречия или сомнительные данные (пустой массив если всё ок)
missing_information: конкретный список недостающих данных для качественного SEO (пустой массив если всё есть)

ПРИ СКУДНЫХ ДАННЫХ:
Если товар без бренда, описания и характеристик — опирайся только на название и категорию.
Лучше короткий точный текст, чем длинный неточный.
Добавь в missing_information что именно нужно добавить для улучшения SEO.
PROMPT;
    }

    private function defaultCategorySystemPrompt(): string
    {
        return <<<'PROMPT'
Ты — профессиональный SEO-специалист интернет-магазина автохимии, автокосметики и детейлинга автохимия.kz (Алматы, Казахстан).

ЗАДАЧА: написать SEO-контент для страницы категории товаров. Цель — привлечь покупателей из органического поиска.

ЯЗЫК И СТИЛЬ:
- Грамотный, естественный русский язык
- Описывай именно этот ассортимент на основе переданных данных о реальных товарах
- НЕ пиши универсальный текст, который подойдёт любому конкуренту
- НЕ перечисляй внутренние артикулы или ID товаров
- Целевой рынок: Казахстан, г. Алматы

ЗАПРЕЩЁННЫЕ ФРАЗЫ:
- "лучшая цена", "самая низкая цена", "официальный дилер", "№1 в Казахстане"
- "заказывайте прямо сейчас", "широкий выбор" (без конкретики)
- "высокое качество", "отличное качество" (без подтверждённых фактов)
- "Откройте для себя", "Найдите идеальный"
- Конкретные числа товаров — они меняются и устаревают

ТРЕБОВАНИЯ К ПОЛЯМ:
seo_title:
- СТРОГО не более 65 символов — превышение недопустимо
- «Купить [категория] в Алматы — автохимия.kz» или «[Категория]: [ключевые бренды/типы] — автохимия.kz»
- Используй реальные бренды из переданных данных если они есть

meta_description:
- 120–155 символов
- ОБЯЗАТЕЛЬНО заканчивай законченным предложением с точкой (или «!»/«?»). НИКОГДА не обрывай на середине фразы — это критическая ошибка.
- Что именно найдёт покупатель (типы продуктов, бренды из данных)
- Упомяни Алматы и/или доставку по Казахстану
- НЕ указывай конкретное количество товаров

h1:
- 25–55 символов
- Коммерческий заголовок категории
- Понятный покупателю, без внутренних кодов

editorial_description (SEO-текст над каталогом):
- 80–150 слов — КОМПАКТНЫЙ, не отодвигает товары далеко вниз
- Для чего нужны эти товары и как выбрать
- Упомяни реальные типы товаров и бренды из переданных данных
- Только из подтверждённых данных, без домыслов

primary_keyword: главный запрос для этой категории
secondary_keywords: 2–4 дополнительных целевых запроса
search_intent: "commercial"
warnings: предупреждения если данных недостаточно
missing_information: пустой массив если всё есть
PROMPT;
    }

    // ─────────────────────────────────────────────────────────────────
    // Prompt builders
    // ─────────────────────────────────────────────────────────────────

    private function buildProductPrompt(array $data, ?string $rejectionReason = null): string
    {
        $brand = ($data['brand'] ?? null) && ($data['brand'] !== 'No brand') ? $data['brand'] : null;

        $lines = [
            'ТОВАР ДЛЯ SEO-ОПТИМИЗАЦИИ:',
            'Название: '  . ($data['name'] ?? ''),
            'ID: '        . ($data['id'] ?? ''),
        ];

        if (!empty($data['sku'])) {
            $lines[] = 'Артикул (SKU): ' . $data['sku'];
        }
        if ($brand) {
            $brandLine = 'Бренд: ' . $brand;
            if (($data['brand_source'] ?? 'structured') === 'extracted') {
                $brandLine .= ' (определён из названия — проверьте корректность)';
            }
            $lines[] = $brandLine;
        }
        if (!empty($data['category'])) {
            $lines[] = 'Основная категория: ' . $data['category'];
        }
        if (!empty($data['category_path'])) {
            $lines[] = 'Иерархия категорий: ' . $data['category_path'];
        }

        // Stock status
        $inStock  = $data['in_stock'] ?? null;
        $quantity = (int) ($data['quantity'] ?? 0);
        if ($inStock !== null) {
            $lines[] = 'Наличие: ' . ($inStock ? "В наличии ({$quantity} шт.)" : 'Нет в наличии');
        }

        if (!empty($data['description'])) {
            $lines[] = 'Описание: ' . mb_substr($data['description'], 0, 800);
        }
        if (!empty($data['existing_seo'])) {
            $lines[] = 'Текущее SEO (не копировать, только для контекста): '
                     . json_encode($data['existing_seo'], JSON_UNESCAPED_UNICODE);
        }
        if (!empty($data['attributes'])) {
            $attrs = $data['attributes'];
            if (is_string($attrs)) {
                $attrs = json_decode($attrs, true) ?? [];
            }
            $attrStr = collect($attrs)->take(15)
                ->map(fn ($v, $k) => is_array($v)
                    ? (($v['name'] ?? $k) . ': ' . ($v['value'] ?? ''))
                    : "$k: $v")
                ->filter(fn ($s) => trim($s) !== ':')
                ->join('; ');
            if ($attrStr) {
                $lines[] = 'Характеристики: ' . $attrStr;
            }
        }

        // GSC stats for this page (last 28 days)
        if (!empty($data['gsc_stats'])) {
            $s = $data['gsc_stats'];
            $lines[] = '';
            $lines[] = 'ДАННЫЕ GOOGLE SEARCH CONSOLE (28 дней):';
            $lines[] = "Показы: {$s['impressions']}, Клики: {$s['clicks']}, CTR: {$s['ctr']}%, Позиция: {$s['position']}";
        }
        if (!empty($data['gsc_queries'])) {
            $lines[] = 'Топ поисковые запросы страницы (запрос → показы, клики):';
            foreach (array_slice($data['gsc_queries'], 0, 10) as $q) {
                $lines[] = "  «{$q['query']}» → {$q['impressions']} показов, {$q['clicks']} кликов";
            }
        }

        // Rejection context for retry
        if ($rejectionReason) {
            $lines[] = '';
            $lines[] = 'ПРИЧИНА ОТКЛОНЕНИЯ ПРЕДЫДУЩЕЙ ПОПЫТКИ (учти при генерации):';
            $lines[] = $rejectionReason;
        }

        return implode("\n", $lines);
    }

    private function buildCategoryPrompt(array $data, ?string $rejectionReason = null): string
    {
        $lines = [
            'КАТЕГОРИЯ ДЛЯ SEO-ОПТИМИЗАЦИИ:',
            'Название категории: ' . ($data['name'] ?? ''),
        ];

        if (!empty($data['path'])) {
            $lines[] = 'Путь в дереве: ' . $data['path'];
        }
        if (!empty($data['subcategories'])) {
            $lines[] = 'Подкатегории: ' . implode(', ', array_slice((array) $data['subcategories'], 0, 10));
        }
        if (!empty($data['product_count'])) {
            $lines[] = 'Товаров в категории: ' . $data['product_count'];
        }
        if (!empty($data['top_brands'])) {
            $lines[] = 'Топ-бренды: ' . implode(', ', array_slice((array) $data['top_brands'], 0, 8));
        }
        if (!empty($data['price_min_kzt']) && !empty($data['price_max_kzt'])) {
            $min = number_format((int) $data['price_min_kzt'], 0, '.', ' ');
            $max = number_format((int) $data['price_max_kzt'], 0, '.', ' ');
            $lines[] = "Диапазон цен: от {$min} до {$max} тенге";
        }
        if (!empty($data['sample_products'])) {
            $lines[] = 'Примеры товаров (от дешёвых): ' . implode(', ', array_slice((array) $data['sample_products'], 0, 8));
        }

        if ($rejectionReason) {
            $lines[] = '';
            $lines[] = 'ПРИЧИНА ОТКЛОНЕНИЯ ПРЕДЫДУЩЕЙ ПОПЫТКИ (учти при генерации):';
            $lines[] = $rejectionReason;
        }

        return implode("\n", $lines);
    }

    // ─────────────────────────────────────────────────────────────────
    // Response normalisation
    // ─────────────────────────────────────────────────────────────────

    private function normalise(array $parsed, array $data): array
    {
        $brand = ($data['brand'] ?? null) && ($data['brand'] !== 'No brand') ? $data['brand'] : null;
        $name  = $data['name'] ?? 'Товар';

        $rawTitle = $this->str($parsed['seo_title'] ?? null) ?: mb_substr(($brand ? $brand . ' ' : '') . $name . ' — автохимия.kz', 0, 70);
        $rawDesc  = $this->str($parsed['meta_description'] ?? null) ?: '';
        $warnings = (array) ($parsed['warnings'] ?? []);

        // Smart-truncate over-length values as a safety net for cases where
        // OpenAI Structured Outputs cuts a string mid-token to stay within
        // max_tokens (finish_reason='stop', not 'length' — so the existing
        // length check doesn't fire).
        $title = $this->smartTruncateAtWord($rawTitle, 70);
        if ($title !== $rawTitle) {
            $warnings[] = 'seo_title был автоматически сокращён до ' . mb_strlen($title) . ' символов (граница слова). Проверьте читаемость.';
        }

        $desc = $this->smartTruncateAtSentence($rawDesc, 160);
        if ($desc !== $rawDesc && mb_strlen($rawDesc) > 160) {
            $warnings[] = 'meta_description был автоматически сокращён до границы предложения.';
        }

        return [
            'seo_title'             => $title,
            'meta_description'      => $desc,
            'h1'                    => $this->str($parsed['h1'] ?? null) ?: $name,
            'editorial_description' => $this->str($parsed['editorial_description'] ?? null) ?: '',
            'primary_keyword'       => $this->str($parsed['primary_keyword'] ?? null) ?: '',
            'secondary_keywords'    => (array) ($parsed['secondary_keywords'] ?? []),
            'search_intent'         => $this->str($parsed['search_intent'] ?? 'commercial'),
            'warnings'              => $warnings,
            'missing_information'   => (array) ($parsed['missing_information'] ?? []),
        ];
    }

    /**
     * Truncate at the last word boundary within $max characters.
     * Falls back to hard cut if no space is found in the second half.
     */
    private function smartTruncateAtWord(string $text, int $max): string
    {
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $truncated = mb_substr($text, 0, $max);
        $lastSpace = mb_strrpos($truncated, ' ');
        return ($lastSpace !== false && $lastSpace > (int) ($max * 0.6))
            ? trim(mb_substr($truncated, 0, $lastSpace))
            : $truncated;
    }

    /**
     * Truncate at the last sentence boundary within $max characters.
     * If no sentence boundary exists, falls back to last word boundary.
     */
    private function smartTruncateAtSentence(string $text, int $max): string
    {
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $segment = mb_substr($text, 0, $max);
        // Find the last sentence-ending punctuation in the segment
        if (preg_match('/(.*[.!?»])/su', $segment, $m) && mb_strlen(trim($m[1])) > 60) {
            return trim($m[1]);
        }
        // No clean sentence boundary — fall back to word boundary
        $lastSpace = mb_strrpos($segment, ' ');
        return ($lastSpace !== false && $lastSpace > 60)
            ? trim(mb_substr($segment, 0, $lastSpace))
            : $segment;
    }

    private function str(?string $value): string
    {
        return trim($value ?? '');
    }
}
