<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AutopilotReport extends Model
{
    protected $table = 'autopilot_reports';

    protected $fillable = [
        'period_from', 'period_to', 'file_path', 'file_size', 'status',
        'generated_at', 'expires_at', 'file_deleted_at',
        'download_count', 'error_message', 'scaling_recommendations', 'run_id',
    ];

    protected $casts = [
        'period_from'             => 'date',
        'period_to'               => 'date',
        'generated_at'            => 'datetime',
        'expires_at'              => 'datetime',
        'file_deleted_at'         => 'datetime',
        'scaling_recommendations' => 'array',
    ];

    public function run(): BelongsTo { return $this->belongsTo(AutopilotRun::class); }

    public function downloadUrl(): ?string
    {
        if ($this->status !== 'ready' || !$this->file_path || $this->file_deleted_at) return null;
        return route('admin.reports.download', $this->id);
    }

    public function isFileAvailable(): bool
    {
        return $this->status === 'ready' && (bool) $this->file_path && !$this->file_deleted_at;
    }

    public function fileSizeKb(): string
    {
        if (!$this->file_size) return '—';
        return number_format($this->file_size / 1024, 1) . ' KB';
    }

    public function markReady(string $filePath, int $bytes, ?array $recommendations = null): void
    {
        $this->update([
            'file_path'               => $filePath,
            'file_size'               => $bytes,
            'status'                  => 'ready',
            'generated_at'            => now(),
            'expires_at'              => now()->addDays(30),
            'scaling_recommendations' => $recommendations,
        ]);
    }

    public function markFailed(string $error): void
    {
        $this->update(['status' => 'failed', 'error_message' => mb_substr($error, 0, 2000)]);
    }
}
