<?php

namespace App\Jobs;

use App\Models\AutopilotReport;
use App\Models\AutopilotRun;
use App\Services\Autopilot\WeeklyReportExporter;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class GenerateAutopilotReportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 1;
    public int $timeout = 300;

    public function __construct(
        public readonly ?string $periodFrom = null,
        public readonly ?string $periodTo   = null,
    ) {}

    public function handle(): void
    {
        $to   = $this->periodTo   ? Carbon::parse($this->periodTo)   : now()->subDays(1);
        $from = $this->periodFrom ? Carbon::parse($this->periodFrom) : $to->copy()->subDays(6);

        $run    = AutopilotRun::create(['type' => 'report', 'status' => 'running', 'started_at' => now()]);
        $report = AutopilotReport::create([
            'period_from' => $from->toDateString(),
            'period_to'   => $to->toDateString(),
            'status'      => 'generating',
            'run_id'      => $run->id,
        ]);

        try {
            (new WeeklyReportExporter())->generate($report);
            $run->markCompleted();
            Log::info("GenerateAutopilotReportJob: report #{$report->id} ready.");
        } catch (\Throwable $e) {
            $report->markFailed($e->getMessage());
            $run->markFailed($e->getMessage());
            Log::error("GenerateAutopilotReportJob: failed", ['error' => $e->getMessage()]);
            $this->fail($e);
        }
    }

    public function uniqueId(): string
    {
        $to = $this->periodTo ?? today()->subDay()->toDateString();
        return 'autopilot-report-' . $to;
    }
}
