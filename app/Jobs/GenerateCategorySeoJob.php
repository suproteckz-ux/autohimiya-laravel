<?php

namespace App\Jobs;

use App\Exceptions\BatchCancelledException;
use App\Exceptions\BudgetLimitException;
use App\Models\SeoDraft;
use App\Models\SeoGenerationBatch;
use App\Services\Seo\SeoGenerationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class GenerateCategorySeoJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 2;
    public int $timeout = 300;

    public function __construct(
        public readonly int   $categoryId,
        public readonly bool  $overwritePublished = false,
        public readonly ?int  $batchId = null,
    ) {}

    public function handle(SeoGenerationService $seoGen): void
    {
        // Batch control
        if ($this->batchId) {
            $batchStatus = SeoGenerationBatch::where('id', $this->batchId)->value('status');
            if ($batchStatus === 'failed') {
                // Batch was aborted (e.g. budget exhausted). Discard silently.
                $this->delete();
                return;
            }
            if ($batchStatus === 'cancelled') {
                $this->updateBatch('skipped');
                return;
            }
            if ($batchStatus === 'paused') {
                $this->release(300);
                return;
            }
        }

        $existing = SeoDraft::forEntity('category', (string) $this->categoryId)
            ->orderByDesc('created_at')
            ->first();

        if (!$this->overwritePublished && $existing?->status === 'published' && $existing->isComplete()) {
            Log::info("GenerateCategorySeoJob: skipped complete published SEO [category #{$this->categoryId}]");
            $this->updateBatch('skipped');
            return;
        }

        $batchId     = $this->batchId;
        $cancelCheck = $batchId
            ? fn () => SeoGenerationBatch::where('id', $batchId)->value('status') === 'cancelled'
            : null;

        try {
            $seoGen->generateForCategory($this->categoryId, $this->overwritePublished, $cancelCheck);
            $this->updateBatch('success');
        } catch (BatchCancelledException) {
            Log::info("GenerateCategorySeoJob: batch cancelled mid-generation [category #{$this->categoryId}]");
            $this->updateBatch('skipped');
        } catch (BudgetLimitException $e) {
            Log::warning("GenerateCategorySeoJob: budget limit [category #{$this->categoryId}] period={$e->period} — {$e->getMessage()}");
            if ($this->batchId) {
                $batch = SeoGenerationBatch::find($this->batchId);
                $batch?->markAborted($e->getMessage());
                $this->delete();
                return;
            }
            $this->delete();
            return;
        } catch (\Throwable $e) {
            Log::error("GenerateCategorySeoJob failed [category #{$this->categoryId}]", ['error' => $e->getMessage()]);
            $this->updateBatch('error');
            $this->fail($e);
        }
    }

    public function uniqueId(): string
    {
        return 'seo-generate-category-' . $this->categoryId;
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
}
