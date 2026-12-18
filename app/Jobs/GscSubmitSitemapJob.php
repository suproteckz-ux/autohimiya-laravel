<?php

namespace App\Jobs;

use App\Models\GscSetting;
use App\Models\SeoTechLog;
use App\Services\Gsc\GscApiClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class GscSubmitSitemapJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 3;
    public int $backoff = 60;

    public function __construct(
        public readonly string $sitemapUrl,
        public readonly ?int   $gscSettingId = null,
    ) {}

    public function handle(GscApiClient $client): void
    {
        $setting = $this->gscSettingId
            ? GscSetting::find($this->gscSettingId)
            : GscSetting::first();

        if (! $setting) {
            Log::warning('GscSubmitSitemapJob: no GscSetting found, skipping');
            return;
        }

        try {
            $client->submitSitemap($setting, $this->sitemapUrl);
            SeoTechLog::record('gsc_sitemap_submit', 'queue', [
                'sitemap_url' => $this->sitemapUrl,
                'status'      => 'submitted',
            ]);
            Log::info("GSC sitemap submitted: {$this->sitemapUrl}");
        } catch (\Throwable $e) {
            $httpCode = null;
            if (preg_match('/HTTP (\d{3})/', $e->getMessage(), $m)) {
                $httpCode = (int) $m[1];
            }
            SeoTechLog::record('gsc_sitemap_submit', 'queue', [
                'sitemap_url' => $this->sitemapUrl,
                'status'      => 'failed',
                'error'       => $e->getMessage(),
                'http_code'   => $httpCode,
            ]);
            throw $e;
        }
    }
}
