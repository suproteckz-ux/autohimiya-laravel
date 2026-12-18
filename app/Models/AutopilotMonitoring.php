<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AutopilotMonitoring extends Model
{
    protected $table = 'autopilot_monitoring';

    protected $fillable = [
        'optimization_id', 'entity_type', 'entity_id', 'page_url', 'gsc_setting_id',
        'baseline_period_from', 'baseline_period_to',
        'baseline_clicks', 'baseline_impressions', 'baseline_ctr', 'baseline_position',
        'cp7_clicks',  'cp7_impressions',  'cp7_ctr',  'cp7_position',  'cp7_checked_at',
        'cp14_clicks', 'cp14_impressions', 'cp14_ctr', 'cp14_position', 'cp14_checked_at',
        'cp28_clicks', 'cp28_impressions', 'cp28_ctr', 'cp28_position', 'cp28_checked_at',
        'cp56_clicks', 'cp56_impressions', 'cp56_ctr', 'cp56_position', 'cp56_checked_at',
        'status', 'status_updated_at', 'notes',
    ];

    protected $casts = [
        'baseline_period_from' => 'date',
        'baseline_period_to'   => 'date',
        'baseline_ctr'         => 'float',
        'baseline_position'    => 'float',
        'cp7_ctr'  => 'float', 'cp7_position'  => 'float', 'cp7_checked_at'  => 'datetime',
        'cp14_ctr' => 'float', 'cp14_position' => 'float', 'cp14_checked_at' => 'datetime',
        'cp28_ctr' => 'float', 'cp28_position' => 'float', 'cp28_checked_at' => 'datetime',
        'cp56_ctr' => 'float', 'cp56_position' => 'float', 'cp56_checked_at' => 'datetime',
        'status_updated_at' => 'datetime',
    ];

    public function optimization(): BelongsTo { return $this->belongsTo(AutopilotOptimization::class); }

    public function daysSinceOptimization(): int
    {
        $publishedAt = $this->optimization?->published_at;
        return $publishedAt ? (int) $publishedAt->diffInDays(now()) : 0;
    }

    public function pendingCheckpoints(): array
    {
        $days    = $this->daysSinceOptimization();
        $pending = [];
        if ($days >= 7  && $this->cp7_checked_at === null)  $pending[] = 7;
        if ($days >= 14 && $this->cp14_checked_at === null) $pending[] = 14;
        if ($days >= 28 && $this->cp28_checked_at === null) $pending[] = 28;
        if ($days >= 56 && $this->cp56_checked_at === null) $pending[] = 56;
        return $pending;
    }
}
