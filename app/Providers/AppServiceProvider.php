<?php

namespace App\Providers;

use App\Models\SeoAiSetting;
use App\Services\CategoryTreeService;
use App\Services\Seo\MockSeoAiProvider;
use App\Services\Seo\OpenAiSeoProvider;
use App\Services\Seo\SeoAiProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(CategoryTreeService::class);

        // Bind the AI provider interface to the correct concrete class based on
        // the seo_ai_settings.provider column ('openai' | 'mock').
        // Falls back to OpenAiSeoProvider when the settings table is unavailable.
        $this->app->bind(SeoAiProvider::class, function () {
            try {
                $provider = SeoAiSetting::current()->provider;
            } catch (\Throwable) {
                $provider = 'openai';
            }
            return $provider === 'mock'
                ? new MockSeoAiProvider()
                : new OpenAiSeoProvider();
        });
    }

    public function boot(): void
    {
        RateLimiter::for('kaspi-import', function (Request $request) {
            return Limit::perMinute((int) config('services.kaspi.production_import_rate_limit', 30))
                ->by($request->ip() ?: 'kaspi-import');
        });
    }
}
