<?php

namespace App\Services\Gsc;

use App\Models\GscSetting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Thin wrapper around the Google Search Console Search Analytics API.
 * All requests use a service-account access token from GscAuthService.
 *
 * Retry policy (applies to all endpoints):
 *   - cURL error 28 (ConnectTimeout / ReadTimeout): up to 3 attempts, exponential backoff
 *   - HTTP 429 Too Many Requests: respects Retry-After header, up to 3 attempts
 *   - HTTP 5xx Server Error: up to 3 attempts, exponential backoff
 */
class GscApiClient
{
    private const BASE_URL     = 'https://www.googleapis.com/webmasters/v3';
    private const MAX_ATTEMPTS = 3;
    private const BASE_DELAY   = 2; // seconds for first retry

    public function __construct(private GscAuthService $auth) {}

    /**
     * Query the Search Analytics API.
     *
     * @param  array{startDate: string, endDate: string, dimensions: array, rowLimit?: int, startRow?: int} $payload
     * @return array{rows: array, responseAggregationType?: string}
     */
    public function querySearchAnalytics(GscSetting $setting, array $payload): array
    {
        $token   = $this->auth->getAccessToken($setting);
        $siteUrl = rawurlencode($setting->site_url);
        $url     = self::BASE_URL . "/sites/{$siteUrl}/searchAnalytics/query";

        $response = $this->requestWithRetry(
            fn () => Http::withToken($token)
                ->connectTimeout(10)
                ->timeout(60)
                ->post($url, $payload),
            'searchAnalytics/query'
        );

        return $response->json() ?? [];
    }

    /**
     * Retrieve the sitemap list for the site.
     */
    public function listSitemaps(GscSetting $setting): array
    {
        $token   = $this->auth->getAccessToken($setting);
        $siteUrl = rawurlencode($setting->site_url);

        $response = $this->requestWithRetry(
            fn () => Http::withToken($token)
                ->connectTimeout(10)
                ->timeout(15)
                ->get(self::BASE_URL . "/sites/{$siteUrl}/sitemaps"),
            'sitemaps/list'
        );

        return $response->json('sitemap') ?? [];
    }

    /**
     * Submit (or re-submit) a sitemap feed to Google Search Console.
     * Requires the webmasters (read-write) OAuth scope.
     *
     * Uses send('PUT') with no body — the GSC Sitemaps endpoint is a protobuf
     * API that returns "Root element must be a message" if any JSON body is sent.
     * Http::put($url, []) passes an empty {} which triggers that error.
     */
    public function submitSitemap(GscSetting $setting, string $sitemapUrl): void
    {
        $token   = $this->auth->getAccessToken($setting);
        $siteUrl = rawurlencode($setting->site_url);
        $feedUrl = rawurlencode($sitemapUrl);

        $this->requestWithRetry(
            fn () => Http::withToken($token)
                ->connectTimeout(10)
                ->timeout(20)
                ->send('PUT', self::BASE_URL . "/sites/{$siteUrl}/sitemaps/{$feedUrl}"),
            'sitemaps/submit'
        );
    }

    /**
     * Inspect a single URL via the URL Inspection API.
     */
    public function inspectUrl(GscSetting $setting, string $pageUrl): array
    {
        $token = $this->auth->getAccessToken($setting);

        $response = $this->requestWithRetry(
            fn () => Http::withToken($token)
                ->connectTimeout(10)
                ->timeout(20)
                ->post('https://searchconsole.googleapis.com/v1/urlInspection/index:inspect', [
                    'inspectionUrl' => $pageUrl,
                    'siteUrl'       => $setting->site_url,
                ]),
            'urlInspection/inspect'
        );

        return $response->json('inspectionResult') ?? [];
    }

    /**
     * Execute $fn() with retries on ConnectionException, HTTP 429, and HTTP 5xx.
     * Uses exponential backoff (2 s, 4 s, 8 s). Respects Retry-After on 429.
     * Throws on the last attempt.
     */
    private function requestWithRetry(callable $fn, string $endpoint): Response
    {
        $lastException = null;
        $delay         = self::BASE_DELAY;

        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            try {
                $response = $fn();

                // HTTP 429 — rate limit
                if ($response->status() === 429) {
                    if ($attempt >= self::MAX_ATTEMPTS) {
                        $this->assertSuccess($response, $endpoint);
                    }
                    $retryAfter = max(1, (int) ($response->header('Retry-After') ?: $delay));
                    Log::warning("GSC API 429 on {$endpoint}, retry in {$retryAfter}s (attempt {$attempt})");
                    sleep(min($retryAfter, 30));
                    $delay *= 2;
                    continue;
                }

                // HTTP 5xx — transient server error
                if ($response->serverError()) {
                    if ($attempt >= self::MAX_ATTEMPTS) {
                        $this->assertSuccess($response, $endpoint);
                    }
                    Log::warning("GSC API {$response->status()} on {$endpoint}, retry in {$delay}s (attempt {$attempt})");
                    sleep($delay);
                    $delay *= 2;
                    continue;
                }

                $this->assertSuccess($response, $endpoint);
                return $response;

            } catch (ConnectionException $e) {
                // cURL error 28 (timeout) or other connection failure
                $lastException = $e;
                if ($attempt >= self::MAX_ATTEMPTS) {
                    break;
                }
                Log::warning("GSC API connection error on {$endpoint}: {$e->getMessage()}, retry in {$delay}s (attempt {$attempt})");
                sleep($delay);
                $delay *= 2;
            }
        }

        throw $lastException ?? new \RuntimeException("GSC API {$endpoint} failed after " . self::MAX_ATTEMPTS . " attempts");
    }

    private function assertSuccess(Response $response, string $endpoint): void
    {
        if (!$response->successful()) {
            $status  = $response->status();
            $message = $response->json('error.message') ?? $response->body();
            throw new \RuntimeException("GSC API error ({$endpoint}) HTTP {$status}: {$message}");
        }
    }
}
