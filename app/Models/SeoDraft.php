<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SeoDraft extends Model
{
    protected $table = 'seo_drafts';

    protected $fillable = [
        'entity_type', 'entity_id',
        'meta_title', 'meta_description', 'h1', 'seo_text',
        'status', 'ai_generated', 'source', 'ai_model',
        'ai_warnings', 'ai_missing_info', 'has_blocking_warnings',
        'generated_at', 'approved_at', 'approved_by',
    ];

    protected $casts = [
        'ai_generated'          => 'boolean',
        'has_blocking_warnings' => 'boolean',
        'ai_warnings'           => 'array',
        'ai_missing_info'       => 'array',
        'generated_at'          => 'datetime',
        'approved_at'           => 'datetime',
    ];

    public static function forEntity(string $entityType, string $entityId): \Illuminate\Database\Eloquent\Builder
    {
        return static::where('entity_type', $entityType)->where('entity_id', $entityId);
    }

    public function isComplete(): bool
    {
        return !empty($this->meta_title) && !empty($this->meta_description) && !empty($this->h1);
    }
}
