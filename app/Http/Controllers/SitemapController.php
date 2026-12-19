<?php

namespace App\Http\Controllers;

use App\Models\BlogPost;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\SeoFilter;
use App\Models\SeoPage;
use App\Services\CacheService;
use App\Support\StorefrontCanonicalUrl;
use Carbon\Carbon;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;

/**
 * Sub-sitemap controller for автохимия.kz.
 *
 * URL patterns differ from source (autohimiki.kz):
 *   Source: /catalog/{parent}/{slug}  (two-level categories)
 *   Target: /category/{slug}          (flat categories)
 *
 * Models in this project use SoftDeletes (no active() scope on Category/Brand).
 * Products use scopeVisibleOnStorefront().
 * BlogPosts: filter by published_at <= now() and not null.
 */
class SitemapController extends Controller
{
    private const TTL = 7200; // 2 hours

    // ── Sitemapindex ──────────────────────────────────────────────

    /**
     * Returns a sitemapindex that lists all sub-sitemaps.
     * The main /sitemap.xml route points here — Google discovers
     * sub-sitemaps from this index rather than a single flat urlset.
     */
    public function index(): Response
    {
        $xml = Cache::remember(CacheService::KEY_SITEMAP_INDEX, self::TTL, function () {
            $base = StorefrontCanonicalUrl::base();

            $subs = [
                '/sitemap-products.xml',
                '/sitemap-categories.xml',
                '/sitemap-brands.xml',
                '/sitemap-seo-pages.xml',
                '/sitemap-seo-filters.xml',
                '/sitemap-blog.xml',
            ];

            $items = '';
            foreach ($subs as $path) {
                $items .= sprintf(
                    '<sitemap><loc>%s</loc></sitemap>',
                    $this->escapeXml($base . $path)
                );
            }

            return '<?xml version="1.0" encoding="UTF-8"?>'
                . '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
                . $items
                . '</sitemapindex>';
        });

        return $this->xmlResponse($xml);
    }

    // ── Categories ────────────────────────────────────────────────

    public function categories(): Response
    {
        $xml = Cache::remember('sitemap.categories', self::TTL, function () {
            $items = '';

            Category::query()
                ->select(['id', 'slug', 'updated_at'])
                ->whereNotNull('slug')
                ->where('slug', '<>', '')
                ->orderBy('id')
                ->each(function (Category $cat) use (&$items) {
                    $items .= $this->urlEntry(
                        loc:        StorefrontCanonicalUrl::path("/category/{$cat->slug}"),
                        lastmod:    $cat->updated_at,
                        changefreq: 'weekly',
                        priority:   '0.8'
                    );
                });

            return $this->wrapUrlset($items);
        });

        return $this->xmlResponse($xml);
    }

    // ── Products ──────────────────────────────────────────────────

    public function products(): Response
    {
        return $this->xmlResponse(
            Cache::remember('sitemap.products', self::TTL, fn () => $this->productXml())
        );
    }

    public function productXml(): string
    {
        $items = '';

        Product::visibleOnStorefront()
            ->select(['id', 'slug', 'name', 'primary_image', 'updated_at'])
            ->orderBy('id')
            ->chunk(500, function ($products) use (&$items) {
                foreach ($products as $product) {
                    $imageTag = '';
                    if ($product->primary_image) {
                        $imageTag = sprintf(
                            '<image:image><image:loc>%s</image:loc><image:title>%s</image:title></image:image>',
                            $this->escapeXml(asset('storage/' . $product->primary_image)),
                            $this->escapeXml((string) $product->name)
                        );
                    }

                    $items .= $this->urlEntry(
                        loc:        StorefrontCanonicalUrl::path("/product/{$product->slug}"),
                        lastmod:    $product->updated_at,
                        changefreq: 'weekly',
                        priority:   '0.8',
                        extra:      $imageTag
                    );
                }
            });

        return $this->wrapUrlset($items, imageNs: true);
    }

    // ── Brands ────────────────────────────────────────────────────

    public function brands(): Response
    {
        $xml = Cache::remember('sitemap.brands', self::TTL, function () {
            $items = '';

            Brand::query()
                ->select(['id', 'slug', 'updated_at'])
                ->whereNotNull('slug')
                ->whereHas('products')
                ->each(function (Brand $brand) use (&$items) {
                    $items .= $this->urlEntry(
                        loc:        StorefrontCanonicalUrl::path("/brand/{$brand->slug}"),
                        lastmod:    $brand->updated_at,
                        changefreq: 'weekly',
                        priority:   '0.7'
                    );
                });

            return $this->wrapUrlset($items);
        });

        return $this->xmlResponse($xml);
    }

