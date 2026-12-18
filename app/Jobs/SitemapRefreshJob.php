<?php

namespace App\Jobs;

use App\Services\CacheService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Debounced sitemap cache invalidation.
 * ShouldBeUnique with 5-min lock prevents cache churn during mass SEO publish.
 */
class SitemapRefreshJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $uniqueFor = 300;

    public function __construct(public readonly string $entityType = 'all') {}

    public function uniqueId(): string
    {
        return 'sitemap_refresh_' . $this->entityType;
    }

    public function handle(): void
    {
        match ($this->entityType) {
            'product'  => $this->forgetProducts(),
            'category' => $this->forgetCategories(),
            'brand'    => $this->forgetBrands(),
            default    => CacheService::forgetSitemap(),
        };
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
