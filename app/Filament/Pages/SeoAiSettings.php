<?php

namespace App\Filament\Pages;

use App\Models\AiUsageLog;
use App\Models\AutopilotSetting;
use App\Models\SeoAiSetting;
use App\Services\Seo\OpenAiSeoProvider;
use Illuminate\Support\Facades\Cache;
use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema as DbSchema;
use Illuminate\Support\HtmlString;

class SeoAiSettings extends Page
{
    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-cog-6-tooth';
    protected static ?string $navigationLabel = 'Настройки AI';
    protected static ?int    $navigationSort  = 10;

    protected Width|string|null $maxContentWidth = Width::Full;

    public string $provider                          = 'mock';
    public string $apiKeyInput                       = '';
    public string $model                             = 'gpt-4o-mini';
    public int    $maxTokens                         = 1200;
    public int    $timeoutSeconds                    = 45;
    public int    $retries                           = 2;
    public int    $concurrentRequests                = 3;
    public float  $dailyLimitUsd                     = 0;
    public float  $monthlyLimitUsd                   = 0;
    public float  $jobLimitUsd                       = 0;
    public int    $batchSize                         = 25;
    public string $systemPromptProduct               = '';
    public string $systemPromptCategory              = '';
    public bool   $autoPublishOnSuccess              = false;
    public bool   $autoPublishCategoriesOnSuccess    = false;

