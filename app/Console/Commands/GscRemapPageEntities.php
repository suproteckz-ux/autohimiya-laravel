<?php

namespace App\Console\Commands;

use App\Models\GscSetting;
use App\Services\Gsc\GscSyncService;
use Illuminate\Console\Command;

/**
 * Re-resolves entity_type / entity_id for gsc_page_stats rows where entity_type IS NULL.
 *
 * Usage:
 *   php artisan gsc:remap-entities                # active GSC setting
 *   php artisan gsc:remap-entities --setting-id=2
 */
class GscRemapPageEntities extends Command
{
    protected $signature   = 'gsc:remap-entities {--setting-id= : ID of the gsc_settings row (defaults to active)}';
    protected $description = 'Re-resolve entity mapping for gsc_page_stats rows where entity_type is null';

    public function handle(GscSyncService $sync): int
    {
        $settingId = $this->option('setting-id');

        $setting = $settingId
            ? GscSetting::find($settingId)
            : GscSetting::active();

        if (!$setting) {
            $this->error('No active GSC setting found. Use --setting-id to specify one.');
            return self::FAILURE;
        }

        $this->info("GSC setting : #{$setting->id} — {$setting->site_url}");
        $this->line('Re-resolving entity mapping for null rows...');
        $this->line('');

        $updated = $sync->remapEntities(
            $setting,
            progress: function (int $processed, int $updated) {
                $this->line("  processed={$processed}  resolved={$updated}");
            },
        );

        $this->line('');
        $this->info("Done. Rows resolved: {$updated}");
        return self::SUCCESS;
    }
}
