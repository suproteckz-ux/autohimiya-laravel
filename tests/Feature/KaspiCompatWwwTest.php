<?php

namespace Tests\Feature;

use App\Services\Automation\AutomationHealthService;
use App\Services\Kaspi\KaspiInternalApiAuthenticator;
use App\Services\Kaspi\KaspiLocalPageCollector;
use App\Services\Kaspi\KaspiProductionBridgeService;
use App\Services\Kaspi\KaspiProductionCandidateClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * AX-COMPAT-01: regression tests for domain migration non-www → www.
 *
 * Covers:
 * - AutomationHealthService: punycode check accepts www canonical URL
 * - KaspiProductionBridgeService: 301 redirect on POST raises exception instead of silently losing body
 * - KaspiInternalApiAuthenticator: HTTPS detection via X-Forwarded-Proto in production mode
 */
class KaspiCompatWwwTest extends TestCase
{
    use RefreshDatabase;

    // ─── AutomationHealthService ──────────────────────────────────

    /**
     * After migrating APP_URL to https://www.xn--80aesatk1az7g.kz the health
     * dashboard row "APP_URL Punycode" must be green (ok=true).
     */
    public function test_health_punycode_check_passes_with_www_canonical_app_url(): void
    {
        config(['app.url' => 'https://www.xn--80aesatk1az7g.kz']);
        $origEnv = $this->app['env'];
        $this->app['env'] = 'production';

        try {
            $rows = collect(app(AutomationHealthService::class)->inspect()['rows'])->keyBy('label');
            $this->assertTrue(
                (bool) $rows['APP_URL Punycode']['ok'],
                'www canonical punycode URL must pass the APP_URL health check'
            );
            $this->assertSame('https://www.xn--80aesatk1az7g.kz', $rows['APP_URL Punycode']['value']);
        } finally {
            $this->app['env'] = $origEnv;
        }
    }

    /**
     * Non-www punycode (the former production value) must still be accepted —
     * the check tests for ASCII punycode, not for a specific www/non-www form.
     */
    public function test_health_punycode_check_passes_with_non_www_punycode_app_url(): void
    {
        config(['app.url' => 'https://xn--80aesatk1az7g.kz']);
        $origEnv = $this->app['env'];
        $this->app['env'] = 'production';

        try {
            $rows = collect(app(AutomationHealthService::class)->inspect()['rows'])->keyBy('label');
            $this->assertTrue(
                (bool) $rows['APP_URL Punycode']['ok'],
                'non-www punycode URL must still pass the punycode check'
            );
        } finally {
            $this->app['env'] = $origEnv;
        }
    }

    /**
     * A Cyrillic domain (never valid for production) must make the check fail.
     */
    public function test_health_punycode_check_fails_with_cyrillic_app_url(): void
    {
        config(['app.url' => 'https://автохимия.kz']);
        $origEnv = $this->app['env'];
        $this->app['env'] = 'production';

        try {
            $rows = collect(app(AutomationHealthService::class)->inspect()['rows'])->keyBy('label');
            $this->assertFalse(
                (bool) $rows['APP_URL Punycode']['ok'],
                'Cyrillic domain must make the APP_URL punycode check fail'
            );
        } finally {
            $this->app['env'] = $origEnv;
        }
    }

    // ─── KaspiProductionBridgeService ────────────────────────────

    /**
     * If the production import endpoint returns 301 (non-www URL misconfigured),
     * the bridge must surface a clear "unexpected_redirect" error rather than
     * silently forwarding an empty body after Guzzle's POST→GET conversion.
     */
    public function test_bridge_records_failed_system_on_301_redirect_not_silent_body_loss(): void
    {
        config([
            'services.kaspi.production_api_url'   => 'https://production.test/api/internal/kaspi-content/import',
            'services.kaspi.production_api_token'  => 'local-secret',
        ]);

        app()->instance(KaspiProductionCandidateClient::class, $this->fakeCandidates([[
            'sku'               => 'aut_608',
            'name'              => 'Test product',
            'kaspi_product_url' => 'https://kaspi.kz/shop/p/aut-608/',
            'has_images'        => false,
            'has_description'   => false,
        ]]));
        app()->instance(KaspiLocalPageCollector::class, $this->fakeCollector());

        Http::fake([
            'production.test/*' => Http::response('', 301, [
                'Location' => 'https://www.production.test/api/internal/kaspi-content/import',
            ]),
        ]);

        $result = app(KaspiProductionBridgeService::class)->push(['sku' => ['aut_608']]);

        $this->assertFalse($result['successful']);
        $this->assertSame(1, $result['metrics']['failed_system'], 'redirect must count as failed_system, not silently succeed');
        $this->assertStringContainsString(
            'unexpected_redirect',
            (string) ($result['rows'][0]['message'] ?? ''),
            'error message must contain "unexpected_redirect" so the developer knows to fix the URL'
        );
    }

