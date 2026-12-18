<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

/**
 * Cache key registry for the SEO sitemap subsystem.
 * Centralises the keys used by SitemapController and TechnicalSeo
 * so both sides always stay in sync.
 */
class CacheService
{
    public const KEY_SITEMAP_INDEX       = 'sitemap.index';
    public const KEY_SITEMAP_PRODUCTS    = 'sitemap.products';
    public const KEY_SITEMAP_CATEGORIES  = 'sitemap.categories';
    public const KEY_SITEMAP_BRANDS      = 'sitemap.brands';
    public const KEY_SITEMAP_BLOG        = 'sitemap.blog';
    public const KEY_SITEMAP_SEO_PAGES   = 'sitemap.seo_pages';
    public const KEY_SITEMAP_SEO_FILTERS = 'sitemap.seo_filters';

    private const ALL_SITEMAP_KEYS = [
        self::KEY_SITEMAP_INDEX,
        self::KEY_SITEMAP_PRODUCTS,
        self::KEY_SITEMAP_CATEGORIES,
        self::KEY_SITEMAP_BRANDS,
        self::KEY_SITEMAP_BLOG,
        self::KEY_SITEMAP_SEO_PAGES,
        self::KEY_SITEMAP_SEO_FILTERS,
    ];

    public static function forgetSitemap(): void
    {
        foreach (self::ALL_SITEMAP_KEYS as $key) {
            Cache::forget($key);
        }
    }
}
