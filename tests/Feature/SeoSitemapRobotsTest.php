<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Support\ProductStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SeoSitemapRobotsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * /sitemap.xml must return a sitemapindex (not a flat urlset).
     * The sitemapindex lists the six sub-sitemaps under the canonical domain.
     */
    public function test_sitemap_index_returns_sitemapindex_xml(): void
    {
        config(['app.url' => 'https://www.xn--80aesatk1az7g.kz']);

        $response = $this->get('/sitemap.xml');

        $response->assertOk();
        $response->assertHeader('content-type', 'application/xml; charset=UTF-8');

        $xml = $response->getContent();
        $this->assertNotFalse(simplexml_load_string($xml), 'must be valid XML');
        $this->assertStringContainsString('<sitemapindex', $xml);
        $this->assertStringNotContainsString('<urlset', $xml,
            'main sitemap.xml must be a sitemapindex, not a flat urlset');

        // All six sub-sitemaps must appear in the index
        foreach ([
            'sitemap-products.xml',
            'sitemap-categories.xml',
            'sitemap-brands.xml',
            'sitemap-seo-pages.xml',
            'sitemap-seo-filters.xml',
            'sitemap-blog.xml',
        ] as $sub) {
            $this->assertStringContainsString($sub, $xml, "sitemapindex must reference {$sub}");
        }
    }

    /**
     * Sub-sitemap <loc> tags must use the canonical domain set in APP_URL.
     * When APP_URL=https://www.xn--80aesatk1az7g.kz the index entries must
     * be absolute www URLs — no non-www leakage.
     */
    public function test_sitemap_index_uses_canonical_www_domain(): void
    {
        config(['app.url' => 'https://www.xn--80aesatk1az7g.kz']);

        $xml = $this->get('/sitemap.xml')->getContent();

        $this->assertStringContainsString(
            'https://www.xn--80aesatk1az7g.kz/sitemap-products.xml',
            $xml,
            '<loc> in sitemapindex must use canonical www domain'
        );
        $this->assertStringNotContainsString(
            'https://xn--80aesatk1az7g.kz/',
            $xml,
            'non-www domain must not appear in sitemapindex when APP_URL is www'
        );
    }

    /**
     * robots.txt must reference sitemap.xml on the canonical domain.
     */
    public function test_robots_points_to_canonical_sitemap(): void
    {
        config(['app.url' => 'https://www.xn--80aesatk1az7g.kz']);

        $response = $this->get('/robots.txt');

        $response->assertOk();
        $response->assertHeader('content-type', 'text/plain; charset=UTF-8');
        $response->assertSeeText('User-agent: *');
        $response->assertSeeText('Allow: /');
        $response->assertSeeText('Disallow: /admin');
        $response->assertSeeText('Sitemap: https://www.xn--80aesatk1az7g.kz/sitemap.xml');
    }

    /**
     * Sub-sitemap /sitemap-products.xml must still return a valid urlset.
     */
    public function test_products_sub_sitemap_returns_urlset(): void
    {
        config(['app.url' => 'https://www.xn--80aesatk1az7g.kz']);

        $category = Category::query()->create([
            'name'   => 'Filters',
            'slug'   => 'filters',
            'status' => 'active',
        ]);

        Product::query()->create([
            'name'           => 'Glass Cleaner',
            'slug'           => 'glass-cleaner',
            'category_id'    => $category->id,
            'product_status' => ProductStatus::ACTIVE_MANUAL,
            'availability'   => true,
            'quantity'       => 10,
            'price'          => 1500,
        ]);

        $response = $this->get('/sitemap-products.xml');

        $response->assertOk();
        $xml = $response->getContent();
        $this->assertNotFalse(simplexml_load_string($xml));
        $this->assertStringContainsString('<urlset', $xml);
        $this->assertStringContainsString(
            '<loc>https://www.xn--80aesatk1az7g.kz/product/glass-cleaner</loc>',
            $xml
        );
    }

    /**
     * /sitemap-categories.xml must include category pages with www canonical URLs.
     */
    public function test_categories_sub_sitemap_uses_canonical_domain(): void
    {
        config(['app.url' => 'https://www.xn--80aesatk1az7g.kz']);

        Category::query()->create([
            'name'   => 'Масла',
            'slug'   => 'masla',
            'status' => 'active',
        ]);

        $xml = $this->get('/sitemap-categories.xml')->getContent();

        $this->assertStringContainsString(
            '<loc>https://www.xn--80aesatk1az7g.kz/category/masla</loc>',
            $xml
        );
    }
}
