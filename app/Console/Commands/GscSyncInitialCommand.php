<?php

namespace App\Console\Commands;

use App\Models\GscSetting;
use App\Services\Gsc\GscSyncService;
use Illuminate\Console\Command;

/**
 * One-time full import of GSC data for the last 16 months.
 *
 * Run this directly via Plesk PHP console instead of using the queue —
 * the queue worker timeout (120 s) is too short for the initial import (~5 min).
 *
 * Usage:
 *   php artisan gsc:sync-initial
 *   php artisan gsc:sync-initial --months=3   (shorter range for testing)
 */
class GscSyncInitialCommand extends Command
{
    protected $signature   = 'gsc:sync-initial
                                {--months=16  : How many months back to import (default 16)}
                                {--setting-id= : ID of the gsc_settings row (defaults to active)}';

    protected $description = 'Run full initial GSC import directly (no queue — safe for Plesk console)';

    public function handle(GscSyncService $sync): int
    {
        $settingId = $this->option('setting-id');
        $months    = max(1, (int) $this->option('months'));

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

        $this->info("Starting full GSC import for: {$setting->site_url}");
        $this->info("Period: last {$months} month(s). This may take several minutes...");

        $log = $sync->runInitialSync($setting, $months);

        if ($log->status === 'completed') {
            $this->info("✓ Import completed. Rows imported: {$log->rows_imported}");
            $this->info("  Range: {$log->date_from} → {$log->date_to}");
            return self::SUCCESS;
        }

        $this->error("✗ Import failed: {$log->error_message}");
        return self::FAILURE;
    }
}
