<?php

namespace App\Console\Commands;

use App\Models\GscSetting;
use App\Services\Gsc\GscSyncService;
use Illuminate\Console\Command;

/**
 * Full initial GSC import — runs dimension-by-dimension with checkpoints.
 *
 * Safe to interrupt and re-run: page / query / page_query resume from the last
 * completed day.  daily / country / device are small and always re-imported.
 *
 * Usage (Plesk PHP console):
 *   php artisan gsc:sync-initial                      # all dims, 16 months, resume
 *   php artisan gsc:sync-initial --dim=page           # one dimension only
 *   php artisan gsc:sync-initial --months=3           # shorter range
 *   php artisan gsc:sync-initial --reset              # ignore checkpoints, start fresh
 *   php artisan gsc:sync-initial --page-size=500      # smaller API pages (less memory)
 */
class GscSyncInitialCommand extends Command
{
    protected $signature   = 'gsc:sync-initial
                                {--months=16      : Months of history to import}
                                {--setting-id=    : ID of the gsc_settings row (defaults to active)}
                                {--dim=           : Import only one dimension: daily|country|device|page|query|page_query}
                                {--reset          : Ignore checkpoints and restart from the beginning}
                                {--page-size=1000 : GSC API rows per single-day request (1–25000)}';

    protected $description = 'Run full initial GSC import directly (no queue — safe for Plesk console)';

    // Small dimensions: fast (< 30 s), no per-day checkpoints needed.
    private const SMALL_DIMS = ['daily', 'country', 'device'];

    // Large dimensions: day-by-day with resumable checkpoints.
    private const LARGE_DIMS = ['page', 'query', 'page_query'];

    public function handle(GscSyncService $sync): int
    {
        $settingId = $this->option('setting-id');
        $months    = max(1, (int) $this->option('months'));
        $pageSize  = (int) $this->option('page-size');
        $dimFilter = $this->option('dim');
        $reset     = (bool) $this->option('reset');

        if ($pageSize < 1 || $pageSize > 25000) {
            $this->error('--page-size must be between 1 and 25000.');
            return self::FAILURE;
        }

        $setting = $settingId
            ? GscSetting::find($settingId)
            : GscSetting::active();

        if (!$setting) {
            $this->error('No active GSC setting found. Configure GSC in the admin panel first.');
            return self::FAILURE;
        }

        if (!$setting->hasKey()) {
            $this->error('GSC service account key not configured. Add it via Admin → GSC Settings.');
            return self::FAILURE;
        }

        $this->info("GSC setting : #{$setting->id} — {$setting->site_url}");
        $this->info("Period      : last {$months} month(s)");
        $this->info("Page-size   : {$pageSize} rows/request");
        $this->info("Checkpoints : " . ($reset ? 'reset (--reset)' : 'resume if exists'));
        $this->line('');

        if ($dimFilter !== null) {
            $allDims = array_merge(self::SMALL_DIMS, self::LARGE_DIMS);
            if (!in_array($dimFilter, $allDims, true)) {
                $this->error("Unknown dimension: {$dimFilter}. Valid: " . implode(', ', $allDims));
                return self::FAILURE;
            }
            return $this->importDimension($sync, $setting, $dimFilter, $months, $pageSize, !$reset);
        }

        $exitCode = self::SUCCESS;

        // Small dimensions first — fast, full re-import, no checkpoint needed
        foreach (self::SMALL_DIMS as $dim) {
            $this->line("── {$dim} ──");
            $code = $this->importDimension($sync, $setting, $dim, $months, $pageSize, false);
            if ($code !== self::SUCCESS) {
                $exitCode = $code;
            }
        }

        // Large dimensions — day-by-day with resumable checkpoints
        foreach (self::LARGE_DIMS as $dim) {
            $this->line("\n── {$dim} ──");
            $code = $this->importDimension($sync, $setting, $dim, $months, $pageSize, !$reset);
            if ($code !== self::SUCCESS) {
                $exitCode = $code;
            }
        }

        $this->line('');
        if ($exitCode === self::SUCCESS) {
            $this->info('All dimensions imported successfully.');
        } else {
            $this->warn('One or more dimensions failed. Re-run to resume from checkpoints.');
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
    ): int {
        $progress = in_array($dim, self::LARGE_DIMS)
            ? function (string $date, int $daySaved, int $totalSaved, int $peakBytes): void {
                $memMb = round($peakBytes / 1048576, 1);
                $this->line("  {$date}  saved={$daySaved}  total={$totalSaved}  peak={$memMb} MB");
            }
            : null;

        $log = match ($dim) {
            'page'       => $sync->runPageStatsSync($setting, $months, $pageSize, $resume, $progress),
            'query'      => $sync->runQueryStatsSync($setting, $months, $pageSize, $resume, $progress),
            'page_query' => $sync->runPageQuerySync($setting, $months, $pageSize, $resume, $progress),
            // Small dims: use JOB_LOCK_TTL (330 s) — they complete in seconds
            default      => $sync->runDimensionSync($setting, $dim, $months, resume: false),
        };

        if (!$log) {
            $this->warn("  {$dim}: not supported standalone.");
            return self::SUCCESS;
        }

        if ($log->status === 'completed') {
            $this->info("  ✓ rows: {$log->rows_imported}");
            return self::SUCCESS;
        }

        $this->error("  ✗ {$log->error_message}");
        if (in_array($dim, self::LARGE_DIMS)) {
            $this->warn("  Checkpoint preserved — re-run to continue from last day.");
        }
        return self::FAILURE;
    }
}
