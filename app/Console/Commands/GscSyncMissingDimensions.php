<?php

namespace App\Console\Commands;

use App\Models\GscSetting;
use App\Services\Gsc\GscSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Safely imports missing GSC dimensions without truncating existing data.
 * Idempotent — uses UPSERT. Safe to run multiple times.
 *
 * Usage:
 *   php artisan gsc:sync-missing-dimensions               # auto-detect empty dims
 *   php artisan gsc:sync-missing-dimensions --dim=page    # one dimension
 *   php artisan gsc:sync-missing-dimensions --months=3    # limit period
 *   php artisan gsc:sync-missing-dimensions --dry-run     # show plan only
 *   php artisan gsc:sync-missing-dimensions --reset-ckpt  # ignore checkpoint, start fresh
 */
class GscSyncMissingDimensions extends Command
{
    protected $signature = 'gsc:sync-missing-dimensions
                            {--setting-id=    : ID gsc_settings (по умолчанию активный)}
                            {--dim=           : Конкретное измерение: daily|page|query|page_query|country|device}
                            {--months=16      : Глубина истории в месяцах}
                            {--page-size=1000 : Строк GSC API за один запрос}
                            {--dry-run        : Показать план без обращения к API}
                            {--reset-ckpt     : Игнорировать checkpoint, начать сначала}';

    protected $description = 'Дозагрузка недостающих измерений GSC без удаления существующих данных';

    private array $tables = [
        'daily'      => 'gsc_daily_stats',
        'page'       => 'gsc_page_stats',
        'query'      => 'gsc_query_stats',
        'page_query' => 'gsc_page_query_stats',
        'country'    => 'gsc_country_stats',
        'device'     => 'gsc_device_stats',
    ];

    public function handle(GscSyncService $sync): int
    {
        $settingId  = $this->option('setting-id');
        $dimFilter  = $this->option('dim');
        $months     = (int) $this->option('months');
        $pageSize   = (int) $this->option('page-size');
        $dryRun     = (bool) $this->option('dry-run');
        $resetCkpt  = (bool) $this->option('reset-ckpt');

        $setting = $settingId ? GscSetting::find($settingId) : GscSetting::active();
        if (!$setting) { $this->error('GSC setting не найден.'); return self::FAILURE; }

        $this->info("GSC Setting : #{$setting->id} — {$setting->site_url}");
        $this->info("Period      : last {$months} months");
        if ($dryRun) $this->warn('DRY RUN — API не вызывается');
        $this->line('');

        // Show current row counts
        $this->line('Текущее состояние:');
        $counts  = [];
        foreach ($this->tables as $dim => $table) {
            $n = 0;
            try { $n = DB::table($table)->where('gsc_setting_id', $setting->id)->count(); } catch (\Throwable) {}
            $counts[$dim] = $n;
            $this->line(sprintf('  %-12s : %s rows', $dim, number_format($n)));
        }
        $this->line('');

        // Determine which dims to import
        if ($dimFilter) {
            if (!isset($this->tables[$dimFilter])) {
                $this->error("Неизвестное измерение: {$dimFilter}. Допустимые: " . implode(', ', array_keys($this->tables)));
                return self::FAILURE;
            }
            $targets = [$dimFilter];
        } else {
            $targets = array_keys(array_filter($counts, fn ($n) => $n === 0));
        }

        if (empty($targets)) {
            $this->info('Все измерения содержат данные. Используйте --dim для принудительного импорта.');
            return self::SUCCESS;
        }

        $this->line('К импорту: ' . implode(', ', $targets));

        // Warn about dimensions that require a full sync
        $needFullSync = array_intersect($targets, ['daily', 'country', 'device']);
        if (!empty($needFullSync) && !in_array('page', $targets) && !in_array('query', $targets) && !in_array('page_query', $targets)) {
            $this->warn(
                'Измерения daily/country/device импортируются только через полный синк (gsc:sync-incremental или «Полный импорт» в настройках GSC). '
                . 'Запустите «Полный импорт (16 мес.)» в /admin/gsc-settings — он безопасен (UPSERT).'
            );
        }

        if ($dryRun) {
            $this->info('DRY RUN завершён.');
            return self::SUCCESS;
        }

        $exitCode = self::SUCCESS;
        foreach ($targets as $dim) {
            $this->line("── Импорт: {$dim} ──");
            $log = $this->importDimension($sync, $setting, $dim, $months, $pageSize, !$resetCkpt);

            if (!$log) {
                $this->warn("  {$dim}: не поддерживается отдельно — используйте «Полный импорт».");
                continue;
            }

            if ($log->status === 'completed') {
                $this->info("  Готово. Строк: {$log->rows_imported}");
            } else {
                $this->error("  Ошибка: {$log->error_message}");
                $exitCode = self::FAILURE;
            }
        }

        return $exitCode;
    }

    private function importDimension(
        GscSyncService $sync,
        GscSetting $setting,
        string $dim,
        int $months,
        int $pageSize,
        bool $resume,
    ): ?object {
        return match ($dim) {
            'page'       => $sync->runPageStatsSync($setting, $months, $pageSize, $resume),
            'query'      => $sync->runQueryStatsSync($setting, $months, $pageSize, $resume),
            'page_query' => $sync->runPageQuerySync($setting, $months, $pageSize, $resume),
            default      => null,
        };
    }
}
