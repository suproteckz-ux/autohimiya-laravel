<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Crypt;

class GscSetting extends Model
{
    protected $fillable = [
        'site_url', 'service_account_email', 'encrypted_key_json', 'is_active', 'last_sync_at',
    ];

    protected $casts = [
        'is_active'    => 'boolean',
        'last_sync_at' => 'datetime',
    ];

    public function syncLogs(): HasMany
    {
        return $this->hasMany(GscSyncLog::class);
    }

    public function hasKey(): bool
    {
        return !empty($this->encrypted_key_json);
    }

    public function decryptKeyJson(): array
    {
        if (!$this->hasKey()) {
            throw new \RuntimeException('GSC service account key not configured.');
        }
        return json_decode(Crypt::decrypt($this->encrypted_key_json), true, 512, JSON_THROW_ON_ERROR);
    }

    public static function active(): ?self
    {
        return static::where('is_active', true)->first();
    }
}
