<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class AutopilotOptimization extends Model
{
    protected $table = 'autopilot_optimizations';

    protected $fillable = [
        'opportunity_id', 'entity_type', 'entity_id', 'scenario', 'merged_scenarios',
        'ai_model', 'ai_model_role', 'ai_prompt_version',
        'ai_input_tokens', 'ai_output_tokens', 'ai_cost_usd',
        'status', 'proposed_changes', 'previous_seo', 'published_seo',
        'validation_warnings', 'validation_errors', 'rejection_reason', 'optimization_reason',
        'gsc_queries_used', 'published_at', 'rolled_back_at', 'run_id',
    ];

    protected $casts = [
        'proposed_changes'    => 'array',
        'previous_seo'        => 'array',
        'published_seo'       => 'array',
        'validation_warnings' => 'array',
        'validation_errors'   => 'array',
        'gsc_queries_used'    => 'array',
        'merged_scenarios'    => 'array',
        'ai_cost_usd'         => 'decimal:6',
        'published_at'        => 'datetime',
        'rolled_back_at'      => 'datetime',
    ];

    public function opportunity(): BelongsTo { return $this->belongsTo(AutopilotOpportunity::class); }
    public function run(): BelongsTo         { return $this->belongsTo(AutopilotRun::class); }
    public function monitoring(): HasOne     { return $this->hasOne(AutopilotMonitoring::class, 'optimization_id'); }
}
