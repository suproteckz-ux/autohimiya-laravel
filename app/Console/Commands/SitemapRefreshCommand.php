<?php

namespace App\Console\Commands;

use App\Models\SeoTechLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class SitemapRefreshCommand extends Command
{
    protected $signature   = 'sitemap:refresh {--type= : products|categories|brands|all (default: all)}';
    protected $description = 'Clear sitemap cache to force regeneration on next request';

    private const KEYS = [
        'products'   => 'sitemap.products',
        'categories' => 'sitemap.categories',
        'brands'     => 'sitemap.brands',
        'index'      => 'sitemap.index',
        'seo_pages'  => 'sitemap.seo_pages',
    ];

    public function handle(): int
    {
        $type = $this->option('type') ?: 'all';

        match ($type) {
            'products'   => $this->forgetKeys(['products', 'index']),
            'categories' => $this->forgetKeys(['categories', 'index']),
            'brands'     => $this->forgetKeys(['brands', 'index']),
            default      => $this->forgetKeys(array_keys(self::KEYS)),
        };

        try {
            SeoTechLog::record('sitemap_refresh', 'cli', ['type' => $type]);
        } catch (\Throwable) {}

        $this->info("Sitemap cache cleared ({$type}).");
        return self::SUCCESS;
    }

    private function forgetKeys(array $keys): void
    {
        foreach ($keys as $key) {
            Cache::forget(self::KEYS[$key]);
        }
    }
}
