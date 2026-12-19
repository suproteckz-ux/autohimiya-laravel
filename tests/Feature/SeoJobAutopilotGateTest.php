<?php

namespace Tests\Feature;

use App\Jobs\GenerateProductSeoJob;
use App\Models\AutopilotSetting;
use App\Models\SeoAiSetting;
use App\Models\SeoGenerationBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Regression tests for AX-SEO-05 BUG-02.
 *
 * Root cause: GenerateProductSeoJob dropped ALL jobs with source='auto',
 * including admin batch jobs that defaulted to 'auto' due to old serialisation.
 * 681 batch #2 jobs were silently deleted; batch counters stayed at 0/681.
 *
 * Fix: autopilot gate now only fires when BOTH source='auto' AND batchId=null.
 * Jobs linked to an admin batch bypass the gate regardless of source field.
 */
class SeoJobAutopilotGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        SeoAiSetting::firstOrCreate(['id' => 1], [])->update([
            'provider'        => 'mock',
            // A small positive budget is required so 'auto'-source jobs pass the
            // "unconfigured" budget check inside checkCostLimits(). This test is
            // about the autopilot GATE, not about budgets.
            'daily_limit_usd' => 0.10,
        ]);
        // Disable autopilot — simulates production state during testing
        AutopilotSetting::firstOrCreate(['id' => 1], [])->update(['is_enabled' => false]);
    }

    // ─── Gate: scheduler jobs without batchId ────────────────────

    public function test_auto_job_without_batch_is_deleted_when_autopilot_disabled(): void
    {
        $productId = $this->makeProduct();

        $job = new GenerateProductSeoJob(
            productId:         $productId,
            overwritePublished: false,
            batchId:           null,   // no batch context
            source:            'auto',
        );

        app()->call([$job, 'handle']);

        // Job was deleted (no draft created, no error thrown)
        $this->assertNull(DB::table('seo_drafts')->where('entity_id', $productId)->first());
    }

    // ─── Gate: batch-linked jobs must NEVER be dropped ────────────

    public function test_manual_batch_job_is_not_dropped_when_autopilot_disabled(): void
    {
        $productId = $this->makeProduct();

        $batch = SeoGenerationBatch::create([
            'type'          => 'product',
            'status'        => 'running',
            'total_items'   => 1,
            'success_count' => 0,
            'error_count'   => 0,
            'skipped_count' => 0,
        ]);

        $job = new GenerateProductSeoJob(
            productId:         $productId,
            overwritePublished: false,
            batchId:           $batch->id,
            source:            'manual',
        );

        app()->call([$job, 'handle']);

        $batch->refresh();
        $this->assertSame(1, $batch->success_count, 'manual batch job must succeed despite autopilot=false');
        $this->assertNotNull(DB::table('seo_drafts')->where('entity_id', $productId)->first());
    }

    /**
     * Backward-compat: jobs dispatched before the `source` parameter existed
     * are deserialised with source='auto' (the default). They must still run
     * when they have a batchId (they are admin batch jobs, not scheduler jobs).
     */
    public function test_legacy_serialised_auto_source_with_batch_id_is_not_dropped(): void
    {
        $productId = $this->makeProduct();

        $batch = SeoGenerationBatch::create([
            'type'          => 'product',
            'status'        => 'running',
            'total_items'   => 1,
            'success_count' => 0,
            'error_count'   => 0,
            'skipped_count' => 0,
        ]);

        // source='auto' but batchId is set — simulates old serialised job
        $job = new GenerateProductSeoJob(
            productId:         $productId,
            overwritePublished: false,
            batchId:           $batch->id,
            source:            'auto',  // legacy default
        );

        app()->call([$job, 'handle']);

        $batch->refresh();
        $this->assertGreaterThanOrEqual(1, $batch->success_count + $batch->skipped_count,
            'legacy auto-source batch job must not be silently dropped');
    }

    // ─── Gate: batch counter advances even when product not found ─

    public function test_batch_error_count_increments_on_missing_product(): void
    {
        $batch = SeoGenerationBatch::create([
            'type'          => 'product',
            'status'        => 'running',
            'total_items'   => 1,
            'success_count' => 0,
            'error_count'   => 0,
            'skipped_count' => 0,
        ]);

        $job = new GenerateProductSeoJob(
            productId:         99999,
            overwritePublished: false,
            batchId:           $batch->id,
            source:            'manual',
        );

        try {
            app()->call([$job, 'handle']);
        } catch (\Throwable) {}

        $batch->refresh();
        $this->assertSame(1, $batch->error_count, 'batch error_count must advance when product not found');
        $this->assertSame(0, $batch->success_count);
    }

    // ─── Helpers ──────────────────────────────────────────────────

    private function makeProduct(): int
    {
        return DB::table('products')->insertGetId([
            'name'           => 'Test Product ' . uniqid(),
            'slug'           => 'test-product-' . uniqid(),
            'product_status' => 'active_synced',
            'in_stock'       => true,
            'quantity'       => 5,
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);
    }
}
