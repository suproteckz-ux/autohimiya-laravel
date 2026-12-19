<?php

namespace Tests\Feature;

use App\Services\Gsc\GscUrlResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GscUrlResolverTest extends TestCase
{
    use RefreshDatabase;

    private GscUrlResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resolver = new GscUrlResolver();
    }

    public function test_home_url_resolves_to_page_home(): void
    {
        $this->assertSame(['entity_type' => 'page', 'entity_id' => 'home'], $this->resolver->resolve('/'));
        $this->assertSame(['entity_type' => 'page', 'entity_id' => 'home'], $this->resolver->resolve(''));
    }

    public function test_cyrillic_domain_url_resolves_home(): void
    {
        $result = $this->resolver->resolve('https://www.автохимия.kz/');
        $this->assertSame(['entity_type' => 'page', 'entity_id' => 'home'], $result);
    }

    public function test_punycode_domain_url_resolves_home(): void
    {
        $result = $this->resolver->resolve('https://xn--80af6bnbc.kz/');
        $this->assertSame(['entity_type' => 'page', 'entity_id' => 'home'], $result);
    }

    public function test_www_domain_url_resolves_home(): void
    {
        $result = $this->resolver->resolve('https://www.автохимия.kz/');
        $this->assertSame(['entity_type' => 'page', 'entity_id' => 'home'], $result);
    }

    public function test_product_url_resolves_to_product_entity(): void
    {
        $id = DB::table('products')->insertGetId([
            'slug'           => 'castrol-edge-5w40',
            'name'           => 'Castrol Edge 5W-40',
            'price'          => 5000,
            'product_status' => 'active_synced',
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        $result = $this->resolver->resolve('https://www.автохимия.kz/product/castrol-edge-5w40');
        $this->assertSame(['entity_type' => 'product', 'entity_id' => (string) $id], $result);
    }

    public function test_product_url_punycode_domain_resolves(): void
    {
        $id = DB::table('products')->insertGetId([
            'slug'           => 'liqui-moly-7w30',
            'name'           => 'Liqui Moly 7W-30',
            'price'          => 4000,
            'product_status' => 'active_synced',
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        $result = $this->resolver->resolve('https://xn--80af6bnbc.kz/product/liqui-moly-7w30');
        $this->assertSame(['entity_type' => 'product', 'entity_id' => (string) $id], $result);
    }

    public function test_category_url_resolves_to_category_entity(): void
    {
        $id = DB::table('categories')->insertGetId([
            'slug'       => 'masla',
            'name'       => 'Масла',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $result = $this->resolver->resolve('https://www.автохимия.kz/category/masla');
        $this->assertSame(['entity_type' => 'category', 'entity_id' => (string) $id], $result);
    }

    public function test_unknown_url_returns_null_entity(): void
    {
        $result = $this->resolver->resolve('https://www.автохимия.kz/some/unknown/path');
        $this->assertSame(['entity_type' => null, 'entity_id' => null], $result);
    }

    public function test_path_only_product_url_resolves(): void
    {
        $id = DB::table('products')->insertGetId([
            'slug'           => 'wd40-spray',
            'name'           => 'WD-40 Spray',
            'price'          => 1200,
            'product_status' => 'active_synced',
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        $result = $this->resolver->resolve('/product/wd40-spray');
        $this->assertSame(['entity_type' => 'product', 'entity_id' => (string) $id], $result);
    }

    public function test_legacy_index_php_product_url_resolves(): void
    {
        $id = DB::table('products')->insertGetId([
            'slug'           => 'mannol-5w30',
            'name'           => 'Mannol 5W-30',
            'price'          => 3500,
            'product_status' => 'active_synced',
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        $result = $this->resolver->resolve('https://www.автохимия.kz/index.php/product/mannol-5w30');
        $this->assertSame(['entity_type' => 'product', 'entity_id' => (string) $id], $result);
    }

    public function test_legacy_index_php_category_url_resolves(): void
    {
        $id = DB::table('categories')->insertGetId([
            'slug'       => 'antifriz',
            'name'       => 'Антифриз',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $result = $this->resolver->resolve('/index.php/category/antifriz');
        $this->assertSame(['entity_type' => 'category', 'entity_id' => (string) $id], $result);
    }

    public function test_legacy_index_php_home_url_resolves(): void
    {
        $result = $this->resolver->resolve('https://www.автохимия.kz/index.php/');
        $this->assertSame(['entity_type' => 'page', 'entity_id' => 'home'], $result);
    }
}
