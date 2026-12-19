<?php

namespace Tests\Feature;

use App\Jobs\GscSubmitSitemapJob;
use App\Models\GscSetting;
use App\Services\Gsc\GscApiClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

/**
 * Regression tests for the GSC sitemap-submission URL derivation.
 *
 * Root cause of HTTP 400: APP_URL was https://xn--80aesatk1az7g.kz (non-www),
 * but the registered GSC property is https://www.xn--80aesatk1az7g.kz/ (www).
 * A URL-prefix property rejects sitemaps from outside its prefix.
 *
 * Fix: both GscSubmitSitemapCommand and TechnicalSeo now derive the sitemap URL
 * from GscSetting::site_url rather than from config('app.url').
 */
class GscSitemapSubmitTest extends TestCase
{
    use RefreshDatabase;

    private function makeGscSetting(string $siteUrl = 'https://www.xn--80aesatk1az7g.kz/'): GscSetting
    {
        return GscSetting::create([
            'site_url'  => $siteUrl,
            'is_active' => true,
        ]);
    }

    // ─── Command ──────────────────────────────────────────────────

    /**
     * With non-www APP_URL and www GSC property, the submitted URL must use
     * the www domain from GscSetting::site_url — not config('app.url').
     */
    public function test_command_uses_gsc_site_url_not_app_url(): void
    {
        config(['app.url' => 'https://xn--80aesatk1az7g.kz']); // non-www — old production value

        $this->makeGscSetting('https://www.xn--80aesatk1az7g.kz/');

        $capturedUrl = null;
        $mock = Mockery::mock(GscApiClient::class);
        $mock->shouldReceive('submitSitemap')
            ->once()
            ->withArgs(function ($setting, $url) use (&$capturedUrl) {
                $capturedUrl = $url;
                return true;
            });
        $this->app->instance(GscApiClient::class, $mock);

        $this->artisan('gsc:submit-sitemap')->assertExitCode(0);

        $this->assertSame(
            'https://www.xn--80aesatk1az7g.kz/sitemap.xml',
            $capturedUrl,
            'submitted URL must use GscSetting::site_url prefix to match the registered GSC property'
        );
    }

    /**
     * When a custom --url is passed, that URL is forwarded verbatim.
     */
    public function test_command_respects_explicit_url_option(): void
    {
        $this->makeGscSetting('https://www.xn--80aesatk1az7g.kz/');

        $capturedUrl = null;
        $mock = Mockery::mock(GscApiClient::class);
        $mock->shouldReceive('submitSitemap')
            ->once()
            ->withArgs(function ($setting, $url) use (&$capturedUrl) {
                $capturedUrl = $url;
                return true;
            });
        $this->app->instance(GscApiClient::class, $mock);

        $this->artisan('gsc:submit-sitemap --url=https://www.xn--80aesatk1az7g.kz/sitemap-products.xml')
            ->assertExitCode(0);

        $this->assertSame(
            'https://www.xn--80aesatk1az7g.kz/sitemap-products.xml',
            $capturedUrl,
            '--url option must be forwarded verbatim'
        );
    }

    /**
     * When APP_URL already matches the GSC property, the submitted URL is correct.
     */
    public function test_command_www_app_url_matches_gsc_property(): void
    {
        config(['app.url' => 'https://www.xn--80aesatk1az7g.kz']); // www — target production value

        $this->makeGscSetting('https://www.xn--80aesatk1az7g.kz/');

        $capturedUrl = null;
        $mock = Mockery::mock(GscApiClient::class);
        $mock->shouldReceive('submitSitemap')
            ->once()
            ->withArgs(function ($setting, $url) use (&$capturedUrl) {
                $capturedUrl = $url;
                return true;
            });
        $this->app->instance(GscApiClient::class, $mock);

        $this->artisan('gsc:submit-sitemap')->assertExitCode(0);

        $this->assertStringStartsWith(
            'https://www.xn--80aesatk1az7g.kz/',
            $capturedUrl,
            'submitted URL must start with the www GSC property prefix'
        );
    }

    // ─── Job ──────────────────────────────────────────────────────

    /**
     * GscSubmitSitemapJob passes its sitemapUrl straight to GscApiClient.
     * The URL correctness depends on the caller (command / TechnicalSeo).
     */
    public function test_job_submits_the_given_sitemap_url(): void
    {
        $this->makeGscSetting('https://www.xn--80aesatk1az7g.kz/');

        $capturedUrl = null;
        $mock = Mockery::mock(GscApiClient::class);
        $mock->shouldReceive('submitSitemap')
            ->once()
            ->withArgs(function ($setting, $url) use (&$capturedUrl) {
                $capturedUrl = $url;
                return true;
            });
        $this->app->instance(GscApiClient::class, $mock);

        $job = new GscSubmitSitemapJob('https://www.xn--80aesatk1az7g.kz/sitemap.xml');
        app()->call([$job, 'handle']);

        $this->assertSame(
            'https://www.xn--80aesatk1az7g.kz/sitemap.xml',
            $capturedUrl
        );
    }

    /**
     * If GscSetting is missing, the job exits gracefully (no exception).
     */
    public function test_job_exits_gracefully_when_gsc_not_configured(): void
    {
        $mock = Mockery::mock(GscApiClient::class);
        $mock->shouldNotReceive('submitSitemap');
        $this->app->instance(GscApiClient::class, $mock);

        $job = new GscSubmitSitemapJob('https://www.xn--80aesatk1az7g.kz/sitemap.xml');

        // Should not throw
        app()->call([$job, 'handle']);
        $this->assertTrue(true);
    }
}
