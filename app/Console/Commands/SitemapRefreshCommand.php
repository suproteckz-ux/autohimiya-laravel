<?php

namespace App\Console\Commands;

use App\Models\SeoTechLog;
use App\Services\CacheService;
use Illuminate\Console\Command;

class SitemapRefreshCommand extends Command
{
    protected $signature   = 'sitemap:refresh {--type= : products|categories|brands|all (default: all)}';
    protected $description = 'Clear sitemap cache to force regeneration on next request';

    public function handle(): int
    {
        $type = $this->option('type') ?: 'all';

        match ($type) {
            'products'   => $this->forgetProducts(),
            'categories' => $this->forgetCategories(),
            'brands'     => $this->forgetBrands(),
            default      => CacheService::forgetSitemap(),
        };

        SeoTechLog::record('sitemap_refresh', 'cli', ['type' => $type]);
        $this->info("Sitemap cache cleared ({$type}).");
        return self::SUCCESS;
    }

    private function forgetProducts(): void
    {
        \Illuminate\Support\Facades\Cache::forget(CacheService::KEY_SITEMAP_PRODUCTS);
        \Illuminate\Support\Facades\Cache::forget(CacheService::KEY_SITEMAP_INDEX);
    }

    private function forgetCategories(): void
    {
        \Illuminate\Support\Facades\Cache::forget(CacheService::KEY_SITEMAP_CATEGORIES);
        \Illuminate\Support\Facades\Cache::forget(CacheService::KEY_SITEMAP_INDEX);
    }

    private function forgetBrands(): void
    {
        \Illuminate\Support\Facades\Cache::forget(CacheService::KEY_SITEMAP_BRANDS);
        \Illuminate\Support\Facades\Cache::forget(CacheService::KEY_SITEMAP_INDEX);
    }
}
