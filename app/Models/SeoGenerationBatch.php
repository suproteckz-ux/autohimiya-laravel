<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SeoGenerationBatch extends Model
{
    protected $table = 'seo_generation_batches';

    protected $fillable = [
        'type', 'status',
        'total_items', 'pilot_limit', 'success_count', 'error_count', 'skipped_count',
        'estimated_cost_usd', 'actual_cost_usd',
        'filter_description', 'started_by',
        'started_at', 'completed_at', 'error_message',
    ];

    protected $casts = [
        'started_at'         => 'datetime',
        'completed_at'       => 'datetime',
        'estimated_cost_usd' => 'decimal:4',
        'actual_cost_usd'    => 'decimal:4',
    ];

    /**
     * Abort the batch immediately: set status='failed' and store the reason.
     * Called when a system-level blocker (e.g. budget exhausted) prevents ALL
     * remaining jobs from running. Remaining queue jobs should check for 'failed'
     * status and silently delete themselves without incrementing any counter.
     */
    public function markAborted(string $reason): void
    {
        static::where('id', $this->id)
            ->whereIn('status', ['running', 'pending'])
            ->update([
                'status'        => 'failed',
                'error_message' => mb_substr($reason, 0, 500),
                'completed_at'  => now(),
            ]);
    }

    public function incrementSuccess(): void
    {
        static::where('id', $this->id)->increment('success_count');
        $this->checkPilotLimit();
        $this->checkCompletion();
    }

    public function incrementError(): void
    {
        static::where('id', $this->id)->increment('error_count');
        $this->checkCompletion();
    }

    public function incrementSkipped(): void
    {
        static::where('id', $this->id)->increment('skipped_count');
        $this->checkCompletion();
    }

    public function progressPercent(): int
    {
        if ($this->total_items <= 0) return 0;
        $done = $this->success_count + $this->error_count + $this->skipped_count;
        return (int) round($done / $this->total_items * 100);
    }

    public function statusLabel(): string
    {
        return match($this->status) {
            'pending'   => 'Ожидание',
            'running'   => 'Выполняется',
            'paused'    => 'Пауза (пилот)',
            'completed' => 'Завершено',
            'failed'    => 'Ошибка',
            'cancelled' => 'Отменено',
            default     => $this->status,
        };
    }

    private function checkPilotLimit(): void
    {
        $fresh = static::find($this->id);
        if (!$fresh || $fresh->status !== 'running') return;
        $limit = (int) ($fresh->pilot_limit ?? 0);
        if ($limit > 0 && $fresh->success_count >= $limit) {
            static::where('id', $this->id)->update(['status' => 'paused']);
        }
    }

    private function checkCompletion(): void
    {
        $fresh = static::find($this->id);
        if (!$fresh || $fresh->status !== 'running') return;
        $done = $fresh->success_count + $fresh->error_count + $fresh->skipped_count;
        if ($done >= $fresh->total_items) {
            static::where('id', $this->id)->update([
                'status'       => $fresh->success_count > 0 ? 'completed' : 'failed',
                'completed_at' => now(),
            ]);
        }
    }
}
