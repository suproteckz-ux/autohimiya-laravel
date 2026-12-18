<?php

namespace App\Services\Autopilot;

use App\Exceptions\BudgetLimitException;
use App\Models\AiUsageLog;
use App\Models\AutopilotOpportunity;
use App\Models\AutopilotSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AutopilotAiOptimizer
{
    public const PROMPT_VERSION = 'autopilot-1.0';

    // Separate JSON schema — includes action/skip fields not present in mass-generation schema
    private const RESPONSE_SCHEMA = [
        'type'                 => 'object',
        'additionalProperties' => false,
        'required'             => [
            'action', 'seo_title', 'meta_description', 'h1', 'editorial_description',
            'optimization_reason', 'query_integration', 'warnings', 'missing_information',
            'skip_reason',
        ],
        'properties' => [
            'action'               => ['type' => 'string', 'enum' => ['optimize', 'skip']],
            'skip_reason'          => ['type' => 'string'],
            'seo_title'            => ['type' => 'string'],
            'meta_description'     => ['type' => 'string'],
            'h1'                   => ['type' => 'string'],
            'editorial_description'=> ['type' => 'string'],
            'optimization_reason'  => ['type' => 'string'],
            'query_integration'    => ['type' => 'array', 'items' => ['type' => 'string']],
            'warnings'             => ['type' => 'array', 'items' => ['type' => 'string']],
            'missing_information'  => ['type' => 'array', 'items' => ['type' => 'string']],
        ],
    ];

    private string $model;
    private string $apiKey;
    private int    $maxTokens;
    private int    $timeout;
    private int    $retries;

    public function __construct(private AutopilotSetting $setting)
    {
        $this->model     = $setting->resolvedModel();
        $this->maxTokens = $setting->ai_max_tokens;
        $this->timeout   = $setting->ai_timeout_seconds;
        $this->retries   = $setting->ai_retries;

        try {
            $this->apiKey = \App\Models\SeoAiSetting::current()->resolvedApiKey();
        } catch (\Throwable) {
            $this->apiKey = config('seo.ai.api_key', '');
        }
    }

    /**
     * Generate autopilot SEO for the given opportunity.
     * When called from deduplication flow, pass merged scenarios/queries from sibling opportunities.
     */
    public function optimize(AutopilotOpportunity $opp, array $mergedScenarios = [], array $mergedQueries = []): array
    {
        $model = $this->resolveModelForOpportunity($opp);

        $entityData = $this->loadEntityData($opp->entity_type, $opp->entity_id);
        $currentSeo = $this->loadCurrentSeo($opp->entity_type, $opp->entity_id);
        // Prefer merged queries (union of sibling opportunities) when available
        $gscQueries = !empty($mergedQueries) ? $mergedQueries : ($opp->top_queries ?? []);

        $systemMsg = $this->setting->system_prompt_autopilot ?? $this->defaultSystemPrompt();
        $userMsg   = $this->buildUserPrompt($opp, $entityData, $currentSeo, $gscQueries, $mergedScenarios);

        $this->checkBudget($model, $systemMsg, $userMsg);

        return $this->callApi($model, $systemMsg, $userMsg, $opp, $gscQueries);
    }

    private function resolveModelForOpportunity(AutopilotOpportunity $opp): string
    {
        // Quality model tier for high-impression opportunities when enabled
        if ($this->setting->ai_quality_model_enabled
            && $this->setting->resolvedQualityModel()
            && $opp->impressions_28d >= 500
        ) {
            return $this->setting->resolvedQualityModel();
        }
        return $this->model;
    }

    private function callApi(string $model, string $system, string $user, AutopilotOpportunity $opp, array $gscQueries): array
    {
        if (empty($this->apiKey)) {
            throw new \RuntimeException('OpenAI API ключ не задан в «Настройки AI».');
        }

        $reservationId = $this->reserve($model, $opp->entity_type, $opp->entity_id, $system, $user);
        $attempt       = 0;
        $lastError     = null;
        $start         = microtime(true);

        while ($attempt <= $this->retries) {
            try {
                $resp = Http::withToken($this->apiKey)
                    ->timeout($this->timeout)
                    ->post('https://api.openai.com/v1/chat/completions', [
                        'model'    => $model,
                        'messages' => [
                            ['role' => 'system', 'content' => $system],
                            ['role' => 'user',   'content' => $user],
                        ],
                        'max_tokens'      => $this->maxTokens,
                        'temperature'     => 0.3,
                        'response_format' => [
                            'type'        => 'json_schema',
                            'json_schema' => [
                                'name'   => 'autopilot_seo',
                                'strict' => true,
                                'schema' => self::RESPONSE_SCHEMA,
                            ],
                        ],
                    ]);

                $resp->throw();

                $usage        = $resp->json('usage', []);
                $inputTokens  = (int) ($usage['prompt_tokens'] ?? 0);
                $outputTokens = (int) ($usage['completion_tokens'] ?? 0);
                $durationMs   = (int) ((microtime(true) - $start) * 1000);
                $cost         = AiUsageLog::estimateCost($model, $inputTokens, $outputTokens);

                $finishReason = $resp->json('choices.0.finish_reason', 'stop');
                if ($finishReason === 'refusal') {
                    $this->resolveReservation($reservationId, 0, 0, $model, 'error', 'Refusal');
                    throw new \RuntimeException('AI отказался от генерации (refusal).');
                }

                $content = $resp->json('choices.0.message.content', '{}');
                $parsed  = json_decode($content, true);

                if (!is_array($parsed)) {
                    $this->resolveReservation($reservationId, 0, 0, $model, 'error', 'Invalid JSON');
                    throw new \RuntimeException('AI вернул не-JSON ответ.');
                }

                $this->resolveReservation($reservationId, $inputTokens, $outputTokens, $model, 'success', null, $durationMs);

                $modelRole = ($model === $this->setting->resolvedQualityModel()) ? 'quality' : 'primary';

                return [
                    'ai_model'          => $model,
                    'ai_model_role'     => $modelRole,
                    'ai_prompt_version' => self::PROMPT_VERSION,
                    'ai_input_tokens'   => $inputTokens,
                    'ai_output_tokens'  => $outputTokens,
                    'ai_cost_usd'       => $cost,
                    'gsc_queries_used'  => $gscQueries,
                    'response'          => $parsed,
                ];

            } catch (\Illuminate\Http\Client\RequestException $e) {
                $lastError = $e;
                $status    = $e->response?->status() ?? 0;
                if ($status === 429 && $attempt < $this->retries) {
                    sleep(min(2 ** $attempt * 3, 30));
                    $attempt++;
                    continue;
                }
                break;
            } catch (\Throwable $e) {
                $lastError = $e;
                break;
            }
        }

        $errMsg = $lastError?->getMessage() ?? 'Unknown error';
        $this->resolveReservation($reservationId, 0, 0, $model, 'error', $errMsg);
        Log::error('AutopilotAI: generation failed', ['entity_id' => $opp->entity_id, 'error' => $errMsg]);
        throw new \RuntimeException("Autopilot AI генерация не удалась: {$errMsg}");
    }

    private function checkBudget(string $model, string $system, string $user): void
    {
        $estimated = AiUsageLog::estimateCost(
            $model,
            (int) ceil((mb_strlen($system) + mb_strlen($user)) / 3.5),
            $this->maxTokens
        ) * ($this->retries + 1);

        // Per-optimization cost cap
        if ((float)($this->setting->max_cost_per_optimization) > 0
            && $estimated > (float) $this->setting->max_cost_per_optimization
        ) {
            throw new BudgetLimitException(
                "Расчётная стоимость \${$estimated} превышает лимит на оптимизацию \${$this->setting->max_cost_per_optimization}."
            );
        }

        $lock = Cache::lock('autopilot-budget-check', 10);
        $lock->get();
        try {
            $this->checkAutopilotBudget($estimated);
        } finally {
            $lock->release();
        }
    }

    private function checkAutopilotBudget(float $estimated): void
    {
        // Autopilot daily budget
        if ((float)($this->setting->daily_budget_usd) > 0) {
            $spent = AiUsageLog::where('entity_type', 'like', 'autopilot-%')
                ->where('status', 'success')
                ->whereDate('created_at', today())
                ->sum('cost_usd');
            if ($spent + $estimated > (float) $this->setting->daily_budget_usd) {
                throw new BudgetLimitException(
                    "Суточный бюджет автопилота \${$this->setting->daily_budget_usd} достигнут."
                );
            }
        }
        // Autopilot monthly budget
        if ((float)($this->setting->monthly_budget_usd) > 0) {
            $spent = AiUsageLog::where('entity_type', 'like', 'autopilot-%')
                ->where('status', 'success')
                ->whereYear('created_at', now()->year)
                ->whereMonth('created_at', now()->month)
                ->sum('cost_usd');
            if ($spent + $estimated > (float) $this->setting->monthly_budget_usd) {
                throw new BudgetLimitException(
                    "Месячный бюджет автопилота \${$this->setting->monthly_budget_usd} достигнут."
                );
            }
        }
    }

    private function reserve(string $model, string $entityType, string $entityId, string $system, string $user): ?int
    {
        $estimated = AiUsageLog::estimateCost(
            $model,
            (int) ceil((mb_strlen($system) + mb_strlen($user)) / 3.5),
            $this->maxTokens
        );
        try {
            $log = AiUsageLog::create([
                'entity_type'    => 'autopilot-' . $entityType,
                'entity_id'      => $entityId,
                'provider'       => 'openai',
                'model'          => $model,
                'input_tokens'   => 0,
                'output_tokens'  => 0,
                'cost_usd'       => $estimated,
                'status'         => 'reserved',
                'prompt_version' => self::PROMPT_VERSION,
            ]);
            return $log->id;
        } catch (\Throwable) {
            return null;
        }
    }

    private function resolveReservation(?int $id, int $in, int $out, string $model, string $status, ?string $error, int $ms = 0): void
    {
        if (!$id) return;
        try {
            AiUsageLog::where('id', $id)->update([
                'input_tokens'  => $in,
                'output_tokens' => $out,
                'cost_usd'      => AiUsageLog::estimateCost($model, $in, $out),
                'duration_ms'   => $ms,
                'status'        => $status,
                'error_message' => $error,
            ]);
        } catch (\Throwable) {}
    }

    // Adapted for Autohimiki: queries products + brands + categories tables directly
    private function loadEntityData(string $entityType, string $entityId): array
    {
        try {
            if ($entityType === 'product') {
                $p = DB::table('products as p')
                    ->leftJoin('brands as b', 'b.id', '=', 'p.brand_id')
                    ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
                    ->where('p.id', (int) $entityId)
                    ->select('p.name', 'b.name as brand', 'c.name as category', 'p.description', 'p.attributes', 'p.faq', 'p.short_description')
                    ->first();
                return $p ? (array) $p : ['name' => $entityId];
            }
            // category
            $c = DB::table('categories as c')
                ->leftJoin('categories as p', 'p.id', '=', 'c.parent_id')
                ->where('c.id', (int) $entityId)
                ->select('c.name', 'p.name as parent_name')
                ->first();
            if ($c) {
                $data = (array) $c;
                $data['path'] = $c->parent_name
                    ? $c->parent_name . ' / ' . $c->name
                    : $c->name;
                return $data;
            }
            return ['name' => $entityId];
        } catch (\Throwable) {
            return ['name' => $entityId];
        }
    }

    // Adapted for Autohimiki: reads from products.meta_title / categories.meta_title
    private function loadCurrentSeo(string $entityType, string $entityId): array
    {
        try {
            if ($entityType === 'product') {
                $row = DB::table('products')
                    ->where('id', (int) $entityId)
                    ->select('meta_title', 'meta_description', 'h1')
                    ->first();
                // Map to unified keys
                if ($row) {
                    return array_filter([
                        'seo_title'        => $row->meta_title,
                        'meta_description' => $row->meta_description,
                        'h1'               => $row->h1,
                    ]);
                }
                return [];
            }
            $row = DB::table('categories')
                ->where('id', (int) $entityId)
                ->select('meta_title', 'meta_description', 'h1')
                ->first();
            if ($row) {
                return array_filter([
                    'seo_title'        => $row->meta_title,
                    'meta_description' => $row->meta_description,
                    'h1'               => $row->h1,
                ]);
            }
            return [];
        } catch (\Throwable) {
            return [];
        }
    }

    private function buildUserPrompt(AutopilotOpportunity $opp, array $entity, array $currentSeo, array $queries, array $mergedScenarios = []): string
    {
        $lines = [];

        if ($opp->entity_type === 'product') {
            $brand = ($entity['brand'] ?? null) && ($entity['brand'] !== 'No brand') ? $entity['brand'] : null;
            $lines[] = 'ТОВАР ДЛЯ AUTOPILOT-ОПТИМИЗАЦИИ:';
            $lines[] = 'ID: ' . $opp->entity_id;
            $lines[] = 'Название: ' . ($entity['name'] ?? $opp->entity_id);
            if ($brand) $lines[] = 'Бренд: ' . $brand;
            if (!empty($entity['category'])) $lines[] = 'Категория: ' . $entity['category'];
            if (!empty($entity['description'])) {
                $lines[] = 'Описание: ' . mb_substr($entity['description'], 0, 600);
            }
        } else {
            $lines[] = 'КАТЕГОРИЯ ДЛЯ AUTOPILOT-ОПТИМИЗАЦИИ:';
            $lines[] = 'ID: ' . $opp->entity_id;
            $lines[] = 'Название: ' . ($entity['name'] ?? $opp->entity_id);
            if (!empty($entity['path'])) $lines[] = 'Путь: ' . $entity['path'];
        }

        if (!empty($currentSeo)) {
            $lines[] = '';
            $lines[] = 'ТЕКУЩЕЕ SEO (не копировать — только контекст):';
            foreach ($currentSeo as $k => $v) {
                $lines[] = "  {$k}: {$v}";
            }
        }

        if (!empty($queries)) {
            $lines[] = '';
            $lines[] = 'ДАННЫЕ GSC за последние ' . $opp->impressions_28d . ' показов, ' . $opp->clicks_28d . ' кликов:';
            $lines[] = 'Средняя позиция: ' . $opp->avg_position_28d . ', CTR: ' . round($opp->avg_ctr_28d * 100, 2) . '%';
            $lines[] = 'Топ запросы (запрос → показы, клики, CTR):';
            foreach (array_slice($queries, 0, 10) as $q) {
                $ctrPct = round(($q['ctr'] ?? 0) * 100, 1);
                $lines[] = "  «{$q['query']}» → {$q['impressions']} показов, {$q['clicks']} кликов, {$ctrPct}% CTR";
            }
        }

        $lines[] = '';
        // Show all merged scenarios when there are multiple; otherwise show primary only
        if (count($mergedScenarios) > 1) {
            $lines[] = 'СЦЕНАРИИ АНАЛИЗА (' . count($mergedScenarios) . '):';
            foreach ($mergedScenarios as $s) {
                $lines[] = '  - ' . $this->scenarioLabel($s['scenario']) . ': ' . ($s['priority_reason'] ?? '');
            }
        } else {
            $lines[] = 'СЦЕНАРИЙ: ' . $this->scenarioLabel($opp->scenario);
            $lines[] = 'ПРИЧИНА ВЫБОРА: ' . $opp->priority_reason;
        }

        return implode("\n", $lines);
    }

    private function scenarioLabel(string $scenario): string
    {
        return match ($scenario) {
            'low_ctr'          => 'Низкий CTR — страница показывается, но не получает кликов',
            'position_growth'  => 'Потенциал роста позиций — близко к топ-3',
            'keyword_gap'      => 'Запросы не отражены в контенте страницы',
            'performance_drop' => 'Снижение эффективности — устойчивый тренд вниз',
            default            => $scenario,
        };
    }

    private function defaultSystemPrompt(): string
    {
        return <<<'PROMPT'
Ты — SEO-специалист для казахстанского интернет-магазина автохимия.kz (Алматы, Казахстан).
Тебе передают данные Google Search Console и текущий SEO страницы.

ЗАДАЧА: улучшить SEO конкретной страницы на основе реальных данных поиска.

ПРАВИЛА:
- Пиши на русском языке, грамотно, без шаблонных фраз
- Целевой рынок: Казахстан, г. Алматы
- НЕ придумывай бренды, характеристики или факты
- Интегрируй реальные поисковые запросы естественно — не злоупотребляй ключевыми словами
- Если текущее SEO уже оптимально для данных запросов — верни action="skip" с объяснением

ЗАПРЕЩЕНО: "лучшая цена", "официальный дилер", "№1 в Казахстане", шаблонные CTA

ПОЛЯ:
- action: "optimize" если можно улучшить, "skip" если SEO уже хорошее
- skip_reason: объяснение если action="skip"
- seo_title: 50–70 символов
- meta_description: 120–160 символов
- h1: 30–80 символов
- editorial_description: 100–300 слов (товар) или 80–200 слов (категория)
- optimization_reason: объясни конкретно что и почему изменено
- query_integration: список запросов из GSC данных которые интегрированы
- warnings: предупреждения если что-то сомнительно
- missing_information: чего не хватает

При action="skip": seo_title/meta_description/h1/editorial_description — оставить пустыми строками.
PROMPT;
    }
}
