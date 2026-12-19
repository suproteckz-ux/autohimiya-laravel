<?php

namespace Tests\Feature;

use App\Exceptions\BudgetLimitException;
use App\Jobs\GenerateProductSeoJob;
use App\Models\AiUsageLog;
use App\Models\AutopilotSetting;
use App\Models\SeoAiSetting;
use App\Models\SeoGenerationBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Regression tests for AX-SEO-04.1.
 *
 * Root cause: when SeoAiSetting::monthly_limit_usd > 0 and the monthly spend
 * is already at or above that limit, all batch jobs throw BudgetLimitException
 * and each one calls updateBatch('skipped'). With 680 items this produces
 * 680 silent skips, $0 cost, and status='failed' — with no explanation shown.
 *
 * Fix:
 *   - Any BudgetLimitException inside a batch job calls markAborted() on the
 *     batch (status='failed', error_message set) then deletes itself WITHOUT
 *     incrementing any counter.
 *   - Subsequent jobs check for 'failed' batch status and silently delete
 *     themselves, also without incrementing any counter.
 *   - error_message is displayed in the admin batch list UI.
 */
class SeoBatchBudgetAbortTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        AutopilotSetting::firstOrCreate(['id' => 1], [])->update(['is_enabled' => false]);
    }

    // ─── Monthly budget abort ─────────────────────────────────────

    public function test_monthly_budget_hit_aborts_batch_on_first_job(): void
    {
        $this->setMonthlyLimit(0.001);
        $this->recordSpend(0.010); // exceeds limit

        $productId = $this->makeProduct();
        $batch     = $this->makeBatch(total: 2);

        $job = new GenerateProductSeoJob(
            productId:          $productId,
            overwritePublished: false,
            batchId:            $batch->id,
            source:             'manual',
        );
        app()->call([$job, 'handle']);

        $batch->refresh();
        $this->assertSame('failed', $batch->status,
            'batch must be aborted immediately when budget is exhausted');
        $this->assertNotEmpty($batch->error_message,
            'batch must carry a human-readable reason for the abort');
        $this->assertSame(0, $batch->skipped_count,
            'skipped_count must NOT be incremented — batch was aborted, not item-by-item skipped');
        $this->assertSame(0, $batch->success_count);
        $this->assertSame(0, $batch->error_count);
    }

    public function test_subsequent_jobs_silently_delete_after_batch_abort(): void
    {
        $this->setMonthlyLimit(0.001);
        $this->recordSpend(0.010);

        $batch = $this->makeBatch(total: 3);

        // Job 1 aborts the batch
        $p1  = $this->makeProduct();
        $j1  = new GenerateProductSeoJob($p1, false, $batch->id, 'manual');
        app()->call([$j1, 'handle']);

        $batch->refresh();
        $this->assertSame('failed', $batch->status);

        // Jobs 2 and 3 must silently exit without touching any counter
        foreach ([$this->makeProduct(), $this->makeProduct()] as $pid) {
            $job = new GenerateProductSeoJob($pid, false, $batch->id, 'manual');
            app()->call([$job, 'handle']);
        }

        $batch->refresh();
        $this->assertSame(0, $batch->success_count,  'no counter must change after abort');
        $this->assertSame(0, $batch->error_count,    'no counter must change after abort');
        $this->assertSame(0, $batch->skipped_count,  'no counter must change after abort');
    }

    // ─── Daily budget abort ───────────────────────────────────────

    public function test_daily_budget_hit_also_aborts_batch(): void
    {
        $this->setDailyLimit(0.001);
        $this->recordSpend(0.010); // exceeds both daily and monthly

        $productId = $this->makeProduct();
        $batch     = $this->makeBatch(total: 1);

        $job = new GenerateProductSeoJob(
            productId:          $productId,
            overwritePublished: false,
            batchId:            $batch->id,
            source:             'manual',
        );
        app()->call([$job, 'handle']);

        $batch->refresh();
        $this->assertSame('failed', $batch->status,
            'daily budget exhausted must also abort the batch, not re-queue to tomorrow');
        $this->assertNotEmpty($batch->error_message);
        $this->assertSame(0, $batch->skipped_count);
    }

    // ─── Normal path unaffected ────────────────────────────────────

    public function test_zero_limits_allow_batch_to_proceed(): void
    {
        // Both limits = 0 means unlimited — budget checks must not fire
        SeoAiSetting::firstOrCreate(['id' => 1], [])->update([
            'provider'          => 'mock',
            'daily_limit_usd'   => 0,
            'monthly_limit_usd' => 0,
        ]);

        $productId = $this->makeProduct();
        $batch     = $this->makeBatch(total: 1);

        $job = new GenerateProductSeoJob(
            productId:          $productId,
            overwritePublished: false,
            batchId:            $batch->id,
            source:             'manual',
        );
        app()->call([$job, 'handle']);

        $batch->refresh();
        $this->assertNotSame('failed', $batch->status,
            'batch must NOT be aborted when limits are zero (unlimited)');
        $this->assertNull($batch->error_message);
        $this->assertSame(1, $batch->success_count + $batch->skipped_count + $batch->error_count,
            'exactly one item must be processed');
    }

    // ─── markAborted idempotency ────────────────────────────────────

    public function test_mark_aborted_does_not_overwrite_already_failed_batch(): void
    {
        $batch = $this->makeBatch(total: 1);
        $batch->markAborted('reason A');
        $batch->markAborted('reason B'); // must not overwrite

        $batch->refresh();
        $this->assertSame('failed', $batch->status);
        $this->assertSame('reason A', $batch->error_message,
            'markAborted must not overwrite an already-failed batch');
    }

    // ─── Helpers ─────────────────────────────────────────────────

    private function setMonthlyLimit(float $usd): void
    {
        SeoAiSetting::firstOrCreate(['id' => 1], [])->update([
            'provider'          => 'mock',
            'monthly_limit_usd' => $usd,
            'daily_limit_usd'   => 0,
        ]);
    }

    private function setDailyLimit(float $usd): void
    {
        SeoAiSetting::firstOrCreate(['id' => 1], [])->update([
            'provider'        => 'mock',
            'daily_limit_usd' => $usd,
            // Set monthly = 0 so only daily fires
            'monthly_limit_usd' => 0,
        ]);
    }

    private function recordSpend(float $costUsd): void
    {
        DB::table('ai_usage_logs')->insert([
            'entity_type' => 'product',
            'entity_id'   => '0',
            'provider'    => 'openai',
            'model'       => 'gpt-4o-mini',
            'cost_usd'    => $costUsd,
            'status'      => 'success',
            'created_at'  => now(),
        ]);
    }

    private function makeBatch(int $total): SeoGenerationBatch
    {
        return SeoGenerationBatch::create([
            'type'          => 'product',
            'status'        => 'running',
            'total_items'   => $total,
            'success_count' => 0,
            'error_count'   => 0,
            'skipped_count' => 0,
        ]);
    }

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
