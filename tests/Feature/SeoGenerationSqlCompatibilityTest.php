<?php

namespace Tests\Feature;

use App\Models\SeoAiSetting;
use App\Services\Seo\SeoAiProvider;
use App\Services\Seo\SeoGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Regression tests for AX-SEO-03.1 — MySQL ONLY_FULL_GROUP_BY compatibility.
 *
 * Root cause: doGenerateForProduct() used a correlated subquery
 *   SELECT JSON_ARRAYAGG(JSON_OBJECT(...)) FROM product_attributes pa
 *   WHERE pa.product_id = p.id ORDER BY pa.sort_order LIMIT 15
 * which triggers MySQL error 1140 (SQLSTATE 42000) under ONLY_FULL_GROUP_BY.
 *
 * Fix: replaced with a separate PHP-side query:
 *   DB::table('product_attributes')->where(...)->orderBy(...)->limit(15)->get()
 *
 * These tests verify correct attribute loading and ordering on any DB backend.
 * The fix is semantically identical on SQLite and MySQL, so the tests catch
 * regressions if the code reverts to a subquery pattern.
 */
class SeoGenerationSqlCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();

        SeoAiSetting::firstOrCreate(['id' => 1], [])->update(['provider' => 'mock']);

        // Product with known attributes
        $this->productId = DB::table('products')->insertGetId([
            'name'           => 'Liqui Moly Molygen 5W-40',
            'slug'           => 'liqui-moly-molygen-5w-40',
            'product_status' => 'active_synced',
            'in_stock'       => true,
            'quantity'       => 10,
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);
    }

    // ─── Attributes: isolation ────────────────────────────────────────

    public function test_attributes_fetched_as_name_value_pairs(): void
    {
        $this->seedAttributes([
            ['Вязкость', '5W-40', 1],
            ['Объём',    '4л',    2],
            ['Стандарт', 'API SN', 3],
        ]);

        $data = $this->captureProductData();

        $this->assertIsArray($data['attributes']);
        $this->assertCount(3, $data['attributes']);
        $this->assertSame('Вязкость', $data['attributes'][0]['name']);
        $this->assertSame('5W-40',    $data['attributes'][0]['value']);
    }

    public function test_attributes_sorted_by_sort_order(): void
    {
        // Insert deliberately out of order
        $this->seedAttributes([
            ['C', 'third', 30],
            ['A', 'first',  10],
            ['B', 'second', 20],
        ]);

        $data = $this->captureProductData();

        $this->assertSame(['A', 'B', 'C'], array_column($data['attributes'], 'name'));
    }

    public function test_attributes_capped_at_15(): void
    {
        $rows = [];
        for ($i = 1; $i <= 20; $i++) {
            $rows[] = ["Attr{$i}", "Val{$i}", $i];
        }
        $this->seedAttributes($rows);

        $data = $this->captureProductData();

        $this->assertCount(15, $data['attributes']);
        // Must be the first 15 by sort_order, not random 15
        $this->assertSame('Attr1',  $data['attributes'][0]['name']);
        $this->assertSame('Attr15', $data['attributes'][14]['name']);
    }

    public function test_generation_succeeds_with_no_attributes(): void
    {
        // No product_attributes rows — must not throw
        $data = $this->captureProductData();

        $this->assertSame([], $data['attributes']);
    }

    // ─── Full generation flow ─────────────────────────────────────────

    public function test_product_seo_draft_is_created_for_product_with_attributes(): void
    {
        $this->seedAttributes([
            ['Вязкость', '5W-40', 1],
            ['Объём',    '4л',    2],
        ]);

        $service = app(SeoGenerationService::class);
        $draft   = $service->generateForProduct($this->productId);

        $this->assertNotNull($draft);
        $this->assertSame('draft', $draft->status);
        $this->assertNotEmpty($draft->meta_title);
    }

    public function test_product_seo_draft_is_created_for_product_without_attributes(): void
    {
        $service = app(SeoGenerationService::class);
        $draft   = $service->generateForProduct($this->productId);

        $this->assertNotNull($draft);
        $this->assertSame('draft', $draft->status);
    }

    // ─── Helpers ──────────────────────────────────────────────────────

    private function seedAttributes(array $rows): void
    {
        foreach ($rows as [$name, $value, $sort]) {
            DB::table('product_attributes')->insert([
                'product_id' => $this->productId,
                'name'       => $name,
                'value'      => $value,
                'sort_order' => $sort,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * Binds a capturing mock, runs generateForProduct, returns the productData
     * array that was passed to the AI provider.
     */
    private function captureProductData(): array
    {
        $captured = [];

        $mock = new class ($captured) implements SeoAiProvider {
            public function __construct(private array &$captured) {}

            public function generateProductSeo(array $productData, ?\Closure $cancelCheck = null, ?string $rejectionReason = null): array
            {
                $this->captured = $productData;
                return [
                    'seo_title'             => 'Test Title',
                    'meta_description'      => 'Test meta',
                    'h1'                    => 'Test H1',
                    'editorial_description' => 'Test body',
                    'primary_keyword'       => 'test',
                    'secondary_keywords'    => [],
                    'search_intent'         => 'commercial',
                    'warnings'              => [],
                    'missing_information'   => [],
                ];
            }

            public function generateCategorySeo(array $categoryData, ?\Closure $cancelCheck = null, ?string $rejectionReason = null): array
            {
                return [];
            }
        };

        $this->app->instance(SeoAiProvider::class, $mock);

        app(SeoGenerationService::class)->generateForProduct($this->productId);

        return $captured;
    }
}
