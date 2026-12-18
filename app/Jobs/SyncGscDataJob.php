<?php

namespace App\Jobs;

use App\Models\GscSetting;
use App\Services\Gsc\GscSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

// $timeout=300 must stay below config queue.connections.database.retry_after (360).
// If timeout >= retry_after, the queue driver re-releases the job while it is still
// running, causing a second worker to pick it up and start a duplicate sync.
// The checkpoint system in GscSyncService allows safe resumption if interrupted.
class SyncGscDataJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 1;
    public int $timeout = 300;

    public function __construct(
        public readonly int    $settingId,
        public readonly string $type = 'incremental', // 'incremental' | 'initial'
    ) {}

    public function handle(GscSyncService $sync): void
    {
        $setting = GscSetting::find($this->settingId);
        if (!$setting) {
            Log::warning("SyncGscDataJob: setting #{$this->settingId} not found");
            return;
        }

        if ($this->type === 'initial') {
            $log = $sync->runInitialSync($setting);
        } else {
            $log = $sync->runIncrementalSync($setting);
        }

        if ($log->status !== 'completed') {
            Log::error("SyncGscDataJob ({$this->type}): failed", ['error' => $log->error_message]);
            $this->fail(new \RuntimeException($log->error_message ?? 'GSC sync failed'));
        }
    }

    public function uniqueId(): string
    {
        return "gsc-sync-{$this->settingId}-{$this->type}";
    }
}
