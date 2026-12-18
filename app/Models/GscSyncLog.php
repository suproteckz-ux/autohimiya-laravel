<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GscSyncLog extends Model
{
    protected $fillable = [
        'gsc_setting_id', 'type', 'status',
        'date_from', 'date_to', 'rows_imported',
        'error_message', 'started_at', 'completed_at',
    ];

    protected $casts = [
        'date_from'    => 'date',
        'date_to'      => 'date',
        'started_at'   => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function gscSetting(): BelongsTo
    {
        return $this->belongsTo(GscSetting::class);
    }
}
