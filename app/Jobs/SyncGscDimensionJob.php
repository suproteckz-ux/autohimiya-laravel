<?php

namespace App\Jobs;

use App\Models\GscSetting;
use App\Services\Gsc\GscSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

// Timeout/retry budget:
//   $timeout = 280 s  — PHP process killed after 280 s
//   retry_after = 360 s — queue releases reserved job after 360 s
//   GscSyncService::JOB_LOCK_TTL = 330 s — cache lock expires at 330 s
//
//   Timeline per attempt:
//     T=0:   job starts, service acquires cache lock (330 s TTL)
//     T=280: PHP process killed (timeout)
//     T=330: cache lock expires (before retry_after)
//     T=360: queue releases job back (retry_after)
//     T=360+: next worker picks up, lock is free, resumes from checkpoint ✓
//
//   ShouldBeUnique is NOT used because it holds a unique lock across retries.
//   When the PHP process is killed the unique lock is never released, so the
//   re-attempt after retry_after would be treated as a duplicate and discarded.
//   Mutual exclusion is instead provided by the cache lock in runStandaloneSync()
//   with JOB_LOCK_TTL (330 s < retry_after 360 s).
//
//   tries=50: each attempt processes ~280 s of data via checkpoint.
//   retryUntil(): hard 24-hour ceiling so the job doesn't retry forever.
class SyncGscDimensionJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 50;
    public int $timeout = 280;

    /**
     * @param  string $dim    One of: daily, page, query, page_query, country, device
     * @param  int    $months History depth (1–16)
     * @param  bool   $resume Whether to resume from checkpoint if one exists
     */
    public function __construct(
        public readonly int    $settingId,
        public readonly string $dim,
        public readonly int    $months = 16,
        public readonly bool   $resume = true,
    ) {}

    public function retryUntil(): \DateTime
    {
        return now()->addHours(24);
    }

    public function handle(GscSyncService $sync): void
    {
        $setting = GscSetting::find($this->settingId);
        if (!$setting) {
            Log::warning("SyncGscDimensionJob: setting #{$this->settingId} not found");
            return;
        }

        $log = $sync->runDimensionSync($setting, $this->dim, $this->months, $this->resume);

        if (!$log) {
            Log::warning("SyncGscDimensionJob: dim={$this->dim} not supported (returned null)");
            return;
        }

        if ($log->status === 'completed') {
            return; // success
        }

        // 'failed' status means the cache lock was held by a concurrent process,
        // or the sync threw an exception. The job will be re-attempted automatically
        // after retry_after if the lock has expired (JOB_LOCK_TTL=330 < retry_after=360).
        if (str_contains($log->error_message ?? '', 'sync already running')) {
            Log::info("SyncGscDimensionJob ({$this->dim}): lock contention, will retry after retry_after");
            $this->release(10); // yield quickly; lock should expire before next attempt
            return;
        }

        Log::error("SyncGscDimensionJob ({$this->dim}): failed", ['error' => $log->error_message]);
        $this->fail(new \RuntimeException($log->error_message ?? "GSC {$this->dim} sync failed"));
    }
}
