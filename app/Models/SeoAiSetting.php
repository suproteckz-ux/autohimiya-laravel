<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

class SeoAiSetting extends Model
{
    protected $table = 'seo_ai_settings';

    protected $fillable = [
        'provider', 'api_key_encrypted', 'model',
        'max_tokens', 'timeout_seconds', 'retries', 'concurrent_requests',
        'daily_limit_usd', 'monthly_limit_usd', 'job_limit_usd', 'batch_size',
        'system_prompt_product', 'system_prompt_category',
        'auto_publish_on_success', 'auto_publish_categories_on_success',
        'connection_status', 'connection_error', 'last_verified_at',
    ];

    protected $casts = [
        'max_tokens'                         => 'integer',
        'timeout_seconds'                    => 'integer',
        'retries'                            => 'integer',
        'concurrent_requests'                => 'integer',
        'daily_limit_usd'                    => 'decimal:4',
        'monthly_limit_usd'                  => 'decimal:4',
        'job_limit_usd'                      => 'decimal:4',
        'batch_size'                         => 'integer',
        'auto_publish_on_success'            => 'boolean',
        'auto_publish_categories_on_success' => 'boolean',
        'last_verified_at'                   => 'datetime',
    ];

    public function setApiKeyAttribute(?string $value): void
    {
        $this->attributes['api_key_encrypted'] = $value ? Crypt::encryptString($value) : null;
    }

    public function getApiKeyAttribute(): ?string
    {
        if (empty($this->attributes['api_key_encrypted'])) {
            return null;
        }
        try {
            return Crypt::decryptString($this->attributes['api_key_encrypted']);
        } catch (\Throwable) {
            return null;
        }
    }

    public function getMaskedApiKeyAttribute(): string
    {
        $key = $this->api_key;
        if (!$key) return '';
        $visible = mb_strlen($key) > 8 ? mb_substr($key, 0, 7) : mb_substr($key, 0, 3);
        return $visible . str_repeat('*', 20);
    }

    public static function current(): self
    {
        return static::firstOrCreate(['id' => 1], [
            'provider'                           => 'mock',
            'model'                              => 'gpt-4o-mini',
            'max_tokens'                         => 1200,
            'timeout_seconds'                    => 45,
            'retries'                            => 2,
            'concurrent_requests'                => 3,
            'daily_limit_usd'                    => 0,
            'monthly_limit_usd'                  => 0,
            'job_limit_usd'                      => 0,
            'batch_size'                         => 25,
            'auto_publish_on_success'            => false,
            'auto_publish_categories_on_success' => false,
        ]);
    }

    public function resolvedApiKey(): string
    {
        return $this->api_key ?? '';
    }
}
