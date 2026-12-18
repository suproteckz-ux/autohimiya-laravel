<?php

namespace App\Models;

use App\Models\Traits\SeoMetaTrait;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class SeoPage extends Model
{
    use SeoMetaTrait;
    use SoftDeletes;

    protected $guarded = [];

    protected $casts = [
        'filter_criteria' => 'array',
        'faq'             => 'array',
        'is_active'       => 'boolean',
        'show_comparison' => 'boolean',
        'show_in_blog'    => 'boolean',
        'published_at'    => 'datetime',
    ];

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'seo_page_product');
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class, 'seo_page_category');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
