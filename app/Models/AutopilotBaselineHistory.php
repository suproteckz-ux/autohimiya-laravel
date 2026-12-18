<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AutopilotBaselineHistory extends Model
{
    protected $table = 'autopilot_baseline_history';

    protected $fillable = [
        'autopilot_setting_id', 'locked_at', 'period_from', 'period_to',
        'period_days', 'clicks', 'impressions', 'ctr', 'avg_position', 'notes',
    ];

    protected $casts = [
        'locked_at'    => 'date',
        'period_from'  => 'date',
        'period_to'    => 'date',
        'ctr'          => 'float',
        'avg_position' => 'float',
    ];

    public function setting(): BelongsTo
    {
        return $this->belongsTo(AutopilotSetting::class, 'autopilot_setting_id');
    }
}
