<?php

namespace App\Services\Kaspi;

use App\Models\KaspiProductionPush;
use App\Support\Utf8Sanitizer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

class KaspiProductionBridgeService
{
    public function __construct(
        private readonly KaspiProductionCandidateClient $candidateClient,
        private readonly KaspiLocalPageCollector $collector,
        private readonly KaspiLocalUrlResolver $urlResolver,
        private readonly KaspiProductionPayloadValidator $validator,
    ) {
    }

    public function push(array $options = []): array
    {
        $dryRun = (bool) ($options['dry_run'] ?? false);
        $force = (bool) ($options['force'] ?? false);
        $debug = (bool) ($options['debug'] ?? false);
        $onRow = $options['progress_callback'] ?? null;
        if (array_values(array_filter((array) ($options['sku'] ?? []), 'filled')) === [] && blank($options['limit'] ?? null)) {
            throw new \InvalidArgumentException('Provide --sku or --limit.');
        }

        $candidates = $this->candidateClient->fetch($options);
        $rows = [];
        $metrics = [
            'resolved_from_existing' => 0,
            'resolved_from_widget' => 0,
            'kaspi_product_missing' => 0,
            'imported' => 0,
            'unchanged' => 0,
            'failed_system' => 0,
        ];

        foreach ($candidates as $candidate) {
            $sku = (string) ($candidate['sku'] ?? '');
            try {
                $push = $this->existingReusablePush($sku, $force);
                if ($push && ! $force) {
                    if ($push->status === 'sent') {
                        $metrics['unchanged']++;
                        $this->incrementResolutionMetric($metrics, $push, $candidate);
                        $row = $this->row($candidate, 'skipped', 'already_sent', $push);
                        $rows[] = $row;
                        if ($onRow) { ($onRow)($row); }
                        continue;
                    }
                } else {
                    $push = $this->collect($candidate, $debug);
                }

                $this->incrementResolutionMetric($metrics, $push, $candidate);

                if ($dryRun) {
                    $row = $this->row($candidate, 'dry_run', 'production_send_skipped_dry_run', $push);
                    $rows[] = $row;
                    if ($onRow) { ($onRow)($row); }
                    continue;
                }

                $response = $this->send($push);
                $status = (string) ($response['body']['status'] ?? $response['body']['error'] ?? 'failed');
                $this->recordResponse($push, $response['http_status'], $status, $response['body']);

                match ($status) {
                    'imported' => $metrics['imported']++,
                    'unchanged' => $metrics['unchanged']++,
                    default => $response['http_status'] >= 400 ? $metrics['failed_system']++ : $metrics['imported']++,
                };

                $row = $this->row($candidate, $status, 'http_'.$response['http_status'], $push);
                $rows[] = $row;
                if ($onRow) { ($onRow)($row); }
            } catch (Throwable $exception) {
                if ($this->isKaspiProductMissing($exception)) {
                    $metrics['kaspi_product_missing']++;
                    $row = [
                        'sku' => $sku,
                        'candidate_status' => $this->candidateStatus($candidate),
                        'kaspi_url' => $candidate['kaspi_product_url'] ?? null,
                        'resolution_method' => 'widget',
                        'image_count' => 0,
                        'description_present' => false,
                        'attribute_count' => 0,
                        'payload_valid' => false,
                        'status' => 'kaspi_product_missing',
                        'message' => 'widget_not_found',
                        'debug_message' => $debug ? $exception->getMessage() : null,
                        'request_id' => null,
                        'content_hash' => null,
                    ];
                    $rows[] = $row;
                    if ($onRow) { ($onRow)($row); }
                    continue;
                }

                $metrics['failed_system']++;
                $row = [
                    'sku' => $sku,
                    'candidate_status' => $this->candidateStatus($candidate),
                    'kaspi_url' => $candidate['kaspi_product_url'] ?? null,
                    'image_count' => 0,
                    'description_present' => false,
                    'attribute_count' => 0,
                    'payload_valid' => false,
                    'status' => 'failed_system',
                    'message' => Utf8Sanitizer::errorForDb($exception, 300),
                    'debug_message' => $debug ? $exception->getMessage() : null,
                    'request_id' => null,
                    'content_hash' => null,
                ];
                $rows[] = $row;
                if ($onRow) { ($onRow)($row); }
            }
        }

        return [
            'successful' => $metrics['failed_system'] === 0,
            'message' => 'Kaspi production push complete. Products checked: '.count($candidates),
            'metrics' => $metrics,
            'rows' => $rows,
            'candidate_diagnostics' => $debug ? $this->candidateClient->diagnostics() : [],
        ];
    }

    private function incrementResolutionMetric(array &$metrics, KaspiProductionPush $push, array $candidate): void
    {
        $method = (string) data_get($push->collected_payload ?: [], 'source.url_resolution_method', filled($candidate['kaspi_product_url'] ?? null) ? 'existing' : '');

        if ($method === 'existing') {
            $metrics['resolved_from_existing']++;
            return;
        }

        if ($method === 'widget') {
            $metrics['resolved_from_widget']++;
        }
    }

    private function isKaspiProductMissing(Throwable $exception): bool
    {
        return str_starts_with($exception->getMessage(), 'kaspi_product_missing');
    }

