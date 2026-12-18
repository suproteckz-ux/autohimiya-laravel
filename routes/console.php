<?php

use App\Enums\AutomationType;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('automation:scheduler-heartbeat')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('automation:run-pending --limit=1')
    ->everyMinute()
    ->withoutOverlapping(12)
    ->appendOutputTo(storage_path('logs/automation-run-pending.log'));

Schedule::command('automation:scheduler-heartbeat --queue')
    ->everyFiveMinutes()
    ->withoutOverlapping();

Schedule::command('queue:work --stop-when-empty --tries=3 --timeout=120')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/automation-queue-work.log'));

Schedule::command('automation:queue --type='.AutomationType::PalomaSyncRemains->value.' --source=scheduler')
    ->everyFifteenMinutes()
    ->between('09:00', '20:00')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/automation-paloma-sync.log'));

Schedule::command('automation:queue --type='.AutomationType::KaspiResolveWidgetUrls->value.' --source=scheduler')
    ->dailyAt('01:00')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/automation-kaspi-resolve.log'));

Schedule::command('automation:queue --type='.AutomationType::KaspiImportContent->value.' --source=scheduler')
    ->dailyAt('01:40')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/automation-kaspi-import.log'));

Schedule::command('automation:queue --type='.AutomationType::CatalogQualityReport->value.' --source=scheduler')
    ->dailyAt('02:30')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/automation-catalog-quality.log'));

Schedule::command('automation:queue --type='.AutomationType::AutomationHealth->value.' --source=scheduler')
    ->hourly()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/automation-health.log'));

// ════════════════════════════════════════════════════════════════
// SEO модуль (AX-SEO-01)
// ════════════════════════════════════════════════════════════════

// ── GSC: ежедневный инкрементальный синк ─────────────────────
Schedule::command('gsc:sync-incremental')
    ->dailyAt('02:00')
    ->name('seo:gsc-incremental-sync')
    ->withoutOverlapping(30)
    ->onFailure(function () {
        Log::error('SEO: GSC инкрементальный синк завершился с ошибкой');
    });

// ── GSC: восстановление зависших логов ───────────────────────
Schedule::command('gsc:recover-stale-logs')
    ->hourly()
    ->name('seo:gsc-recover-stale-logs')
    ->withoutOverlapping(5)
    ->onFailure(function () {
        Log::warning('SEO: gsc:recover-stale-logs завершился с ошибкой');
    });

// ── SEO: генерация для новых товаров ─────────────────────────
Schedule::command('seo:seed-new-products', ['--limit=50'])
    ->dailyAt('01:00')
    ->name('seo:seed-new-products')
    ->withoutOverlapping(30)
    ->onFailure(function () {
        Log::warning('SEO: seo:seed-new-products завершился с ошибкой');
    });

// ── Sitemap: ежедневный сброс кэша ───────────────────────────
Schedule::command('sitemap:refresh')
    ->dailyAt('04:00')
    ->name('sitemap:refresh')
    ->withoutOverlapping()
    ->onFailure(function () {
        Log::warning('SEO: sitemap:refresh завершился с ошибкой');
    });

// ── GSC: отправка sitemap в Google ───────────────────────────
Schedule::command('gsc:submit-sitemap')
    ->weeklyOn(1, '04:30')
    ->name('seo:gsc-submit-sitemap')
    ->withoutOverlapping()
    ->onFailure(function () {
        Log::warning('SEO: gsc:submit-sitemap завершился с ошибкой');
    });

// ── Autopilot: ежедневный цикл (только если включён) ─────────
// Автопилот ОТКЛЮЧЁН по умолчанию. Включить только после приёмки владельцем.
Schedule::call(function () {
    if (!\App\Models\AutopilotSetting::isEnabled()) return;
    \App\Jobs\RunAutopilotCycleJob::dispatch()->onQueue('default');
})
    ->dailyAt('03:00')
    ->name('seo:autopilot-cycle')
    ->withoutOverlapping(60)
    ->onFailure(function () {
        Log::error('SEO: Автопилот — ежедневный цикл завершился с ошибкой');
    });

// ── SEO: еженедельный ZIP-отчёт (день/время из настроек) ──────
Schedule::call(function () {
    try {
        $setting = \App\Models\AutopilotSetting::first();
        if (!$setting || !$setting->weekly_report_enabled) return;

        $schedDay  = $setting->weekly_report_day  ?? 'sunday';
        $schedTime = $setting->weekly_report_time ?? '03:30';

        $dayMap = [
            'sunday'    => \Carbon\Carbon::SUNDAY,
            'monday'    => \Carbon\Carbon::MONDAY,
            'tuesday'   => \Carbon\Carbon::TUESDAY,
            'wednesday' => \Carbon\Carbon::WEDNESDAY,
            'thursday'  => \Carbon\Carbon::THURSDAY,
            'friday'    => \Carbon\Carbon::FRIDAY,
            'saturday'  => \Carbon\Carbon::SATURDAY,
        ];
        $targetDay = $dayMap[$schedDay] ?? \Carbon\Carbon::SUNDAY;
        [$targetH, $targetM] = array_map('intval', explode(':', $schedTime . ':00'));

        if (now()->dayOfWeek !== $targetDay) return;
        if (now()->hour !== $targetH || now()->minute !== $targetM) return;

        $to   = now()->subDay()->toDateString();
        $from = now()->subDays(7)->toDateString();

        \App\Jobs\GenerateAutopilotReportJob::dispatch($from, $to)->onQueue('default');
    } catch (\Throwable $e) {
        Log::error('SEO: Ошибка запуска еженедельного отчёта: ' . $e->getMessage());
    }
})
    ->everyMinute()
    ->name('seo:weekly-report')
    ->withoutOverlapping(60);

// ── Autopilot: ежемесячная очистка старых отчётов ────────────
Schedule::command('autopilot:prune-reports')
    ->monthly()
    ->at('04:00')
    ->name('seo:prune-autopilot-reports')
    ->withoutOverlapping();

// ── Мониторинг эффективности автопилота ──────────────────────
Schedule::call(function () {
    if (!\App\Models\AutopilotSetting::isEnabled()) return;
    try {
        $monitor = app(\App\Services\Autopilot\EffectivenessMonitor::class);
        $monitor->updateAll();
    } catch (\Throwable $e) {
        Log::warning('SEO: Мониторинг эффективности — ошибка: ' . $e->getMessage());
    }
})
    ->dailyAt('04:00')
    ->name('seo:effectiveness-monitor')
    ->withoutOverlapping(30);
