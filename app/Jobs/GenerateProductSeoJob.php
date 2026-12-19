<?php

namespace App\Jobs;

use App\Exceptions\BatchCancelledException;
use App\Exceptions\BudgetLimitException;
use App\Models\AutopilotSetting;
use App\Models\SeoDraft;
use App\Models\SeoAiSetting;
use App\Models\SeoGenerationBatch;
use App\Services\Seo\SeoGenerationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class GenerateProductSeoJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 2;
    public int $timeout = 300;

    /**
     * @param string $source 'auto' | 'manual'
     *   'auto'   — dispatched by seo:seed-new-products (scheduler).
     *              Respects AutopilotSetting::is_enabled, requires positive budget,
     *              and uses the unified publish policy.
     *   'manual' — dispatched by admin UI / batch tool.
     *              Bypasses the is_enabled gate and zero-budget guard.
     */
    public function __construct(
        public readonly int    $productId,
        public readonly bool   $overwritePublished = false,
        public readonly ?int   $batchId = null,
        public readonly string $source = 'auto',
    ) {}

    public function handle(SeoGenerationService $seoGen): void
    {
        // Autopilot gate: only for scheduler-dispatched jobs (source='auto', no batch context).
        // Jobs with a batchId originate from the admin batch UI and must always run,
        // even when autopilot is disabled — also covers jobs serialised before the
        // `source` parameter existed (they default to 'auto' on deserialisation).
        if ($this->source === 'auto' && $this->batchId === null && !AutopilotSetting::isEnabled()) {
            $this->delete();
            return;
        }

        // Batch control
        if ($this->batchId) {
            $batchStatus = SeoGenerationBatch::where('id', $this->batchId)->value('status');
            if ($batchStatus === 'cancelled') {
                Log::info("GenerateProductSeoJob: batch cancelled — discarding [product #{$this->productId}]");
                $this->updateBatch('skipped');
                return;
            }
            if ($batchStatus === 'failed') {
                // Batch was aborted (e.g. budget exhausted). Discard silently — do NOT
                // increment any counter; the batch is already closed.
                $this->delete();
                return;
            }
            if ($batchStatus === 'paused') {
                $this->release(300);
                return;
            }
        }

        $existing = SeoDraft::forEntity('product', (string) $this->productId)
            ->orderByDesc('created_at')
            ->first();

        // Deduplication — always skip complete+published (unless forced by manual override)
        if (!$this->overwritePublished && $existing?->status === 'published' && $existing->isComplete()) {
            Log::info("GenerateProductSeoJob: skipped complete published SEO [product #{$this->productId}]");
            $this->updateBatch('skipped');
            return;
        }

        // Auto: additionally skip if a recent (< 24 h) pending/draft exists
        if ($this->source === 'auto'
            && $existing
            && in_array($existing->status, ['draft', 'pending'], true)
            && $existing->generated_at
            && $existing->generated_at->gt(now()->subHours(24))
        ) {
            Log::info("GenerateProductSeoJob: skipped — recent draft exists [product #{$this->productId}, status={$existing->status}]");
            $this->updateBatch('skipped');
            return;
        }

        $batchId     = $this->batchId;
        $cancelCheck = $batchId
            ? fn () => SeoGenerationBatch::where('id', $batchId)->value('status') === 'cancelled'
            : null;

        try {
            $seoGen->generateForProduct(
                $this->productId,
                overwritePublished: $this->overwritePublished,
                cancelCheck:        $cancelCheck,
                source:             $this->source,
            );
            $this->updateBatch('success');
            $this->updateBatchCost();
        } catch (BatchCancelledException) {
            Log::info("GenerateProductSeoJob: batch cancelled mid-generation [product #{$this->productId}]");
            $this->updateBatch('skipped');
        } catch (BudgetLimitException $e) {
            Log::warning("GenerateProductSeoJob: budget limit hit [product #{$this->productId}] period={$e->period} — {$e->getMessage()}");

            if ($this->batchId) {
                // Any budget hit inside a batch: abort the whole batch immediately.
                // The error_message is shown in the admin batch list UI so the
                // admin knows exactly why the batch stopped — no silent 680×skipped.
                $batch = SeoGenerationBatch::find($this->batchId);
                $batch?->markAborted($e->getMessage());
                $this->delete();
                return;
            }

            // Standalone (no batch context) — keep existing scheduler behaviour
            if ($e->period === 'monthly' || $e->period === 'unconfigured') {
                $this->delete();
                return;
            }

            // 'daily' standalone auto: re-queue to tomorrow only if daily budget is configured
            if ($this->source === 'auto') {
                try {
                    $apDaily = (float) AutopilotSetting::where('id', 1)->value('daily_budget_usd');
                    $aiDaily = (float) SeoAiSetting::where('id', 1)->value('daily_limit_usd');
                } catch (\Throwable) {
                    $apDaily = $aiDaily = 0.0;
                }
                if ($apDaily <= 0 && $aiDaily <= 0) {
                    Log::info("GenerateProductSeoJob: no daily budget configured — dropping auto job [product #{$this->productId}]");
                    $this->delete();
                    return;
                }
            }

            // Re-queue for start of next day (auto with daily budget)
            $this->delete();
            static::dispatch($this->productId, $this->overwritePublished, $this->batchId, $this->source)
                ->delay(now()->addDay()->startOfDay()->addMinutes(rand(1, 60)));
        } catch (\Throwable $e) {
            Log::error("GenerateProductSeoJob failed [product #{$this->productId}]", ['error' => $e->getMessage()]);
            $this->updateBatch('error');
            $this->fail($e);
        }
    }

    public function uniqueId(): string
    {
        return 'seo-generate-product-' . $this->productId;
    }

    private function updateBatch(string $result): void
    {
        if (!$this->batchId) return;
        try {
            $batch = SeoGenerationBatch::find($this->batchId);
            if (!$batch) return;
            match ($result) {
                'success' => $batch->incrementSuccess(),
                'skipped' => $batch->incrementSkipped(),
                default   => $batch->incrementError(),
            };
        } catch (\Throwable) {}
    }

    private function updateBatchCost(): void
    {
        if (!$this->batchId) return;
        try {
            $cost = DB::table('ai_usage_logs')
                ->where('entity_type', 'product')
                ->where('entity_id', (string) $this->productId)
                ->where('status', 'success')
                ->where('created_at', '>=', now()->subMinutes(5))
                ->orderByDesc('created_at')
                ->value('cost_usd') ?? 0;
            if ($cost > 0) {
                SeoGenerationBatch::where('id', $this->batchId)
                    ->increment('actual_cost_usd', (float) $cost);
            }
        } catch (\Throwable) {}
    }
}