    /**
     * When the import URL is correctly configured with www, a 200 response is
     * recorded as 'imported' — no regression from withoutRedirecting().
     */
    public function test_bridge_send_succeeds_on_200_response_with_www_url(): void
    {
        config([
            'services.kaspi.production_api_url'   => 'https://www.production.test/api/internal/kaspi-content/import',
            'services.kaspi.production_api_token'  => 'local-secret',
        ]);

        app()->instance(KaspiProductionCandidateClient::class, $this->fakeCandidates([[
            'sku'               => 'aut_608',
            'name'              => 'Test product',
            'kaspi_product_url' => 'https://kaspi.kz/shop/p/aut-608/',
            'has_images'        => false,
            'has_description'   => false,
        ]]));
        app()->instance(KaspiLocalPageCollector::class, $this->fakeCollector());

        Http::fake([
            'www.production.test/*' => Http::response(['ok' => true, 'status' => 'imported'], 200),
        ]);

        $result = app(KaspiProductionBridgeService::class)->push(['sku' => ['aut_608']]);

        $this->assertTrue($result['successful']);
        $this->assertSame(1, $result['metrics']['imported']);
    }

    // ─── KaspiInternalApiAuthenticator ───────────────────────────

    /**
     * On production, a request carrying X-Forwarded-Proto: https must be
     * accepted — this is how Plesk's Nginx reverse proxy signals HTTPS.
     */
    public function test_https_authenticator_allows_x_forwarded_proto_https_in_production(): void
    {
        $origEnv = $this->app['env'];
        $this->app['env'] = 'production';

        try {
            $request = Request::create(
                'http://xn--80aesatk1az7g.kz/api/internal/kaspi-content/import',
                'POST'
            );
            $request->headers->set('X-Forwarded-Proto', 'https');

            $this->assertTrue(
                app(KaspiInternalApiAuthenticator::class)->httpsAllowed($request),
                'X-Forwarded-Proto: https must be accepted as HTTPS — Plesk Nginx sets this header'
            );
        } finally {
            $this->app['env'] = $origEnv;
        }
    }

    /**
     * On production, a plain HTTP request without X-Forwarded-Proto must be
     * rejected with the https_required guard.
     */
    public function test_https_authenticator_rejects_plain_http_without_forwarded_header_in_production(): void
    {
        $origEnv = $this->app['env'];
        $this->app['env'] = 'production';

        try {
            $request = Request::create(
                'http://xn--80aesatk1az7g.kz/api/internal/kaspi-content/import',
                'POST'
            );

            $this->assertFalse(
                app(KaspiInternalApiAuthenticator::class)->httpsAllowed($request),
                'Plain HTTP without X-Forwarded-Proto must be rejected in production'
            );
        } finally {
            $this->app['env'] = $origEnv;
        }
    }

    // ─── Helpers ─────────────────────────────────────────────────

    private function fakeCandidates(array $candidates): KaspiProductionCandidateClient
    {
        return new class($candidates) extends KaspiProductionCandidateClient {
            public function __construct(private readonly array $candidates) {}

            public function fetch(array $options = []): array
            {
                return $this->candidates;
            }
        };
    }

    private function fakeCollector(): KaspiLocalPageCollector
    {
        return new class extends KaspiLocalPageCollector {
            public function __construct() {}

            public function collectUrl(string $url, string $sku, bool $debug = false): array
            {
                return [
                    'url'          => $url,
                    'http_status'  => 200,
                    'captcha'      => false,
                    'parser_payload' => [
                        'name'        => 'Parsed name',
                        'description' => '<p>Parsed description</p>',
                        'cleaned'     => [
                            'images'     => ['https://resources.cdn-kaspi.kz/img/m/p/test/product/image.png'],
                            'attributes' => [['name' => 'Volume', 'value' => '1 l']],
                        ],
                    ],
                    'artifact_dir' => null,
                ];
            }
        };
    }
}
