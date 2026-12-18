<?php

namespace App\Console\Commands;

use App\Models\GscSetting;
use App\Services\Gsc\GscSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Standalone recovery for GSC sync logs left in status=running after a process crash.
 * Scheduled hourly so stale logs are caught even when no new sync runs trigger cleanup.
 * Uses type-aware thresholds: dimension jobs (JOB_LOCK_TTL+180=510 s), batch (LOCK_TTL=7200 s).
 */
class GscRecoverStaleLogs extends Command
{
    protected $signature   = 'gsc:recover-stale-logs
                              {--setting-id= : Specific gsc_settings row (defaults to all active)}
                              {--dry-run      : Report without updating}';

    protected $description = 'Mark hung GSC sync logs (status=running past type-appropriate TTL) as interrupted';

    public function handle(GscSyncService $sync): int
    {
        $settingId = $this->option('setting-id');
        $dryRun    = (bool) $this->option('dry-run');

        $settings = $settingId
            ? GscSetting::where('id', $settingId)->get()
            : GscSetting::where('is_active', true)->get();

        if ($settings->isEmpty()) {
            $this->warn('No GSC settings found — nothing to recover.');
            return self::SUCCESS;
        }

        $total = 0;

        foreach ($settings as $setting) {
            if ($dryRun) {
                // In dry-run mode count without updating
                $count = \Illuminate\Support\Facades\DB::table('gsc_sync_logs')
                    ->where('gsc_setting_id', $setting->id)
                    ->where('status', 'running')
                    ->where(function ($q) {
                        $q->where(function ($inner) {
                            $inner->whereIn('type', ['page_stats', 'query_stats', 'page_query', 'daily', 'country', 'device'])
                                  ->where('started_at', '<', now()->subSeconds(510));
                        })->orWhere(function ($inner) {
                            $inner->whereNotIn('type', ['page_stats', 'query_stats', 'page_query', 'daily', 'country', 'device'])
                                  ->where('started_at', '<', now()->subSeconds(7200));
                        });
                    })
                    ->count();
                $this->line("[dry-run] Setting #{$setting->id}: {$count} stale log(s) would be marked interrupted.");
                $total += $count;
            } else {
                $count = $sync->markStaleSyncLogs($setting);
                if ($count > 0) {
                    $this->info("Setting #{$setting->id}: {$count} stale log(s) marked as interrupted.");
                    Log::info("gsc:recover-stale-logs: {$count} log(s) marked interrupted for setting #{$setting->id}");
                } else {
                    $this->line("Setting #{$setting->id}: no stale logs found.");
                }
                $total += $count;
            }
        }

        $verb = $dryRun ? 'would be marked' : 'marked';
        $this->info("Total: {$total} log(s) {$verb} as interrupted.");
        return self::SUCCESS;
    }
}
