<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Regression tests for AX-SEO-05 BUG-03.
 *
 * Root cause: SitemapRefreshCommand used App\Services\CacheService which
 * does not exist in this project (it was transferred from autohimiki.kz),
 * causing sitemap:refresh to fail with exit code 1.
 *
 * Fix: replaced CacheService references with direct cache key strings
 * matching those used by SitemapController.
 */
class SitemapRefreshCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_sitemap_refresh_all_clears_all_sitemap_keys(): void
    {
        $keys = ['sitemap.products', 'sitemap.categories', 'sitemap.brands', 'sitemap.index', 'sitemap.seo_pages'];
        foreach ($keys as $key) {
            Cache::put($key, 'cached-xml', 3600);
        }

        $this->artisan('sitemap:refresh')->assertExitCode(0);

        foreach ($keys as $key) {
            $this->assertNull(Cache::get($key), "Cache key '{$key}' should be cleared");
        }
    }

    public function test_sitemap_refresh_products_clears_products_and_index(): void
    {
        Cache::put('sitemap.products',   'cached', 3600);
        Cache::put('sitemap.categories', 'cached', 3600);
        Cache::put('sitemap.index',      'cached', 3600);

        $this->artisan('sitemap:refresh', ['--type' => 'products'])->assertExitCode(0);

        $this->assertNull(Cache::get('sitemap.products'), 'products key must be cleared');
        $this->assertNull(Cache::get('sitemap.index'),    'index key must be cleared');
        $this->assertSame('cached', Cache::get('sitemap.categories'), 'categories key must NOT be cleared');
    }

    public function test_sitemap_refresh_categories_clears_categories_and_index(): void
    {
        Cache::put('sitemap.products',   'cached', 3600);
        Cache::put('sitemap.categories', 'cached', 3600);
        Cache::put('sitemap.index',      'cached', 3600);

        $this->artisan('sitemap:refresh', ['--type' => 'categories'])->assertExitCode(0);

        $this->assertNull(Cache::get('sitemap.categories'), 'categories key must be cleared');
        $this->assertNull(Cache::get('sitemap.index'),      'index key must be cleared');
        $this->assertSame('cached', Cache::get('sitemap.products'), 'products key must NOT be cleared');
    }

    public function test_sitemap_refresh_brands_clears_brands_and_index(): void
    {
        Cache::put('sitemap.brands', 'cached', 3600);
        Cache::put('sitemap.index',  'cached', 3600);

        $this->artisan('sitemap:refresh', ['--type' => 'brands'])->assertExitCode(0);

        $this->assertNull(Cache::get('sitemap.brands'), 'brands key must be cleared');
        $this->assertNull(Cache::get('sitemap.index'),  'index key must be cleared');
    }

    public function test_sitemap_refresh_command_exists_and_is_registered(): void
    {
        $this->artisan('sitemap:refresh --help')->assertExitCode(0);
    }
}
