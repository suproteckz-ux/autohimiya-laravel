<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Architecture stub for future Yandex Webmaster integration.
 * Per ТЗ §10: подготовить архитектуру, но не интегрировать сейчас.
 */
class YandexSetting extends Model
{
    protected $fillable = ['host_url', 'oauth_token', 'user_id', 'is_active', 'connected_at'];
    protected $hidden = ['oauth_token'];
    protected $casts = [
        'is_active'    => 'boolean',
        'connected_at' => 'datetime',
    ];
}
