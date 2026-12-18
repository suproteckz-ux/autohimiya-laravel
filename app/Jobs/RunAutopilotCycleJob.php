<?php

namespace App\Jobs;

use App\Models\AutopilotSetting;
use App\Services\Autopilot\AutopilotOrchestrator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class RunAutopilotCycleJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 1;
    // analysis (fast) + up to 5 AI calls × 90 s each = 450 s + buffer
    public int $timeout = 540;

    public function handle(): void
    {
        $lock = Cache::lock('autopilot-daily-cycle', 600);
        if (!$lock->get()) {
            Log::info('RunAutopilotCycleJob: already running, skipping.');
            return;
        }

        try {
            if (!AutopilotSetting::isEnabled()) {
                Log::info('RunAutopilotCycleJob: autopilot disabled, skipping.');
                return;
            }

            (new AutopilotOrchestrator())->runDailyCycle();
        } finally {
            $lock->release();
        }
    }

    public function uniqueId(): string
    {
        return 'autopilot-cycle-' . today()->toDateString();
    }
}
