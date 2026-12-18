<?php

namespace App\Services\Gsc;

use App\Models\GscSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Fetches OAuth2 access tokens for a Google service account using JWT.
 * Does NOT require the google/auth SDK — uses PHP's built-in OpenSSL + Laravel HTTP.
 */
class GscAuthService
{
    private const TOKEN_ENDPOINT = 'https://oauth2.googleapis.com/token';
    // AH-SEO-06: upgraded from webmasters.readonly to allow sitemap submission
    private const SCOPE          = 'https://www.googleapis.com/auth/webmasters';
    private const GRANT_TYPE     = 'urn:ietf:params:oauth:grant-type:jwt-bearer';

    public function getAccessToken(GscSetting $setting): string
    {
        $cacheKey = 'gsc_access_token_' . $setting->id;

        return Cache::remember($cacheKey, 3300, function () use ($setting) {
            return $this->fetchFreshToken($setting);
        });
    }

    public function clearCachedToken(GscSetting $setting): void
    {
        Cache::forget('gsc_access_token_' . $setting->id);
    }

    private function fetchFreshToken(GscSetting $setting): string
    {
        $keyData = $setting->decryptKeyJson();

        $jwt = $this->buildSignedJwt(
            $keyData['client_email'],
            $keyData['private_key'],
        );

        $response = Http::asForm()->post(self::TOKEN_ENDPOINT, [
            'grant_type' => self::GRANT_TYPE,
            'assertion'  => $jwt,
        ]);

        if (!$response->successful()) {
            throw new \RuntimeException(
                'GSC token request failed: ' . $response->body()
            );
        }

        return $response->json('access_token')
            ?? throw new \RuntimeException('GSC: missing access_token in response');
    }

    private function buildSignedJwt(string $clientEmail, string $privateKey): string
    {
        $now = time();

        $header = $this->base64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claims = $this->base64url(json_encode([
            'iss'   => $clientEmail,
            'scope' => self::SCOPE,
            'aud'   => self::TOKEN_ENDPOINT,
            'iat'   => $now,
            'exp'   => $now + 3600,
        ]));

        $unsigned = "{$header}.{$claims}";

        $key = openssl_pkey_get_private($privateKey);
        if ($key === false) {
            throw new \RuntimeException('GSC: invalid private key in service account JSON');
        }

        $signature = '';
        if (!openssl_sign($unsigned, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('GSC: failed to sign JWT');
        }

        return $unsigned . '.' . $this->base64url($signature);
    }

    private function base64url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
