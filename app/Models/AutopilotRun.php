<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AutopilotRun extends Model
{
    protected $table = 'autopilot_runs';

    protected $fillable = [
        'type', 'status', 'started_at', 'completed_at',
        'pages_analyzed', 'opportunities_found', 'pages_optimized', 'pages_published',
        'ai_cost_usd', 'error_message', 'metadata',
    ];

    protected $casts = [
        'started_at'   => 'datetime',
        'completed_at' => 'datetime',
        'ai_cost_usd'  => 'decimal:6',
        'metadata'     => 'array',
    ];

    public function opportunities(): HasMany
    {
        return $this->hasMany(AutopilotOpportunity::class, 'run_id');
    }

    public function optimizations(): HasMany
    {
        return $this->hasMany(AutopilotOptimization::class, 'run_id');
    }

    public function markRunning(): void
    {
        $this->update(['status' => 'running', 'started_at' => now()]);
    }

    public function markCompleted(array $stats = []): void
    {
        $this->update(array_merge($stats, ['status' => 'completed', 'completed_at' => now()]));
    }

    public function markFailed(string $error): void
    {
        $this->update(['status' => 'failed', 'completed_at' => now(), 'error_message' => mb_substr($error, 0, 2000)]);
    }
}
