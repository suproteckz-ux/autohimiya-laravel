<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class AutopilotOpportunity extends Model
{
    protected $table = 'autopilot_opportunities';

    protected $fillable = [
        'entity_type', 'entity_id', 'scenario', 'priority_score', 'priority_reason',
        'page_url', 'impressions_28d', 'clicks_28d', 'avg_position_28d', 'avg_ctr_28d',
        'top_queries', 'data_period_from', 'data_period_to',
        'status', 'skip_reason', 'identified_at', 'expires_at', 'gsc_setting_id', 'run_id',
    ];

    protected $casts = [
        'priority_score'   => 'float',
        'avg_position_28d' => 'float',
        'avg_ctr_28d'      => 'float',
        'top_queries'      => 'array',
        'data_period_from' => 'date',
        'data_period_to'   => 'date',
        'identified_at'    => 'datetime',
        'expires_at'       => 'datetime',
    ];

    public function run(): BelongsTo         { return $this->belongsTo(AutopilotRun::class); }
    public function optimization(): HasOne   { return $this->hasOne(AutopilotOptimization::class, 'opportunity_id'); }

    public function markProcessing(): void   { $this->update(['status' => 'processing']); }
    public function markOptimized(): void    { $this->update(['status' => 'optimized']); }
    public function markSkipped(string $r): void { $this->update(['status' => 'skipped', 'skip_reason' => mb_substr($r, 0, 500)]); }
    public function markBlocked(string $r): void { $this->update(['status' => 'blocked', 'skip_reason' => mb_substr($r, 0, 500)]); }
}
