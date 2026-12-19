<?php

namespace App\Services\Gsc;

use Illuminate\Support\Facades\DB;

/**
 * Maps a GSC page URL to a catalog entity (product, category, page).
 *
 * URL patterns handled (in priority order):
 *   /product/{slug}   → product (products.id by slug)
 *   /category/{slug}  → category (categories.id by slug)
 *   Static pages      → page (via seo_page_settings.page_key)
 *   / (home)          → page:home
 *   Other             → entity_type:null (not actionable by autopilot)
 *
 * NOTE: автохимия.kz uses /category/{slug} (flat), not /catalog/{...}.
 *
 * Per-lookup errors are non-fatal: a bad URL returns null entity rather than aborting sync.
 */
class GscUrlResolver
{
    public function resolve(string $url): array
    {
        $path = parse_url($url, PHP_URL_PATH) ?? $url;
        $path = rtrim($path, '/');

        // Strip legacy /index.php prefix (old OpenCart/Magento URL format preserved in GSC history)
        if (str_starts_with($path, '/index.php')) {
            $path = substr($path, strlen('/index.php'));
            $path = rtrim($path, '/');
        }

        if ($path === '' || $path === '/') {
            return ['entity_type' => 'page', 'entity_id' => 'home'];
        }

        // /product/{slug} → products.id
        if (preg_match('#^/product/(.+)$#', $path, $m)) {
            try {
                $id = DB::table('products')->where('slug', $m[1])->value('id');
                if ($id) return ['entity_type' => 'product', 'entity_id' => (string) $id];
            } catch (\Throwable) {}
        }

        // /category/{slug} → category (автохимия.kz uses flat /category/{slug})
        if (preg_match('#^/category/([^/]+)$#', $path, $m)) {
            try {
                $id = DB::table('categories')->where('slug', $m[1])->value('id');
                if ($id) return ['entity_type' => 'category', 'entity_id' => (string) $id];
            } catch (\Throwable) {}
        }

        // Static pages (catalog index, about, contacts, etc.)
        try {
            $stripped = ltrim($path, '/');
            $pageKey  = DB::table('seo_page_settings')->where('page_key', $stripped)->value('page_key');
            if ($pageKey) return ['entity_type' => 'page', 'entity_id' => $pageKey];
        } catch (\Throwable) {}

        return ['entity_type' => null, 'entity_id' => null];
    }
}
