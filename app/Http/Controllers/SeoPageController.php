<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\SeoFilter;
use App\Models\SeoPage;

class SeoPageController extends Controller
{
    // ──────────────────────────────────────────────────────────────
    // /{slug} — SEO-страница из БД
    // ──────────────────────────────────────────────────────────────

    public function show(string $slug)
    {
        $page = SeoPage::active()
            ->where('slug', $slug)
            ->with([
                'products' => fn ($q) => $q->active()->with('brand'),
                'categories',
            ])
            ->first(); // first() → null, не исключение

        // SEO-страница не найдена → 404 (не 500)
        if (! $page) {
            abort(404);
        }

        $breadcrumbs = ($page->show_in_blog ?? false)
            ? [
                ['name' => 'Блог', 'url' => route('blog')],
                ['name' => $page->seoH1()],
            ]
            : [
                ['name' => $page->seoH1()],
            ];

        $filterPagination = null;
        $seoRobots = null;
        if ($page->filter_criteria) {
            $filterPagination = app(\App\Services\SeoManager\FilterProducts::class)
                ->query($page->filter_criteria)->with('brand')->orderBy('id')->paginate(24);
            $page->setRelation('products', $filterPagination->getCollection());
            if ($filterPagination->isEmpty() || request()->query()) {
                $seoRobots = 'noindex, follow';
            }
        }

        return view('pages.seo-page', compact('page', 'breadcrumbs', 'filterPagination', 'seoRobots'));
    }

    // ──────────────────────────────────────────────────────────────
    // /{categorySlug}/{brandSlug} — SEO-фильтр
    // ──────────────────────────────────────────────────────────────

    public function filter(string $categorySlug, string $brandSlug)
    {
        // Ищем только вручную созданные, активные, индексируемые фильтры
        $filter = SeoFilter::active()
            ->where('is_indexed', true)
            ->whereHas('category', fn ($q) => $q->active()->where('slug', $categorySlug))
            ->whereHas('brand', fn ($q) => $q->active()->where('slug', $brandSlug))
            ->with([
                'category:id,name,slug,parent_id',
                'brand:id,name,slug',
            ])
            ->first(); // first() → null, не firstOrFail()

        // SEO-фильтра нет → 404
        // НЕ редиректим на каталог, т.к. это может быть не наша страница
        if (! $filter) {
            abort(404);
        }

        // Товары этой категории + бренда
        $products = Product::active()
            ->where('category_id', $filter->category_id)
            ->where('brand_id', $filter->brand_id)
            ->with(['brand:id,name,slug', 'category:id,name,slug'])
            ->orderByDesc('is_hit')
            ->paginate(24);

        $canonical = url("/{$categorySlug}/{$brandSlug}");

        $breadcrumbs = array_values(array_filter([
            ['name' => 'Каталог', 'url' => route('catalog.index')],
            ['name' => $filter->category->name, 'url' => route('categories.show', $categorySlug)],
            ['name' => $filter->brand->name],
        ]));

        return view('pages.seo-page', compact(
            'filter',
            'products',
            'canonical',
            'breadcrumbs'
        ));
    }
}
