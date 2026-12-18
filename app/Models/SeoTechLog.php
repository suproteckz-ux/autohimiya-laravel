<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SeoTechLog extends Model
{
    protected $fillable = ['type', 'source', 'details'];

    protected $casts = [
        'details' => 'array',
    ];

    public static function record(string $type, string $source = 'system', array $details = []): self
    {
        return self::create([
            'type'    => $type,
            'source'  => $source,
            'details' => $details ?: null,
        ]);
    }
}
