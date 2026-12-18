<?php

namespace App\Filament\Pages;

use App\Jobs\GenerateAutopilotReportJob;
use App\Jobs\RunAutopilotCycleJob;
use App\Models\AutopilotBaselineHistory;
use App\Models\AutopilotOpportunity;
use App\Models\AutopilotReport;
use App\Models\AutopilotRun;
use App\Models\AutopilotSetting;
use App\Models\GscSetting;
use App\Services\Autopilot\AutopilotOrchestrator;
use App\Services\Autopilot\GscDataSuitabilityChecker;
use App\Services\Autopilot\SeoOpportunityAnalyzer;
use Carbon\Carbon;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

class SeoAutopilot extends Page
{
    protected static \BackedEnum|string|null $navigationIcon  = 'heroicon-o-rocket-launch';
    protected static ?string                 $navigationLabel = 'SEO Автопилот';
    protected static ?int                    $navigationSort  = 40;

    protected Width|string|null $maxContentWidth = Width::Full;

    public function getTitle(): string { return 'SEO Автопилот'; }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return 'SEO и продвижение';
    }

    // ─── Settings properties ──────────────────────────────────────────

    public bool   $is_enabled                = false;
    public string $run_time                  = '03:00';
    public int    $analysis_period_days      = 28;
    public int    $min_impressions_low_ctr   = 100;
    public int    $min_impressions_position  = 50;
    public float  $ctr_low_threshold         = 2.0;
    public float  $position_growth_min       = 4.0;
    public float  $position_growth_max       = 20.0;
    public int    $decline_check_weeks       = 3;
    public int    $max_pages_per_day         = 5;
    public int    $min_days_between_changes  = 28;
    public bool   $protect_successful_pages  = true;
    public bool   $optimize_products         = true;
    public bool   $optimize_categories       = true;
    public bool   $auto_publish              = true;

    public string $ai_model                  = '';
    public string $ai_model_quality          = '';
    public bool   $ai_quality_model_enabled  = false;
    public int    $ai_max_tokens             = 1200;
    public int    $ai_timeout_seconds        = 45;
    public int    $ai_retries                = 2;

    public string $daily_budget_usd          = '';
    public string $monthly_budget_usd        = '';
    public string $max_cost_per_optimization = '0.05';

    public bool   $weekly_report_enabled     = true;
    public string $weekly_report_day         = 'sunday';
    public string $weekly_report_time        = '03:00';

    public string $system_prompt_autopilot   = '';

    public string $report_from = '';
    public string $report_to   = '';

    // ─── Mount ───────────────────────────────────────────────────────

    public function mount(): void
    {
        try {
            $s = AutopilotSetting::current();
            $this->is_enabled                = (bool) $s->is_enabled;
            $this->run_time                  = $s->run_time ?? '03:00';
            $this->analysis_period_days      = (int) ($s->analysis_period_days ?? 28);
            $this->min_impressions_low_ctr   = (int) ($s->min_impressions_low_ctr ?? 100);
            $this->min_impressions_position  = (int) ($s->min_impressions_position ?? 50);
            $this->ctr_low_threshold         = round((float) ($s->ctr_low_threshold ?? 0.02) * 100, 2);
            $this->position_growth_min       = (float) ($s->position_growth_min ?? 4.0);
            $this->position_growth_max       = (float) ($s->position_growth_max ?? 20.0);
            $this->decline_check_weeks       = (int) ($s->decline_check_weeks ?? 3);
            $this->max_pages_per_day         = (int) ($s->max_pages_per_day ?? 5);
            $this->min_days_between_changes  = (int) ($s->min_days_between_changes ?? 28);
            $this->protect_successful_pages  = (bool) ($s->protect_successful_pages ?? true);
            $this->optimize_products         = (bool) ($s->optimize_products ?? true);
            $this->optimize_categories       = (bool) ($s->optimize_categories ?? true);
            $this->auto_publish              = (bool) ($s->auto_publish ?? true);

            $this->ai_model                  = $s->ai_model ?? '';
            $this->ai_model_quality          = $s->ai_model_quality ?? '';
            $this->ai_quality_model_enabled  = (bool) ($s->ai_quality_model_enabled ?? false);
            $this->ai_max_tokens             = (int) ($s->ai_max_tokens ?? 1200);
            $this->ai_timeout_seconds        = (int) ($s->ai_timeout_seconds ?? 45);
            $this->ai_retries                = (int) ($s->ai_retries ?? 2);

            $this->daily_budget_usd          = (string) ($s->daily_budget_usd ?? '');
            $this->monthly_budget_usd        = (string) ($s->monthly_budget_usd ?? '');
            $this->max_cost_per_optimization = (string) ($s->max_cost_per_optimization ?? '0.05');

            $this->weekly_report_enabled     = (bool) ($s->weekly_report_enabled ?? true);
            $this->weekly_report_day         = $s->weekly_report_day ?? 'sunday';
            $this->weekly_report_time        = $s->weekly_report_time ?? '03:00';
            $this->system_prompt_autopilot   = $s->system_prompt_autopilot ?? '';
        } catch (\Throwable) {}

        $this->report_to   = now()->subDay()->format('Y-m-d');
        $this->report_from = now()->subDays(7)->format('Y-m-d');
    }

    // ─── Actions ─────────────────────────────────────────────────────

    public function save(): void
    {
        $s = AutopilotSetting::current();

        $wasDisabled = !$s->is_enabled;
        $nowEnabled  = $this->is_enabled;

        $s->update([
            'is_enabled'                => $this->is_enabled,
            'run_time'                  => $this->run_time,
            'analysis_period_days'      => $this->analysis_period_days,
            'min_impressions_low_ctr'   => $this->min_impressions_low_ctr,
            'min_impressions_position'  => $this->min_impressions_position,
            'ctr_low_threshold'         => $this->ctr_low_threshold / 100,
            'position_growth_min'       => $this->position_growth_min,
            'position_growth_max'       => $this->position_growth_max,
            'decline_check_weeks'       => $this->decline_check_weeks,
            'max_pages_per_day'         => max(1, min(20, $this->max_pages_per_day)),
            'min_days_between_changes'  => max(7, $this->min_days_between_changes),
            'protect_successful_pages'  => $this->protect_successful_pages,
            'optimize_products'         => $this->optimize_products,
            'optimize_categories'       => $this->optimize_categories,
            'auto_publish'              => $this->auto_publish,
            'ai_model'                  => $this->ai_model ?: null,
            'ai_model_quality'          => $this->ai_model_quality ?: null,
            'ai_quality_model_enabled'  => $this->ai_quality_model_enabled,
            'ai_max_tokens'             => $this->ai_max_tokens,
            'ai_timeout_seconds'        => $this->ai_timeout_seconds,
            'ai_retries'                => $this->ai_retries,
            'daily_budget_usd'          => $this->daily_budget_usd ?: null,
            'monthly_budget_usd'        => $this->monthly_budget_usd ?: null,
            'max_cost_per_optimization' => $this->max_cost_per_optimization ?: '0.05',
            'weekly_report_enabled'     => $this->weekly_report_enabled,
            'weekly_report_day'         => $this->weekly_report_day,
            'weekly_report_time'        => $this->weekly_report_time,
            'system_prompt_autopilot'   => $this->system_prompt_autopilot ?: null,
        ]);

        if ($wasDisabled && $nowEnabled) {
            try {
                (new AutopilotOrchestrator())->lockBaseline();
            } catch (\Throwable) {}
        }

        Notification::make()->title('Настройки сохранены')->success()->send();
    }

    public function runNow(): void
    {
        if (!AutopilotSetting::isEnabled()) {
            Notification::make()->title('Автопилот выключен')->warning()
                ->body('Включите автопилот в настройках, затем нажмите «Запустить».')->send();
            return;
        }

        RunAutopilotCycleJob::dispatch();

        Notification::make()->title('Запуск поставлен в очередь')
            ->body('Автопилот запущен вручную. Результаты появятся в таблицах ниже.')->success()->send();
    }

    public function generateReport(): void
    {
        $from = $this->report_from ?: now()->subDays(7)->toDateString();
        $to   = $this->report_to   ?: now()->subDay()->toDateString();

        GenerateAutopilotReportJob::dispatch($from, $to);

        Notification::make()->title('Генерация отчёта запущена')
            ->body("Период: {$from} — {$to}. Файл появится во вкладке «Отчёты».")->success()->send();
    }

    public function dryRun(): void
    {
        try {
            $gsc     = GscSetting::active();
            $checker = new GscDataSuitabilityChecker();
            $report  = $checker->check($gsc);

            if (!$report['is_suitable']) {
                Notification::make()
                    ->title('GSC данные не готовы')
                    ->body(implode(' | ', $report['blocking_issues']))
                    ->warning()->send();
                return;
            }

            $mapping = $report['entity_mapping'];
            $run     = AutopilotRun::create(['type' => 'analysis', 'status' => 'running', 'started_at' => now()]);
            $setting = AutopilotSetting::current();

            $analyzer = new SeoOpportunityAnalyzer($setting);
            $opps     = $analyzer->analyze($gsc, $run);

            $found      = $opps->count();
            $pending    = $opps->filter(fn ($o) => $o->status === 'pending')->count();
            $successful = $opps->filter(fn ($o) => $o->status === 'blocked')->count();

            $byCounts = [
                'low_ctr'          => $opps->where('scenario', 'low_ctr')->count(),
                'position_growth'  => $opps->where('scenario', 'position_growth')->count(),
                'keyword_gap'      => $opps->where('scenario', 'keyword_gap')->count(),
                'performance_drop' => $opps->where('scenario', 'performance_drop')->count(),
            ];

            $run->markCompleted([
                'pages_analyzed'      => $found,
                'opportunities_found' => $pending,
                'metadata'            => [
                    'dry_run'         => true,
                    'entity_mapping'  => $mapping,
                    'data_warnings'   => $report['warnings'],
                    'scenario_counts' => $byCounts,
                ],
            ]);

            AutopilotOpportunity::where('run_id', $run->id)
                ->where('status', 'pending')
                ->update(['status' => 'blocked', 'skip_reason' => 'Предварительный анализ — не требует действий.']);

            $lines = [
                "Страниц GSC: {$found}. Возможностей: {$pending}. Успешных (защита): {$successful}.",
                "A «Низкий CTR»: {$byCounts['low_ctr']} · B «Рост позиций»: {$byCounts['position_growth']} · C «Запросы»: {$byCounts['keyword_gap']} · D «Спад»: {$byCounts['performance_drop']}.",
            ];
            if ($mapping['mapping_pct'] < 30 && $mapping['total_pages'] > 10) {
                $pct     = $mapping['mapping_pct'];
                $lines[] = "⚠ Привязка URL: {$pct}% — возможна потеря кандидатов.";
            }
            if (!empty($report['warnings'])) {
                $lines[] = implode(' ', array_slice($report['warnings'], 0, 2));
            }

            Notification::make()
                ->title('Предварительный анализ завершён')
                ->body(implode(' ', $lines))
                ->success()->send();

        } catch (\Throwable $e) {
            Notification::make()
                ->title('Ошибка анализа')
                ->body(mb_substr($e->getMessage(), 0, 200))
                ->danger()->send();
        }
    }

    public function relockBaseline(): void
    {
        try {
            DB::transaction(function () {
                $setting = AutopilotSetting::current();

                if ($setting->baseline_date && is_array($setting->baseline_stats)) {
                    $stats = $setting->baseline_stats;
                    AutopilotBaselineHistory::create([
                        'autopilot_setting_id' => $setting->id,
                        'locked_at'    => $setting->baseline_date,
                        'period_from'  => $stats['period_from'] ?? null,
                        'period_to'    => $stats['period_to']   ?? null,
                        'period_days'  => (int)   ($stats['period_days']  ?? 28),
                        'clicks'       => (int)   ($stats['clicks']       ?? 0),
                        'impressions'  => (int)   ($stats['impressions']  ?? 0),
                        'ctr'          => (float) ($stats['ctr']          ?? 0),
                        'avg_position' => (float) ($stats['position']     ?? 0),
                        'notes'        => 'Перезафиксировано пользователем',
                    ]);
                }

                $setting->update(['baseline_date' => null, 'baseline_stats' => null]);

                (new AutopilotOrchestrator())->lockBaseline();

                if (!$setting->fresh()->baseline_date) {
                    throw new \RuntimeException(
                        'Не удалось зафиксировать baseline — недостаточно данных GSC (< 28 дней).'
                    );
                }
            });

            Notification::make()->title('Базовые данные обновлены')->success()->send();
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Ошибка обновления базовых данных')
                ->body(mb_substr($e->getMessage(), 0, 200))
                ->danger()->send();
        }
    }

    // ─── Content schema ──────────────────────────────────────────────

    public function content(Schema $schema): Schema
    {
        return $schema->components([

            Placeholder::make('kpi_row')->hiddenLabel()->content(fn () => $this->renderKpiRow()),
            Placeholder::make('status_bar')->hiddenLabel()->content(fn () => $this->renderStatusBar()),

            Tabs::make('autopilot_tabs')->tabs([
                Tabs\Tab::make('Последние изменения')->schema([
                    Placeholder::make('changes_table')->hiddenLabel()
                        ->content(fn () => $this->renderChangesTable()),
                ]),

                Tabs\Tab::make('Эффективность')->schema([
                    Placeholder::make('monitoring_table')->hiddenLabel()
                        ->content(fn () => $this->renderMonitoringTable()),
                ]),

                Tabs\Tab::make('Отчёты')->schema([
                    Placeholder::make('reports_controls')->hiddenLabel()
                        ->content(fn () => $this->renderReportsControls()),
                    Placeholder::make('reports_table')->hiddenLabel()
                        ->content(fn () => $this->renderReportsTable()),
                ]),
            ]),

            Section::make('Настройки SEO Автопилота')
                ->collapsible()->collapsed()
                ->schema([
                    Grid::make(2)->schema([

                        Section::make('Основные')->schema([
                            Toggle::make('is_enabled')->label('Включён'),
                            TextInput::make('run_time')->label('Время запуска (HH:MM)'),
                            Select::make('analysis_period_days')->label('Период анализа (дней)')
                                ->options([7=>'7',14=>'14',28=>'28',60=>'60',90=>'90'])->native(false),
                            TextInput::make('max_pages_per_day')->label('Макс. страниц в сутки')->numeric()
                                ->minValue(1)->maxValue(20),
                            TextInput::make('min_days_between_changes')->label('Мин. дней между изменениями')->numeric(),
                            Toggle::make('protect_successful_pages')->label('Защищать успешные страницы'),
                            Toggle::make('optimize_products')->label('Оптимизировать товары'),
                            Toggle::make('optimize_categories')->label('Оптимизировать категории'),
                            Toggle::make('auto_publish')->label('Автопубликация'),
                        ]),

                        Section::make('Пороги анализа')->schema([
                            TextInput::make('min_impressions_low_ctr')->label('Мин. показов (CTR-сценарий)')->numeric(),
                            TextInput::make('min_impressions_position')->label('Мин. показов (рост позиций)')->numeric(),
                            TextInput::make('ctr_low_threshold')->label('Порог низкого CTR (%)')->numeric()->step(0.1),
                            TextInput::make('position_growth_min')->label('Позиция от (Сценарий B)')->numeric(),
                            TextInput::make('position_growth_max')->label('Позиция до (Сценарий B)')->numeric(),
                            TextInput::make('decline_check_weeks')->label('Недель для Сценария D (спад)')->numeric(),
                        ]),
                    ]),

                    Grid::make(2)->schema([

                        Section::make('Настройки AI модели')->schema([
                            TextInput::make('ai_model')
                                ->label('Основная модель автопилота')
                                ->placeholder('По умолчанию — модель из «Настройки AI»')
                                ->helperText('Любое имя модели OpenAI. Не менять при активном мониторинге — нарушает сравнимость результатов.'),
                            TextInput::make('ai_model_quality')
                                ->label('Дополнительная модель (для высокого трафика)')
                                ->placeholder('Необязательно'),
                            Toggle::make('ai_quality_model_enabled')->label('Использовать доп. модель'),
                            TextInput::make('ai_max_tokens')->label('Max tokens')->numeric(),
                            TextInput::make('ai_timeout_seconds')->label('Таймаут (сек.)')->numeric(),
                            TextInput::make('ai_retries')->label('Повторные попытки')->numeric(),
                        ]),

                        Section::make('Бюджет автопилота')->schema([
                            TextInput::make('daily_budget_usd')
                                ->label('Суточный бюджет ($)')
                                ->placeholder('Не ограничен')
                                ->numeric()->step(0.01),
                            TextInput::make('monthly_budget_usd')
                                ->label('Месячный бюджет ($)')
                                ->placeholder('Не ограничен')
                                ->numeric()->step(0.01),
                            TextInput::make('max_cost_per_optimization')
                                ->label('Макс. стоимость 1 оптимизации ($)')
                                ->numeric()->step(0.001),
                        ]),
                    ]),

                    Section::make('Еженедельный отчёт')->schema([
                        Grid::make(3)->schema([
                            Toggle::make('weekly_report_enabled')->label('Включён'),
                            Select::make('weekly_report_day')->label('День')
                                ->options([
                                    'monday'=>'Понедельник','tuesday'=>'Вторник',
                                    'wednesday'=>'Среда','thursday'=>'Четверг',
                                    'friday'=>'Пятница','saturday'=>'Суббота','sunday'=>'Воскресенье',
                                ])->native(false),
                            TextInput::make('weekly_report_time')->label('Время (HH:MM)'),
                        ]),
                    ]),

                    Section::make('Системный промпт автопилота')->schema([
                        Textarea::make('system_prompt_autopilot')
                            ->label('')
                            ->placeholder('Оставьте пустым для использования встроенного промпта.')
                            ->rows(8),
                    ]),

                    Placeholder::make('save_btn')->hiddenLabel()->content(fn () => new HtmlString(
                        '<button wire:click="save" class="filament-btn-primary px-4 py-2 rounded-lg bg-primary-600 text-white text-sm font-medium hover:bg-primary-500">'
                        . 'Сохранить настройки</button>'
                    )),
                ]),
        ]);
    }

    // ─── Render helpers ──────────────────────────────────────────────

    private function renderKpiRow(): HtmlString
    {
        $since7d = now()->subDays(7);

        try {
            $week7Optimized = DB::table('autopilot_optimizations')
                ->where('status', 'published')
                ->where('created_at', '>=', $since7d)
                ->count();

            $monitored   = DB::table('autopilot_monitoring')->count();
            $positive    = DB::table('autopilot_monitoring')->where('status', 'positive')->count();
            $positivePct = $monitored > 0 ? round($positive / $monitored * 100) : null;

            $aiCost7d = DB::table('ai_usage_logs')
                ->where('entity_type', 'like', 'autopilot-%')
                ->where('status', 'success')
                ->where('created_at', '>=', $since7d)
                ->sum('cost_usd');
        } catch (\Throwable) {
            $week7Optimized = 0;
            $monitored = $positive = 0;
            $positivePct = null;
            $aiCost7d = 0.0;
        }

        $kpis = [
            ['label' => 'Оптимизировано (7 дней)', 'value' => $week7Optimized, 'cls' => 'text-blue-600 dark:text-blue-400'],
            ['label' => 'Положительная динамика', 'value' => $positivePct !== null ? "{$positivePct}%" : 'Нет данных', 'cls' => 'text-green-600 dark:text-green-400'],
            ['label' => 'AI расходы (7 дней)', 'value' => '$' . number_format((float) $aiCost7d, 3), 'cls' => 'text-amber-600 dark:text-amber-400'],
            ['label' => 'Страниц в мониторинге', 'value' => $monitored, 'cls' => 'text-violet-600 dark:text-violet-400'],
        ];

        $cards = '';
        foreach ($kpis as $k) {
            $cards .= '<div class="bg-gray-100 dark:bg-gray-800 rounded-lg p-4 flex-1 min-w-0">'
                . '<div class="text-xs text-gray-500 dark:text-gray-400 mb-1">' . e($k['label']) . '</div>'
                . '<div class="text-3xl font-bold ' . $k['cls'] . '">' . e($k['value']) . '</div>'
                . '</div>';
        }

        return new HtmlString('<div class="flex gap-4 mb-2">' . $cards . '</div>');
    }

    private function renderStatusBar(): HtmlString
    {
        $s      = AutopilotSetting::current();
        $status = $s->is_enabled ? '🟢 Автопилот включён' : '🔴 Автопилот выключен';

        try {
            $lastRun = DB::table('autopilot_runs')
                ->where('type', 'cycle')
                ->orderByDesc('id')
                ->first(['status', 'completed_at', 'pages_analyzed', 'opportunities_found', 'pages_optimized', 'pages_published', 'ai_cost_usd', 'error_message', 'metadata']);
        } catch (\Throwable) {
            $lastRun = null;
        }

        if ($lastRun) {
            $runStatus = match ($lastRun->status) {
                'completed' => '✓',
                'failed'    => '✗ Ошибка',
                'running'   => '⏳ Выполняется',
                default     => $lastRun->status,
            };
            $dt       = $lastRun->completed_at ? substr($lastRun->completed_at, 0, 16) : '—';
            $analyzed = (int) ($lastRun->pages_analyzed ?? 0);
            $opps     = (int) ($lastRun->opportunities_found ?? 0);
            $optim    = (int) ($lastRun->pages_optimized ?? 0);
            $pub      = (int) ($lastRun->pages_published ?? 0);
            $cost     = number_format((float) ($lastRun->ai_cost_usd ?? 0), 4);

            $meta     = is_string($lastRun->metadata ?? null) ? json_decode($lastRun->metadata, true) : ($lastRun->metadata ?? []);
            $mapping  = $meta['entity_mapping'] ?? null;
            $warnings = $meta['data_warnings']  ?? [];

            $runLine = "{$runStatus} {$dt} | Страниц: {$analyzed} | Возможностей: {$opps} | Оптим.: {$optim} | Опубл.: {$pub} | AI: \${$cost}";

            if ($mapping && ($mapping['mapping_pct'] ?? 100) < 50) {
                $pct = $mapping['mapping_pct'];
                $runLine .= " | ⚠ Привязка URL: {$pct}%";
            }
            if ($lastRun->status === 'failed' && $lastRun->error_message) {
                $runLine .= ' | Причина: ' . mb_substr(strip_tags($lastRun->error_message), 0, 120);
            } elseif (!empty($warnings)) {
                $runLine .= ' | ' . implode(' | ', array_slice($warnings, 0, 2));
            }
        } else {
            $runLine = 'Автопилот ещё не запускался.';
        }

        $baselineInfo = '';
        if ($s->baseline_date && $s->baseline_stats) {
            $stats     = $s->baseline_stats;
            $lockedOn  = $s->baseline_date->format('d.m.Y');
            $clicks    = (int) ($stats['clicks'] ?? 0);
            $position  = round($stats['position'] ?? 0, 1);
            $baselineInfo = "Базовые данные зафиксированы {$lockedOn}: {$clicks} кл., позиция {$position}";
            if (!empty($stats['period_from']) && !empty($stats['period_to'])) {
                $pFrom = Carbon::parse($stats['period_from'])->format('d.m.Y');
                $pTo   = Carbon::parse($stats['period_to'])->format('d.m.Y');
                $pDays = (int) ($stats['period_days'] ?? 28);
                $baselineInfo .= " (период: {$pFrom} — {$pTo}, {$pDays} дн.)";
            }
            $baselineInfo .= '.';
        }

        $relockBtn = $s->baseline_date
            ? '<button wire:click="relockBaseline" class="bg-gray-700 dark:bg-gray-700 hover:bg-gray-600 text-amber-400 border border-amber-900 rounded px-3 py-1 text-xs cursor-pointer" title="Переопределить базовые данные с текущим периодом GSC">⟳ Базовые данные</button>'
            : '';

        $html = '<div class="bg-gray-50 dark:bg-gray-900 border border-gray-200 dark:border-gray-700 rounded-lg px-4 py-3 mb-3 text-sm text-gray-700 dark:text-gray-300">'
            . '<div class="flex items-center gap-3 flex-wrap">'
            . '<span class="font-semibold">' . $status . '</span>'
            . '<span class="text-gray-500 dark:text-gray-400">Запуск в ' . e($s->run_time) . ' UTC</span>'
            . ($baselineInfo ? '<span class="text-gray-400 dark:text-gray-500 text-xs">' . e($baselineInfo) . '</span>' : '')
            . '<button wire:click="runNow" class="bg-blue-600 hover:bg-blue-700 text-white rounded px-3 py-1 text-xs cursor-pointer border-0" title="Боевой запуск (требует включённый автопилот)">▶ Запустить сейчас</button>'
            . '<button wire:click="dryRun" class="bg-gray-200 dark:bg-gray-700 hover:bg-gray-300 dark:hover:bg-gray-600 text-gray-700 dark:text-gray-300 border border-gray-300 dark:border-gray-600 rounded px-3 py-1 text-xs cursor-pointer" title="Только анализ — без AI-запросов и публикаций">🔍 Предварительный анализ</button>'
            . $relockBtn
            . '</div>'
            . '<div class="mt-2 text-xs text-gray-500 dark:text-gray-400 leading-relaxed">' . e($runLine) . '</div>'
            . '</div>';

        return new HtmlString($html);
    }

    private function renderChangesTable(): HtmlString
    {
        try {
            // Autohimiki: join products by integer ID (CAST), categories instead of kaspi_categories
            $rows = DB::table('autopilot_optimizations as ao')
                ->leftJoin('products as p', fn ($j) => $j
                    ->on(DB::raw('CAST(p.id AS CHAR)'), '=', 'ao.entity_id')
                    ->where('ao.entity_type', '=', 'product'))
                ->leftJoin('categories as c', fn ($j) => $j
                    ->on(DB::raw('CAST(c.id AS CHAR)'), '=', 'ao.entity_id')
                    ->where('ao.entity_type', '=', 'category'))
                ->orderByDesc('ao.created_at')
                ->limit(100)
                ->select(
                    'ao.id', 'ao.entity_type', 'ao.entity_id', 'ao.scenario',
                    'ao.ai_model', 'ao.ai_model_role', 'ao.ai_cost_usd',
                    'ao.status', 'ao.optimization_reason', 'ao.published_at', 'ao.created_at',
                    DB::raw("COALESCE(p.name, c.name, ao.entity_id) as entity_name")
                )
                ->get();
        } catch (\Throwable) {
            $rows = collect();
        }

        if ($rows->isEmpty()) {
            return new HtmlString('<p class="text-sm text-gray-400 dark:text-gray-500 p-4">Автопилот ещё не произвёл изменений.</p>');
        }

        $scenarioMap = [
            'low_ctr'          => 'Низкий CTR',
            'position_growth'  => 'Рост позиций',
            'keyword_gap'      => 'Запросы',
            'performance_drop' => 'Спад',
        ];

        $statusClasses = [
            'published'  => 'bg-green-100 dark:bg-green-900/40 text-green-700 dark:text-green-400',
            'rejected'   => 'bg-red-100 dark:bg-red-900/40 text-red-700 dark:text-red-400',
            'validating' => 'bg-blue-100 dark:bg-blue-900/40 text-blue-700 dark:text-blue-400',
            'pending'    => 'bg-gray-100 dark:bg-gray-700 text-gray-600 dark:text-gray-300',
        ];
        $statusLabels = [
            'published' => 'Опубликовано', 'rejected' => 'Отклонено',
            'validating' => 'Валидация', 'pending' => 'Ожидание',
        ];

        $th = fn (string $label) => "<th class='px-3 py-2 text-left text-xs uppercase text-gray-500 dark:text-gray-400 border-b border-gray-200 dark:border-gray-700'>{$label}</th>";

        $thead = '<thead><tr>'
            . $th('Дата') . $th('Сущность') . $th('Сценарий') . $th('AI модель') . $th('Статус') . $th('Стоимость')
            . '</tr></thead>';

        $tbody = '<tbody>';
        foreach ($rows as $row) {
            $sc    = $scenarioMap[$row->scenario] ?? $row->scenario;
            $cls   = $statusClasses[$row->status] ?? 'bg-gray-100 dark:bg-gray-700 text-gray-600 dark:text-gray-300';
            $lbl   = $statusLabels[$row->status] ?? $row->status;
            $badge = "<span class='inline-block rounded px-2 py-0.5 text-xs {$cls}'>{$lbl}</span>";
            $model = e($row->ai_model) . ($row->ai_model_role === 'quality' ? ' ★' : '');
            $date  = $row->published_at ? substr($row->published_at, 0, 10) : substr($row->created_at, 0, 10);
            $tbody .= '<tr class="border-b border-gray-100 dark:border-gray-800 hover:bg-gray-50 dark:hover:bg-gray-800/50">'
                . "<td class='px-3 py-2 text-xs text-gray-500 dark:text-gray-400'>{$date}</td>"
                . "<td class='px-3 py-2 text-xs'><span class='text-gray-900 dark:text-gray-100'>" . e(mb_substr($row->entity_name, 0, 40)) . "</span><br><span class='text-gray-400 dark:text-gray-500 text-xs'>{$row->entity_type}:{$row->entity_id}</span></td>"
                . "<td class='px-3 py-2 text-xs text-gray-700 dark:text-gray-300'>{$sc}</td>"
                . "<td class='px-3 py-2 text-xs text-gray-500 dark:text-gray-400'>{$model}</td>"
                . "<td class='px-3 py-2'>{$badge}</td>"
                . "<td class='px-3 py-2 text-xs text-gray-500 dark:text-gray-400 font-mono'>\$" . number_format((float) $row->ai_cost_usd, 4) . '</td>'
                . '</tr>';
        }
        $tbody .= '</tbody>';

        return new HtmlString(
            '<div class="overflow-x-auto">'
            . '<table class="w-full border-collapse text-sm">'
            . $thead . $tbody
            . '</table></div>'
        );
    }

    private function renderMonitoringTable(): HtmlString
    {
        try {
            // Autohimiki: join products by integer ID (CAST), categories instead of kaspi_categories
            $rows = DB::table('autopilot_monitoring as am')
                ->join('autopilot_optimizations as ao', 'ao.id', '=', 'am.optimization_id')
                ->leftJoin('products as p', fn ($j) => $j
                    ->on(DB::raw('CAST(p.id AS CHAR)'), '=', 'am.entity_id')
                    ->where('am.entity_type', '=', 'product'))
                ->leftJoin('categories as c', fn ($j) => $j
                    ->on(DB::raw('CAST(c.id AS CHAR)'), '=', 'am.entity_id')
                    ->where('am.entity_type', '=', 'category'))
                ->orderByDesc('am.created_at')
                ->limit(80)
                ->select(
                    'am.id', 'am.entity_type', 'am.entity_id', 'am.status',
                    'am.baseline_clicks', 'am.baseline_impressions', 'am.baseline_position',
                    'am.cp14_clicks', 'am.cp28_clicks', 'am.cp56_clicks',
                    'am.status_updated_at', 'ao.published_at',
                    DB::raw("COALESCE(p.name, c.name, am.entity_id) as entity_name")
                )
                ->get();
        } catch (\Throwable) {
            $rows = collect();
        }

        if ($rows->isEmpty()) {
            return new HtmlString('<p class="text-sm text-gray-500 dark:text-gray-400 p-4">Нет страниц на мониторинге.</p>');
        }

        $statusClasses = [
            'monitoring'        => 'bg-blue-100 dark:bg-blue-900/40 text-blue-700 dark:text-blue-400',
            'positive'          => 'bg-green-100 dark:bg-green-900/40 text-green-700 dark:text-green-400',
            'neutral'           => 'bg-gray-100 dark:bg-gray-700 text-gray-600 dark:text-gray-300',
            'negative'          => 'bg-red-100 dark:bg-red-900/40 text-red-700 dark:text-red-400',
            'insufficient_data' => 'bg-amber-100 dark:bg-amber-900/40 text-amber-700 dark:text-amber-400',
            'interrupted'       => 'bg-gray-100 dark:bg-gray-700 text-gray-500 dark:text-gray-500',
        ];
        $statusLabels = [
            'monitoring' => 'На контроле', 'positive' => 'Положительная',
            'neutral' => 'Нейтральная', 'negative' => 'Отрицательная',
            'insufficient_data' => 'Нет данных', 'interrupted' => 'Прервано',
        ];

        $th = fn ($l) => "<th class='px-3 py-2 text-left text-xs uppercase text-gray-500 dark:text-gray-400 border-b border-gray-200 dark:border-gray-700'>{$l}</th>";

        $thead = '<thead><tr>'
            . $th('Страница') . $th('Базовые клики') . $th('14 дн.') . $th('28 дн.') . $th('56 дн.') . $th('Статус')
            . '</tr></thead>';

        $delta = function (?int $cp, int $base): string {
            if ($cp === null) return '—';
            if ($base === 0)  return (string) $cp;
            $pct  = round(($cp - $base) / $base * 100);
            $cls  = $pct >= 0 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400';
            $sign = $pct >= 0 ? '+' : '';
            return "<span class='{$cls}'>{$cp} ({$sign}{$pct}%)</span>";
        };

        $tbody = '<tbody>';
        foreach ($rows as $row) {
            $cls   = $statusClasses[$row->status] ?? 'bg-gray-100 dark:bg-gray-700 text-gray-600 dark:text-gray-300';
            $lbl   = $statusLabels[$row->status] ?? $row->status;
            $badge = "<span class='inline-block rounded px-2 py-0.5 text-xs {$cls}'>{$lbl}</span>";

            $tbody .= '<tr class="border-b border-gray-100 dark:border-gray-800 hover:bg-gray-50 dark:hover:bg-gray-800/50">'
                . "<td class='px-3 py-2 text-xs text-gray-900 dark:text-gray-100'>" . e(mb_substr($row->entity_name, 0, 35)) . "</td>"
                . "<td class='px-3 py-2 text-xs text-gray-500 dark:text-gray-400'>{$row->baseline_clicks}</td>"
                . "<td class='px-3 py-2 text-xs'>" . $delta($row->cp14_clicks, $row->baseline_clicks) . "</td>"
                . "<td class='px-3 py-2 text-xs'>" . $delta($row->cp28_clicks, $row->baseline_clicks) . "</td>"
                . "<td class='px-3 py-2 text-xs'>" . $delta($row->cp56_clicks, $row->baseline_clicks) . "</td>"
                . "<td class='px-3 py-2'>{$badge}</td>"
                . '</tr>';
        }
        $tbody .= '</tbody>';

        return new HtmlString(
            '<div class="overflow-x-auto">'
            . '<table class="w-full border-collapse text-sm">'
            . $thead . $tbody
            . '</table></div>'
        );
    }

    private function renderReportsControls(): HtmlString
    {
        $html = '<div class="flex flex-wrap gap-3 items-end mb-3">'
            . '<div><label class="text-xs text-gray-500 dark:text-gray-400">Период от</label><br>'
            . '<input type="date" wire:model="report_from" class="mt-1 bg-white dark:bg-gray-800 border border-gray-300 dark:border-gray-600 rounded-md px-3 py-1.5 text-sm text-gray-900 dark:text-gray-100 focus:outline-none focus:ring-2 focus:ring-purple-500"></div>'
            . '<div><label class="text-xs text-gray-500 dark:text-gray-400">Период до</label><br>'
            . '<input type="date" wire:model="report_to" class="mt-1 bg-white dark:bg-gray-800 border border-gray-300 dark:border-gray-600 rounded-md px-3 py-1.5 text-sm text-gray-900 dark:text-gray-100 focus:outline-none focus:ring-2 focus:ring-purple-500"></div>'
            . '<button wire:click="generateReport" class="bg-purple-600 hover:bg-purple-700 text-white rounded-md px-4 py-2 text-sm cursor-pointer border-0">Сформировать ZIP-отчёт</button>'
            . '</div>';
        return new HtmlString($html);
    }

    private function renderReportsTable(): HtmlString
    {
        try {
            $reports = AutopilotReport::orderByDesc('created_at')->limit(20)->get();
        } catch (\Throwable) {
            $reports = collect();
        }

        if ($reports->isEmpty()) {
            return new HtmlString('<p class="text-sm text-gray-500 dark:text-gray-400 py-3">Отчёты не сформированы. Используйте кнопку выше.</p>');
        }

        $statusClasses = [
            'ready'      => 'bg-green-100 dark:bg-green-900/40 text-green-700 dark:text-green-400',
            'generating' => 'bg-blue-100 dark:bg-blue-900/40 text-blue-700 dark:text-blue-400',
            'failed'     => 'bg-red-100 dark:bg-red-900/40 text-red-700 dark:text-red-400',
        ];
        $statusLabels = ['ready' => 'Готов', 'generating' => 'Генерация', 'failed' => 'Ошибка'];

        $th = fn ($l) => "<th class='px-3 py-2 text-left text-xs uppercase text-gray-500 dark:text-gray-400 border-b border-gray-200 dark:border-gray-700'>{$l}</th>";

        $thead = '<thead><tr>' . $th('Период') . $th('Статус') . $th('Размер') . $th('Дата') . $th('Скачать / Ошибка') . '</tr></thead>';

        $tbody = '<tbody>';
        foreach ($reports as $r) {
            $cls    = $statusClasses[$r->status] ?? 'bg-gray-100 dark:bg-gray-700 text-gray-600 dark:text-gray-300';
            $lbl    = $statusLabels[$r->status] ?? $r->status;
            $badge  = "<span class='inline-block rounded-full px-2 py-0.5 text-xs font-semibold {$cls}'>{$lbl}</span>";
            $size   = $r->file_size ? number_format($r->file_size / 1024, 1) . ' KB' : '—';
            $date   = substr($r->created_at ?? '', 0, 10);
            $period = e($r->period_from) . ' — ' . e($r->period_to);

            $action = '';
            if ($r->status === 'ready' && $r->file_path && !$r->file_deleted_at) {
                $url    = route('admin.reports.download', $r->id);
                $action = "<a href='" . e($url) . "' class='text-blue-600 dark:text-blue-400 hover:underline text-xs font-medium'>⬇ Скачать ZIP</a>";
            } elseif ($r->status === 'ready' && $r->file_deleted_at) {
                $deletedDate = $r->file_deleted_at->format('d.m.Y');
                $action = "<span class='text-xs text-gray-400 dark:text-gray-500'>Удалён {$deletedDate}</span>";
            } elseif ($r->status === 'failed' && $r->error_message) {
                $msg = mb_substr($r->error_message, 0, 200);
                $msg = preg_replace('#[A-Za-z]:\\\\[^\s]+#', '[path]', $msg);
                $msg = preg_replace('#/[a-z][a-z0-9/._-]*/[a-z][a-z0-9/._-]*\.php(:\d+)?#i', '[file]', $msg);
                $action = "<span class='text-xs text-red-600 dark:text-red-400'>" . e($msg) . '</span>';
            }

            $tbody .= '<tr class="border-b border-gray-100 dark:border-gray-800 hover:bg-gray-50 dark:hover:bg-gray-800/50">'
                . "<td class='px-3 py-2 text-xs text-gray-900 dark:text-gray-100'>{$period}</td>"
                . "<td class='px-3 py-2'>{$badge}</td>"
                . "<td class='px-3 py-2 text-xs text-gray-500 dark:text-gray-400'>{$size}</td>"
                . "<td class='px-3 py-2 text-xs text-gray-500 dark:text-gray-400'>{$date}</td>"
                . "<td class='px-3 py-2'>{$action}</td>"
                . '</tr>';
        }
        $tbody .= '</tbody>';

        return new HtmlString(
            '<div class="overflow-x-auto border border-gray-200 dark:border-gray-700 rounded-lg">'
            . '<table class="w-full border-collapse text-sm">'
            . $thead . $tbody
            . '</table></div>'
        );
    }
}
