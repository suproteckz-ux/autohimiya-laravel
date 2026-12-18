<?php

namespace App\Console\Commands;

use App\Models\GscSetting;
use App\Services\Gsc\GscSyncService;
use Illuminate\Console\Command;

/**
 * Memory-safe recovery/backfill for gsc_page_query_stats.
 *
 * Processes one calendar day per iteration — peak memory stays below 100 MB
 * regardless of import range. Saves a checkpoint after each day so the import
 * survives OOM crashes or timeouts and can resume where it left off.
 *
 * Usage:
 *   php artisan gsc:sync-page-queries                       # last 16 months, resume if checkpoint exists
 *   php artisan gsc:sync-page-queries --months=3            # last 3 months
 *   php artisan gsc:sync-page-queries --reset               # ignore checkpoint, restart from beginning
 *   php artisan gsc:sync-page-queries --page-size=500       # smaller API page (more memory headroom)
 *   php artisan gsc:sync-page-queries --setting-id=2
 */
class GscSyncPageQueries extends Command
{
    protected $signature = 'gsc:sync-page-queries
                            {--setting-id=    : ID of the gsc_settings row (defaults to active)}
                            {--months=16      : Number of months of history to import}
                            {--page-size=1000 : GSC API rows per single-day request (1–25000)}
                            {--reset          : Ignore checkpoint and restart from the beginning}';

    protected $description = 'Import or recover gsc_page_query_stats (memory-safe, resumable)';

    public function handle(GscSyncService $sync): int
    {
        $settingId = $this->option('setting-id');
        $months    = (int) $this->option('months');
        $pageSize  = (int) $this->option('page-size');
        $resume    = !$this->option('reset');

        if ($pageSize < 1 || $pageSize > 25000) {
            $this->error('--page-size must be between 1 and 25000.');
            return self::FAILURE;
        }

        $setting = $settingId
            ? GscSetting::find($settingId)
            : GscSetting::active();

        if (!$setting) {
            $this->error('No active GSC setting found. Use --setting-id to specify one.');
            return self::FAILURE;
        }

        $this->info("GSC setting : #{$setting->id} — {$setting->site_url}");
        $this->info("Period      : last {$months} months");
        $this->info("Page-size   : {$pageSize} rows/request");
        $this->info("Resume      : " . ($resume ? 'yes (--reset to restart from scratch)' : 'no (checkpoint cleared)'));
        $this->line('');

        $log = $sync->runPageQuerySync(
            setting:  $setting,
            months:   $months,
            pageSize: $pageSize,
            resume:   $resume,
            progress: function (string $date, int $daySaved, int $totalSaved, int $peakBytes) {
                $memMb = round($peakBytes / 1048576, 1);
                $this->line("  {$date}  saved={$daySaved}  total={$totalSaved}  peak={$memMb} MB");
            },
        );

        $this->line('');
        $peakMb = round(memory_get_peak_usage(true) / 1048576, 1);

        if ($log->status === 'completed') {
            $this->info("Done. Rows imported : {$log->rows_imported}");
            $this->info("Peak memory        : {$peakMb} MB");
            return self::SUCCESS;
        }

        $this->error("Sync failed: {$log->error_message}");
        $this->warn("Checkpoint preserved — run again (without --reset) to continue from last good day.");
        $this->warn("Peak memory: {$peakMb} MB");
        return self::FAILURE;
    }
}