    public function getTitle(): string { return 'Настройки AI генерации'; }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return 'SEO и продвижение';
    }

    public function mount(): void
    {
        if (!DbSchema::hasTable('seo_ai_settings')) {
            return;
        }
        $s = SeoAiSetting::current();
        $this->provider                       = $s->provider;
        $this->model                          = $s->model;
        $this->maxTokens                      = $s->max_tokens;
        $this->timeoutSeconds                 = $s->timeout_seconds;
        $this->retries                        = $s->retries;
        $this->concurrentRequests             = $s->concurrent_requests;
        $this->dailyLimitUsd                  = (float) $s->daily_limit_usd;
        $this->monthlyLimitUsd                = (float) $s->monthly_limit_usd;
        $this->jobLimitUsd                    = (float) $s->job_limit_usd;
        $this->batchSize                      = $s->batch_size;
        $this->systemPromptProduct            = $s->system_prompt_product ?? '';
        $this->systemPromptCategory           = $s->system_prompt_category ?? '';
        $this->autoPublishOnSuccess           = (bool) ($s->auto_publish_on_success ?? false);
        $this->autoPublishCategoriesOnSuccess = (bool) ($s->auto_publish_categories_on_success ?? false);
    }

    private function getSetting(): ?SeoAiSetting
    {
        if (!DbSchema::hasTable('seo_ai_settings')) {
            return null;
        }
        return SeoAiSetting::current();
    }

    public function content(Schema $schema): Schema
    {
        $s = $this->getSetting();

        return $schema->components([
            Section::make('Статус автоматической SEO-генерации')
                ->description('seo:seed-new-products управляется главным выключателем автопилота (SEO Автопилот → Включить). Настройте бюджет там же.')
                ->schema([
                    Grid::make(4)->schema([
                        Placeholder::make('auto_gen_enabled')
                            ->label('Автогенерация')
                            ->content(function (): HtmlString {
                                try {
                                    $enabled = AutopilotSetting::isEnabled();
                                } catch (\Throwable) {
                                    $enabled = false;
                                }
                                $color = $enabled ? 'color:#16a34a' : 'color:#dc2626';
                                $label = $enabled ? '✓ Включена' : '✗ Отключена';
                                return new HtmlString("<span style=\"{$color};font-weight:600;\">{$label}</span>");
                            }),

                        Placeholder::make('auto_publish_unified')
                            ->label('Автопубликация (авто)')
                            ->content(function (): HtmlString {
                                try {
                                    $apPublish = (bool) AutopilotSetting::where('id', 1)->value('auto_publish');
                                    $aiPublish = (bool) SeoAiSetting::current()->auto_publish_on_success;
                                    $both  = $apPublish && $aiPublish;
                                    $color = $both ? 'color:#16a34a' : 'color:#f59e0b';
                                    $label = $both
                                        ? '✓ Включена (оба флага)'
                                        : '— Черновики (один или оба флага выключены)';
                                    return new HtmlString("<span style=\"{$color};font-weight:500;\">{$label}</span>");
                                } catch (\Throwable) {
                                    return new HtmlString('—');
                                }
                            }),

                        Placeholder::make('auto_seeded_today')
                            ->label('Поставлено в очередь сегодня')
                            ->content(function (): string {
                                $seededToday = (int) Cache::get('seo:seed:dispatched:' . today()->format('Y-m-d'), 0);
                                try {
                                    $max = (int) AutopilotSetting::current()->max_pages_per_day;
                                } catch (\Throwable) {
                                    $max = 50;
                                }
                                return "{$seededToday} / {$max}";
                            }),

                        Placeholder::make('auto_budget_guard')
                            ->label('Бюджет для авто')
                            ->content(function (): HtmlString {
                                try {
                                    $ap = AutopilotSetting::current();
                                    $s  = $this->getSetting();
                                    $apDaily   = (float) ($ap->daily_budget_usd   ?? 0);
                                    $apMonthly = (float) ($ap->monthly_budget_usd ?? 0);
                                    $aiDaily   = (float) ($s?->daily_limit_usd    ?? 0);
                                    $aiMonthly = (float) ($s?->monthly_limit_usd  ?? 0);
                                    $has = $apDaily > 0 || $apMonthly > 0 || $aiDaily > 0 || $aiMonthly > 0;
                                    if (!$has) {
                                        return new HtmlString('<span style="color:#dc2626;font-weight:500;">⚠ Не задан — авто заблокировано</span>');
                                    }
                                    $budgetLine = $apDaily > 0
                                        ? '$' . $apDaily . '/день (автопилот)'
                                        : ($aiDaily > 0 ? '$' . $aiDaily . '/день (AI лимит)' : '$' . $apMonthly . '/мес');
                                    return new HtmlString('<span style="color:#16a34a;">' . e($budgetLine) . '</span>');
                                } catch (\Throwable) {
                                    return new HtmlString('—');
                                }
                            }),
                    ]),
                ]),

            Section::make('Провайдер и ключ')
                ->description('API ключ хранится в зашифрованном виде и никогда не выводится в HTML.')
                ->schema([
                    Select::make('provider')
                        ->label('Провайдер')
                        ->options([
                            'mock'     => 'Mock (тестирование, без расходов)',
                            'openai'   => 'OpenAI API',
                            'disabled' => 'Отключено',
                        ])
                        ->default($this->provider)
                        ->live(),

                    TextInput::make('apiKeyInput')
                        ->label('OpenAI API Key')
                        ->password()
                        ->placeholder($s?->api_key ? $s->masked_api_key : 'sk-...')
                        ->helperText('Оставьте пустым, чтобы не менять сохранённый ключ. После сохранения ключ маскируется.')
                        ->visible(fn ($get) => ($get('provider') ?? $this->provider) === 'openai'),

                    Placeholder::make('connection_status_display')
                        ->label('Статус подключения')
                        ->content(function () use ($s): HtmlString {
                            if (!$s) {
                                return new HtmlString('<span style="color:#dc2626;">Настройки недоступны — выполните миграции.</span>');
                            }
                            $status = $s->connection_status ?? 'unchecked';
                            $color  = match($status) {
                                'ok'    => 'color:#16a34a',
                                'error' => 'color:#dc2626',
                                default => 'color:#6b7280',
                            };
                            $label = match($status) {
                                'ok'    => '✓ Подключено',
                                'error' => '✗ Ошибка: ' . ($s->connection_error ?? 'неизвестно'),
                                default => '— Не проверено',
                            };
                            $date = $s->last_verified_at?->format('d.m.Y H:i');
                            return new HtmlString(
                                '<span style="' . $color . ';font-weight:500;">' . e($label) . '</span>' .
                                ($date ? '<span style="color:#9ca3af;font-size:0.75rem;margin-left:0.5rem;">(' . $date . ')</span>' : '')
                            );
                        }),
                ])
                ->columns(2),

            Section::make('Модель и параметры')
                ->schema([
                    Select::make('model')
                        ->label('Модель по умолчанию')
                        ->options([
                            'gpt-4o-mini'       => 'gpt-4o-mini — экономичная ($0.15/$0.60 за 1М токенов)',
                            'gpt-4o'            => 'gpt-4o — высокое качество ($2.50/$10.00 за 1М токенов)',
                            'gpt-4o-2024-11-20' => 'gpt-4o-2024-11-20 — фиксированная версия',
                        ])
                        ->default($this->model)
                        ->helperText('gpt-4o-mini рекомендуется для массовой генерации товаров. gpt-4o — для сложных категорий.'),

                    TextInput::make('maxTokens')
                        ->label('Макс. токенов на ответ')
                        ->numeric()
                        ->default($this->maxTokens)
                        ->minValue(400)->maxValue(4000)
                        ->helperText('Рекомендуется: 1200 для товаров, 2000 для категорий.'),

                    TextInput::make('timeoutSeconds')
                        ->label('Таймаут запроса (сек.)')
                        ->numeric()
                        ->default($this->timeoutSeconds)
                        ->minValue(10)->maxValue(120),

                    TextInput::make('retries')
                        ->label('Повторных попыток')
                        ->numeric()
                        ->default($this->retries)
                        ->minValue(0)->maxValue(5),

                    TextInput::make('concurrentRequests')
                        ->label('Параллельных запросов')
                        ->numeric()
                        ->default($this->concurrentRequests)
                        ->minValue(1)->maxValue(10)
                        ->helperText('Не превышать лимит частоты OpenAI.'),

                    TextInput::make('batchSize')
                        ->label('Размер пакета')
                        ->numeric()
                        ->default($this->batchSize)
                        ->minValue(1)->maxValue(500),
                ])
                ->columns(3),

            Section::make('Лимиты расходов')
                ->description('Лимиты приложения. Не являются фактическим балансом аккаунта OpenAI. 0 = без ограничения.')
                ->schema([
                    TextInput::make('dailyLimitUsd')
                        ->label('Дневной лимит (USD)')
                        ->numeric()->default($this->dailyLimitUsd)
                        ->minValue(0)->step(0.01)->prefix('$'),

                    TextInput::make('monthlyLimitUsd')
                        ->label('Месячный лимит (USD)')
                        ->numeric()->default($this->monthlyLimitUsd)
                        ->minValue(0)->step(0.01)->prefix('$'),

                    TextInput::make('jobLimitUsd')
                        ->label('Лимит на задание (USD)')
                        ->numeric()->default($this->jobLimitUsd)
                        ->minValue(0)->step(0.001)->prefix('$')
                        ->helperText('Максимальная стоимость одного пакетного задания.'),
                ])
                ->columns(3),

            Section::make('Режим публикации')
                ->description('Управляет поведением после успешной генерации SEO.')
                ->schema([
                    Toggle::make('autoPublishOnSuccess')
                        ->label('Автопубликация товаров при успешной генерации')
                        ->helperText('Когда включено: AI-черновик товара без блокирующих предупреждений публикуется автоматически. Включайте только после проверки контрольной выборки.')
                        ->default($this->autoPublishOnSuccess),

                    Toggle::make('autoPublishCategoriesOnSuccess')
                        ->label('Автопубликация категорий при успешной генерации')
                        ->helperText('Когда включено: AI-черновик категории без блокирующих предупреждений публикуется автоматически. Не связан с переключателем товаров — управляется отдельно.')
                        ->default($this->autoPublishCategoriesOnSuccess),
                ])
                ->columns(1),

            Section::make('Статистика расходов')
                ->schema([
                    Grid::make(4)->schema([
                        Placeholder::make('cost_today')
                            ->label('Расходы сегодня')
                            ->content(fn () => '$' . number_format($this->todayCost(), 4)),

                        Placeholder::make('cost_month')
                            ->label('Расходы за месяц')
                            ->content(fn () => '$' . number_format($this->monthCost(), 4)),

                        Placeholder::make('requests_today')
                            ->label('Запросов сегодня')
                            ->content(fn () => number_format($this->requestsToday())),

                        Placeholder::make('requests_month')
                            ->label('Запросов за месяц')
                            ->content(fn () => number_format($this->requestsMonth())),
                    ]),
                ]),

            Section::make('Системный промпт')
                ->description('Инструкции для AI. Оставьте пустым — будет использоваться встроенный промпт. Версия промпта: ' . OpenAiSeoProvider::PROMPT_VERSION)
                ->collapsed()
                ->collapsible()
                ->schema([
                    Textarea::make('systemPromptProduct')
                        ->label('Промпт для товаров')
                        ->rows(12)
                        ->placeholder('Оставьте пустым для использования встроенного промпта.')
                        ->helperText('Переменные не поддерживаются — промпт используется как есть.')
                        ->columnSpanFull(),

                    Textarea::make('systemPromptCategory')
                        ->label('Промпт для категорий')
                        ->rows(8)
                        ->placeholder('Оставьте пустым для использования встроенного промпта.')
                        ->columnSpanFull(),
                ])
                ->columns(1),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('save')
                ->label('Сохранить настройки')
                ->icon('heroicon-o-check')
                ->color('primary')
                ->action('saveSettings'),

            Action::make('test_connection')
                ->label('Проверить подключение')
                ->icon('heroicon-o-signal')
                ->color('info')
                ->requiresConfirmation()
                ->modalHeading('Проверить подключение к OpenAI?')
                ->modalDescription('Будет отправлен минимальный тестовый запрос. Небольшие расходы возможны только при активном провайдере OpenAI.')
                ->action('testConnection'),

            Action::make('test_generate')
                ->label('Тестовая генерация')
                ->icon('heroicon-o-sparkles')
                ->color('warning')
                ->requiresConfirmation()
                ->modalHeading('Выполнить тестовую генерацию?')
                ->modalDescription('Будет сгенерирован SEO для первого активного товара без Meta Title. Результат сохраняется как черновик.')
                ->action('testGenerate'),
        ];
    }

    public function saveSettings(): void
    {
        if (!DbSchema::hasTable('seo_ai_settings')) {
            Notification::make()->title('Таблица настроек недоступна')->body('Выполните php artisan migrate.')->danger()->send();
            return;
        }
        $s = SeoAiSetting::current();
        $s->provider                              = $this->provider;
        $s->model                                 = $this->model;
        $s->max_tokens                            = $this->maxTokens;
        $s->timeout_seconds                       = $this->timeoutSeconds;
        $s->retries                               = $this->retries;
        $s->concurrent_requests                   = $this->concurrentRequests;
        $s->daily_limit_usd                       = $this->dailyLimitUsd;
        $s->monthly_limit_usd                     = $this->monthlyLimitUsd;
        $s->job_limit_usd                         = $this->jobLimitUsd;
        $s->batch_size                            = $this->batchSize;
        $s->system_prompt_product                 = trim($this->systemPromptProduct) ?: null;
        $s->system_prompt_category                = trim($this->systemPromptCategory) ?: null;
        $s->auto_publish_on_success               = $this->autoPublishOnSuccess;
        $s->auto_publish_categories_on_success    = $this->autoPublishCategoriesOnSuccess;

        if (!empty($this->apiKeyInput)) {
            $s->api_key      = $this->apiKeyInput;
            $this->apiKeyInput = '';
        }

        $s->save();

        Notification::make()->title('Настройки сохранены')->success()->send();
    }

    public function testConnection(): void
    {
        if (!DbSchema::hasTable('seo_ai_settings')) {
            Notification::make()->title('Таблица настроек недоступна')->body('Выполните php artisan migrate.')->danger()->send();
            return;
        }
        $s = SeoAiSetting::current();

        if ($s->provider !== 'openai') {
            Notification::make()->title('Провайдер не OpenAI')
                ->body('Смените провайдер на OpenAI для проверки подключения.')->warning()->send();
            return;
        }

        $apiKey = $s->resolvedApiKey();
        if (empty($apiKey)) {
            Notification::make()->title('API Key не задан')
                ->body('Введите OpenAI API Key и сохраните настройки.')->danger()->send();
            return;
        }

        try {
            $response = \Illuminate\Support\Facades\Http::withToken($apiKey)
                ->timeout(15)
                ->get('https://api.openai.com/v1/models');

            $status = $response->status();

            if ($status === 200) {
                $modelIds = collect($response->json('data', []))->pluck('id');
                $hasModel = $modelIds->contains($s->model);

                $s->connection_status = 'ok';
                $s->connection_error  = null;
                $s->last_verified_at  = now();
                $s->save();

                Notification::make()
                    ->title('Подключение успешно')
                    ->body($hasModel
                        ? "Модель {$s->model} доступна."
                        : "Соединение установлено. Модель {$s->model} не найдена в списке — проверьте название.")
                    ->success()->send();
            } else {
                $this->handleConnectionError($s, $status, $response->json('error.message', 'HTTP ' . $status));
            }
        } catch (\Illuminate\Http\Client\ConnectionException) {
            $this->handleConnectionError($s, 0, 'Не удалось установить соединение с api.openai.com (проверьте исходящий HTTPS на хостинге)');
        } catch (\Throwable $e) {
            $this->handleConnectionError($s, 0, $e->getMessage());
        }
    }

    private function handleConnectionError(SeoAiSetting $s, int $status, string $message): void
    {
        $hint = match($status) {
            401     => ' — Неверный или отозванный ключ',
            403     => ' — Недостаточно прав',
            429     => ' — Превышен лимит запросов или квота',
            default => '',
        };

        $s->connection_status = 'error';
        $s->connection_error  = $message . $hint;
        $s->last_verified_at  = now();
        $s->save();

        Notification::make()
            ->title('Ошибка подключения' . ($status ? " (HTTP $status)" : ''))
            ->body($message . $hint)
            ->danger()->send();
    }

    public function testGenerate(): void
    {
        // Products store SEO directly in meta_title; use products.id (integer) as entity_id
        $productId = DB::table('products')
            ->where('is_active', 1)
            ->whereNull('meta_title')
            ->value('id');

        if (!$productId) {
            Notification::make()
                ->title('Нет товаров без SEO')
                ->body('Все активные товары уже имеют хотя бы Meta Title.')
                ->info()->send();
            return;
        }

        try {
            $seoGen = app(\App\Services\Seo\SeoGenerationService::class);
            $seoGen->generateForProduct((int) $productId);

            Notification::make()
                ->title('Тестовая генерация выполнена')
                ->body("ID товара: {$productId} — черновик сохранён в seo_drafts. Провайдер: " . ($this->getSetting()?->provider ?? 'неизвестен'))
                ->success()->send();
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Ошибка генерации')
                ->body($e->getMessage())
                ->danger()->send();
        }
    }

    private function todayCost(): float
    {
        try { return AiUsageLog::todayCostUsd(); } catch (\Throwable) { return 0.0; }
    }

    private function monthCost(): float
    {
        try { return AiUsageLog::monthCostUsd(); } catch (\Throwable) { return 0.0; }
    }

    private function requestsToday(): int
    {
        try {
            if (!DB::getSchemaBuilder()->hasTable('ai_usage_logs')) return 0;
            return (int) DB::table('ai_usage_logs')
                ->where('status', 'success')
                ->whereDate('created_at', today())
                ->count();
        } catch (\Throwable) { return 0; }
    }

    private function requestsMonth(): int
    {
        try {
            if (!DB::getSchemaBuilder()->hasTable('ai_usage_logs')) return 0;
            return (int) DB::table('ai_usage_logs')
                ->where('status', 'success')
                ->whereYear('created_at', now()->year)
                ->whereMonth('created_at', now()->month)
                ->count();
        } catch (\Throwable) { return 0; }
    }
}