    private function collect(array $candidate, bool $debug): KaspiProductionPush
    {
        $sku = (string) ($candidate['sku'] ?? '');
        if (blank($sku)) {
            throw new \RuntimeException('candidate_sku_missing');
        }

        $kaspiUrl = (string) ($candidate['kaspi_product_url'] ?? '');
        $resolutionMethod = 'existing';
        if (blank($kaspiUrl)) {
            $resolved = $this->urlResolver->resolve($sku, (string) ($candidate['name'] ?? ''), $debug, [
                'storefront_url' => $candidate['storefront_url'] ?? null,
                'slug' => $candidate['slug'] ?? null,
            ]);
            $kaspiUrl = (string) $resolved['url'];
            $resolutionMethod = (string) ($resolved['method'] ?? 'unknown');
        }

        $collected = $this->collector->collectUrl($kaspiUrl, $sku, $debug);
        $parserPayload = (array) $collected['parser_payload'];
        $content = [
            'name' => $parserPayload['name'] ?? null,
            'description' => $parserPayload['description'] ?? null,
            'attributes' => array_values((array) data_get($parserPayload, 'cleaned.attributes', [])),
            'images' => collect((array) data_get($parserPayload, 'cleaned.images', []))
                ->values()
                ->map(fn (string $url, int $index): array => ['url' => $url, 'position' => $index + 1])
                ->all(),
        ];
        $payload = [
            'version' => 1,
            'request_id' => (string) Str::uuid(),
            'collected_at' => now()->toIso8601String(),
            'sku' => $sku,
            'kaspi_url' => (string) $collected['url'],
            'content' => $content,
            'source' => [
                'collector' => 'local-playwright',
                'parser_version' => '1',
                'url_resolution_method' => $resolutionMethod,
            ],
        ];
        $this->validator->validate($payload, strlen(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));

        return KaspiProductionPush::query()->create([
            'product_id' => null,
            'sku' => $sku,
            'kaspi_url' => (string) $collected['url'],
            'request_id' => $payload['request_id'],
            'content_hash' => $this->validator->contentHash($payload),
            'collected_payload' => $payload,
            'status' => 'collected',
            'collected_at' => now(),
        ]);
    }

    /**
     * @return array{http_status: int, body: array<string, mixed>}
     */
    private function send(KaspiProductionPush $push): array
    {
        $url = (string) config('services.kaspi.production_api_url');
        $token = (string) config('services.kaspi.production_api_token');
        if (blank($url) || blank($token)) {
            throw new \RuntimeException('production_api_not_configured');
        }

        $response = null;

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                $response = Http::timeout(30)
                    ->acceptJson()
                    ->withToken($token)
                    ->withHeaders(['Content-Type' => 'application/json'])
                    ->withoutRedirecting()
                    ->post($url, $push->collected_payload);
            } catch (ConnectionException $exception) {
                if ($attempt === 3) {
                    throw $exception;
                }

                usleep(500_000 * $attempt);

                continue;
            }

            if (! $response->serverError() || $attempt === 3) {
                break;
            }

            usleep(500_000 * $attempt);
        }

        if (! $response) {
            throw new \RuntimeException('production_api_no_response');
        }

        // A 3xx here means the configured URL doesn't match the canonical domain.
        // Guzzle normally follows redirects and silently converts POST→GET, losing the body.
        // withoutRedirecting() makes this visible so we can fail fast with a clear message.
        if ($response->redirect()) {
            $location = $response->header('Location') ?: '(no Location header)';
            throw new \RuntimeException('production_api_unexpected_redirect:'.$response->status().':'.$location);
        }

        return [
            'http_status' => $response->status(),
            'body' => is_array($response->json()) ? $response->json() : ['ok' => false, 'error' => 'invalid_json_response'],
        ];
    }

    private function recordResponse(KaspiProductionPush $push, int $httpStatus, string $status, array $body): void
    {
        $push->update([
            'status' => $httpStatus >= 200 && $httpStatus < 300 ? 'sent' : 'failed',
            'production_status' => $status,
            'http_status' => $httpStatus,
            'response_summary' => $this->safeResponse($body),
            'error_code' => $body['error'] ?? null,
            'sent_at' => now(),
        ]);
    }

    private function existingReusablePush(string $sku, bool $force): ?KaspiProductionPush
    {
        if ($force) {
            return null;
        }

        return KaspiProductionPush::query()
            ->where('sku', $sku)
            ->whereIn('status', ['collected', 'failed', 'sent'])
            ->latest('id')
            ->first();
    }

    private function row(array $candidate, string $status, string $message, ?KaspiProductionPush $push): array
    {
        $payload = (array) ($push?->collected_payload ?: []);

        return [
            'sku' => $candidate['sku'] ?? $push?->sku,
            'candidate_status' => $this->candidateStatus($candidate),
            'kaspi_url' => $push?->kaspi_url ?: ($candidate['kaspi_product_url'] ?? null),
            'resolution_method' => data_get($payload, 'source.url_resolution_method', filled($candidate['kaspi_product_url'] ?? null) ? 'existing' : null),
            'image_count' => count((array) data_get($payload, 'content.images', [])),
            'description_present' => filled(data_get($payload, 'content.description')),
            'attribute_count' => count((array) data_get($payload, 'content.attributes', [])),
            'payload_valid' => (bool) $push,
            'status' => $status,
            'message' => $message,
            'request_id' => $push?->request_id,
            'content_hash' => $push?->content_hash,
        ];
    }

    private function safeResponse(array $body): array
    {
        unset($body['token'], $body['authorization'], $body['cookies']);

        return $body;
    }

    private function candidateStatus(array $candidate): string
    {
        return match (true) {
            (bool) ($candidate['manual_content_protected'] ?? false) => 'protected',
            ! (bool) ($candidate['has_images'] ?? false) && ! (bool) ($candidate['has_description'] ?? false) => 'missing_photo_and_description',
            ! (bool) ($candidate['has_images'] ?? false) => 'missing_photo',
            ! (bool) ($candidate['has_description'] ?? false) => 'missing_description',
            default => 'not_missing_content',
        };
    }
}
