<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SeoPageSetting extends Model
{
    protected $table        = 'seo_page_settings';
    protected $primaryKey   = 'page_key';
    protected $keyType      = 'string';
    public    $incrementing = false;

    protected $fillable = [
        'page_key', 'meta_title', 'meta_description', 'h1', 'intro_text',
        'draft_meta_title', 'draft_meta_description', 'draft_h1', 'draft_intro_text',
    ];

    public function hasDraft(): bool
    {
        return !empty($this->draft_meta_title);
    }
}
