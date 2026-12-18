<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SeoRevision extends Model
{
    protected $table      = 'seo_revisions';
    public    $timestamps = false;

    protected $fillable = [
        'entity_type', 'entity_id', 'field',
        'old_value', 'new_value', 'changed_by',
        'source', 'ai_model', 'status',
    ];

    protected $casts = [
        'created_at' => 'datetime',
    ];

    public static function record(
        string  $entityType,
        string  $entityId,
        string  $field,
        ?string $oldValue,
        ?string $newValue,
        string  $source = 'manual',
        ?string $changedBy = null,
        ?string $aiModel = null,
        ?string $status = null,
    ): self {
        return self::create([
            'entity_type' => $entityType,
            'entity_id'   => $entityId,
            'field'       => $field,
            'old_value'   => $oldValue,
            'new_value'   => $newValue,
            'source'      => $source,
            'changed_by'  => $changedBy,
            'ai_model'    => $aiModel,
            'status'      => $status,
        ]);
    }
}
