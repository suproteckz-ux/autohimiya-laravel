<?php

namespace Tests\Feature;

use App\Jobs\GenerateCategorySeoJob;
use App\Jobs\GenerateProductSeoJob;
use App\Models\SeoAiSetting;
use App\Models\SeoGenerationBatch;
use App\Services\Seo\MockSeoAiProvider;
use App\Services\Seo\OpenAiSeoProvider;
use App\Services\Seo\SeoAiProvider;
use App\Services\Seo\SeoGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Regression tests for AX-SEO-03.
 *
 * BUG-01: SeoAiProvider was not bound in AppServiceProvider.
 *   GenerateProductSeoJob::handle(SeoGenerationService) failed with
 *   "Target [SeoAiProvider] is not instantiable" before entering its try-catch,
 *   so updateBatch() was never called and progress stayed at 0/N.
 *
 * BUG-02: Same DI failure caused Filament category SEO generate action to throw
 *   before handleGenerate(), producing "Ошибка при загрузке страницы".
 */
class SeoAiProviderBindingTest extends TestCase
{
    use RefreshDatabase;

    // ─── DI binding ───────────────────────────────────────────────────

    public function test_seo_ai_provider_is_resolvable_from_container(): void
    {
        $provider = app(SeoAiProvider::class);
        $this->assertInstanceOf(SeoAiProvider::class, $provider);
    }

    public function test_mock_provider_is_resolved_when_setting_is_mock(): void
    {
        SeoAiSetting::firstOrCreate(['id' => 1], [])->update(['provider' => 'mock']);

        $provider = app(SeoAiProvider::class);
        $this->assertInstanceOf(MockSeoAiProvider::class, $provider);
    }

    public function test_openai_provider_is_resolved_when_setting_is_openai(): void
    {
        SeoAiSetting::firstOrCreate(['id' => 1], [])->update(['provider' => 'openai']);

        $provider = app(SeoAiProvider::class);
        $this->assertInstanceOf(OpenAiSeoProvider::class, $provider);
    }

    public function test_seo_generation_service_is_resolvable(): void
    {
        $service = app(SeoGenerationService::class);
        $this->assertInstanceOf(SeoGenerationService::class, $service);
    }

    // ─── GenerateProductSeoJob — batch counter correctness ────────────

    public function test_product_job_increments_error_count_on_generation_failure(): void
    {
        SeoAiSetting::firstOrCreate(['id' => 1], [])->update([
            'provider'   => 'mock',
            'model'      => 'mock',
            'max_tokens' => 500,
        ]);

        $batch = SeoGenerationBatch::create([
            'type'          => 'product',
            'status'        => 'running',
            'total_items'   => 1,
            'success_count' => 0,
            'error_count'   => 0,
            'skipped_count' => 0,
        ]);

        // Product #9999 doesn't exist → generateForProduct throws → error_count++
        $job = new GenerateProductSeoJob(
            productId:         9999,
            overwritePublished: false,
            batchId:           $batch->id,
            source:            'manual',
        );

        // Suppress the rethrown exception — we only care about the batch counter
        try {
            app()->call([$job, 'handle']);
        } catch (\Throwable) {}

        $batch->refresh();
        $this->assertSame(1, $batch->error_count, 'error_count must be 1 after a failed job');
        $this->assertSame(0, $batch->success_count);
    }

    public function test_product_job_increments_skipped_on_already_published_seo(): void
    {
        SeoAiSetting::firstOrCreate(['id' => 1], [])->update(['provider' => 'mock']);

        $productId = \Illuminate\Support\Facades\DB::table('products')->insertGetId([
            'name'           => 'Test Product',
            'slug'           => 'test-product-seo-skip',
            'price'          => 1000,
            'product_status' => 'active_synced',
            'meta_title'     => 'Existing Title',
            'meta_description' => 'Existing Desc',
            'h1'             => 'Existing H1',
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        // Create a published complete draft
        \App\Models\SeoDraft::create([
            'entity_type'  => 'product',
            'entity_id'    => (string) $productId,
            'meta_title'   => 'Published Title',
            'meta_description' => 'Published Desc',
            'h1'           => 'Published H1',
            'status'       => 'published',
            'ai_generated' => true,
            'generated_at' => now(),
        ]);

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
        $this->assertSame(1, $batch->skipped_count, 'skipped_count must be 1 for published complete SEO');
        $this->assertSame(0, $batch->error_count);
    }

    // ─── GenerateCategorySeoJob — budget limit aborts batch ──────────

    public function test_category_job_aborts_batch_on_budget_limit(): void
    {
        SeoAiSetting::firstOrCreate(['id' => 1], [])->update([
            'provider'          => 'openai',
            'model'             => 'gpt-4o-mini',
            'daily_limit_usd'   => 0.0001, // tiny — will be exceeded immediately
            'monthly_limit_usd' => 0,
        ]);

        // Seed ai_usage_logs to exceed the daily limit
        \Illuminate\Support\Facades\DB::table('ai_usage_logs')->insert([
            'entity_type'    => 'product',
            'entity_id'      => '0',
            'provider'       => 'openai',
            'model'          => 'gpt-4o-mini',
            'input_tokens'   => 100,
            'output_tokens'  => 100,
            'cost_usd'       => 1.0, // way over limit
            'status'         => 'success',
            'prompt_version' => '4.0',
            'created_at'     => now(),
        ]);

        $categoryId = \Illuminate\Support\Facades\DB::table('categories')->insertGetId([
            'name'       => 'Test Cat',
            'slug'       => 'test-cat-budget',
            'status'     => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $batch = SeoGenerationBatch::create([
            'type'          => 'category',
            'status'        => 'running',
            'total_items'   => 1,
            'success_count' => 0,
            'error_count'   => 0,
            'skipped_count' => 0,
        ]);

        $job = new GenerateCategorySeoJob(
            categoryId:        $categoryId,
            overwritePublished: false,
            batchId:           $batch->id,
        );

        app()->call([$job, 'handle']);

        $batch->refresh();
        // AX-SEO-04.1 parity: budget hit in a category batch aborts the whole batch
        // (matches GenerateProductSeoJob behaviour — no silent per-item skips).
        $this->assertSame('failed', $batch->status, 'batch must be aborted when budget is exhausted');
        $this->assertNotEmpty($batch->error_message, 'batch must carry a reason for the abort');
        $this->assertSame(0, $batch->skipped_count, 'skipped_count must NOT increment on budget abort');
        $this->assertSame(0, $batch->error_count);
    }
}
