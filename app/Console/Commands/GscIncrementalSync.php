<?php

namespace App\Console\Commands;

use App\Models\GscSetting;
use App\Services\Gsc\GscSyncService;
use Illuminate\Console\Command;

/**
 * Daily incremental GSC sync — called by the scheduler.
 * Imports the last 5 days of data for all dimensions.
 */
class GscIncrementalSync extends Command
{
    protected $signature   = 'gsc:sync-incremental {--setting-id= : ID of the gsc_settings row (defaults to active)}';
    protected $description = 'Run daily incremental GSC sync (last 5 days, all dimensions)';

    public function handle(GscSyncService $sync): int
    {
        $settingId = $this->option('setting-id');

        $setting = $settingId
            ? GscSetting::find($settingId)
            : GscSetting::active();

        if (!$setting) {
            $this->warn('No active GSC setting — skipping incremental sync.');
            return self::SUCCESS;
        }

        $log = $sync->runIncrementalSync($setting);

        if ($log->status === 'completed') {
            $this->info("GSC incremental sync completed. Rows: {$log->rows_imported}");
            return self::SUCCESS;
        }

        $this->error("GSC incremental sync failed: {$log->error_message}");
        return self::FAILURE;
    }
}
