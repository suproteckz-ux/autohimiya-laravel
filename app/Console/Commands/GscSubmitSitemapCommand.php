<?php

namespace App\Console\Commands;

use App\Models\GscSetting;
use App\Models\SeoTechLog;
use App\Services\Gsc\GscApiClient;
use Illuminate\Console\Command;

class GscSubmitSitemapCommand extends Command
{
    protected $signature   = 'gsc:submit-sitemap {--url= : Sitemap URL (defaults to APP_URL/sitemap.xml)}';
    protected $description = 'Submit sitemap to Google Search Console';

    public function handle(GscApiClient $client): int
    {
        $setting = GscSetting::first();
        if (! $setting) {
            $this->error('No GSC setting found. Configure Google Search Console first.');
            return self::FAILURE;
        }

        $url = $this->option('url') ?: config('app.url') . '/sitemap.xml';

        try {
            $client->submitSitemap($setting, $url);
            SeoTechLog::record('gsc_sitemap_submit', 'cli', [
                'sitemap_url' => $url,
                'status'      => 'submitted',
            ]);
            $this->info("Sitemap submitted to GSC: {$url}");
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $httpCode = null;
            if (preg_match('/HTTP (\d{3})/', $e->getMessage(), $m)) {
                $httpCode = (int) $m[1];
            }
            SeoTechLog::record('gsc_sitemap_submit', 'cli', [
                'sitemap_url' => $url,
                'status'      => 'failed',
                'error'       => $e->getMessage(),
                'http_code'   => $httpCode,
            ]);
            $this->error('GSC submit failed: ' . $e->getMessage());
            return self::FAILURE;
        }
    }
}