    // ── SEO pages ─────────────────────────────────────────────────

    public function seoPages(): Response
    {
        $xml = Cache::remember('sitemap.seo_pages', self::TTL, function () {
            $lastProduct = Product::visibleOnStorefront()
                ->latest('updated_at')
                ->value('updated_at');

            $items = $this->urlEntry(
                loc:        StorefrontCanonicalUrl::path('/'),
                lastmod:    $lastProduct,
                changefreq: 'daily',
                priority:   '1.0'
            );

            SeoPage::active()
                ->select(['id', 'slug', 'updated_at', 'filter_criteria'])
                ->each(function (SeoPage $page) use (&$items) {
                    if ($page->filter_criteria && ! app(\App\Services\SeoManager\FilterProducts::class)->query($page->filter_criteria)->exists()) {
                        return;
                    }

                    $items .= $this->urlEntry(
                        loc:        StorefrontCanonicalUrl::path("/{$page->slug}"),
                        lastmod:    $page->updated_at,
                        changefreq: 'monthly',
                        priority:   '0.8'
                    );
                });

            return $this->wrapUrlset($items);
        });

        return $this->xmlResponse($xml);
    }

    // ── SEO filters ───────────────────────────────────────────────

    public function seoFilters(): Response
    {
        $xml = Cache::remember('sitemap.seo_filters', self::TTL, function () {
            $items = '';

            SeoFilter::indexed()
                ->select(['id', 'slug', 'category_id', 'brand_id', 'updated_at'])
                ->with(['category:id,slug', 'brand:id,slug'])
                ->each(function (SeoFilter $filter) use (&$items) {
                    if (! $filter->category || ! $filter->brand) {
                        return;
                    }

                    $items .= $this->urlEntry(
                        loc:        StorefrontCanonicalUrl::path("/{$filter->category->slug}/{$filter->brand->slug}"),
                        lastmod:    $filter->updated_at,
                        changefreq: 'weekly',
                        priority:   '0.7'
                    );
                });

            return $this->wrapUrlset($items);
        });

        return $this->xmlResponse($xml);
    }

    // ── Blog ──────────────────────────────────────────────────────

    public function blog(): Response
    {
        $xml = Cache::remember('sitemap.blog', self::TTL, function () {
            $items = '';

            BlogPost::query()
                ->select(['id', 'slug', 'cover_image', 'published_at', 'updated_at'])
                ->whereNotNull('published_at')
                ->where('published_at', '<=', now())
                ->latest('published_at')
                ->each(function (BlogPost $post) use (&$items) {
                    $imageTag = '';
                    if (!empty($post->cover_image)) {
                        $imageTag = sprintf(
                            '<image:image><image:loc>%s</image:loc></image:image>',
                            $this->escapeXml(asset('storage/' . $post->cover_image))
                        );
                    }

                    $items .= $this->urlEntry(
                        loc:        StorefrontCanonicalUrl::path("/blog/{$post->slug}"),
                        lastmod:    $post->updated_at,
                        changefreq: 'monthly',
                        priority:   '0.6',
                        extra:      $imageTag
                    );
                });

            return $this->wrapUrlset($items, imageNs: !empty($items));
        });

        return $this->xmlResponse($xml);
    }

    // ══════════════════════════════════════════════════════════════
    // Private helpers
    // ══════════════════════════════════════════════════════════════

    private function escapeXml(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private function urlEntry(
        string $loc,
        mixed  $lastmod    = null,
        string $changefreq = 'weekly',
        string $priority   = '0.5',
        string $extra      = ''
    ): string {
        if (is_string($lastmod) && $lastmod) {
            $lastmod = Carbon::parse($lastmod);
        } elseif (!$lastmod instanceof Carbon) {
            $lastmod = now()->subDay();
        }

        return sprintf(
            '<url><loc>%s</loc><lastmod>%s</lastmod><changefreq>%s</changefreq><priority>%s</priority>%s</url>',
            $this->escapeXml($loc),
            $lastmod->toAtomString(),
            $changefreq,
            $priority,
            $extra
        );
    }

    private function wrapUrlset(string $items, bool $imageNs = false): string
    {
        $ns = 'xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"';
        if ($imageNs) {
            $ns .= ' xmlns:image="http://www.google.com/schemas/sitemap-image/1.1"';
        }

        return sprintf(
            '<?xml version="1.0" encoding="UTF-8"?><urlset %s>%s</urlset>',
            $ns,
            $items
        );
    }

    private function xmlResponse(string $xml): Response
    {
        return response($xml, 200, [
            'Content-Type'  => 'application/xml; charset=UTF-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }
}
