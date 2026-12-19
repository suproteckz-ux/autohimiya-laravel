<?php

use App\Http\Controllers\Storefront\CatalogController;
use App\Http\Controllers\Storefront\CategoryController;
use App\Http\Controllers\Storefront\ContactController;
use App\Http\Controllers\Storefront\HomeController;
use App\Http\Controllers\Storefront\ProductController;
use App\Http\Controllers\Storefront\RobotsController;
use App\Http\Controllers\Storefront\SearchController;
use App\Http\Controllers\KaspiStockFeedController;
use Illuminate\Support\Facades\Route;

Route::get('/', HomeController::class)->name('home');
Route::get('/catalog', [CatalogController::class, 'index'])->name('catalog.index');
Route::get('/contacts', ContactController::class)->name('contacts');
Route::get('/category/{slug}', [CategoryController::class, 'show'])->name('categories.show');
Route::get('/product/{slug}', [ProductController::class, 'show'])->name('products.show');
Route::get('/search', [SearchController::class, 'index'])->name('search.index');
// Main sitemap: returns a sitemapindex that lists all sub-sitemaps.
// The old Storefront\SitemapController (flat urlset) is replaced by the
// index() method on App\Http\Controllers\SitemapController.
Route::get('/sitemap.xml', [\App\Http\Controllers\SitemapController::class, 'index'])->name('sitemap');
Route::get('/robots.txt', RobotsController::class)->name('robots');

// Sub-sitemaps (SEO module)
Route::get('/sitemap-categories.xml',  [\App\Http\Controllers\SitemapController::class, 'categories'])->name('sitemap.categories');
Route::get('/sitemap-products.xml',    [\App\Http\Controllers\SitemapController::class, 'products'])->name('sitemap.products');
Route::get('/sitemap-brands.xml',      [\App\Http\Controllers\SitemapController::class, 'brands'])->name('sitemap.brands');
Route::get('/sitemap-seo-pages.xml',   [\App\Http\Controllers\SitemapController::class, 'seoPages'])->name('sitemap.seo-pages');
Route::get('/sitemap-seo-filters.xml', [\App\Http\Controllers\SitemapController::class, 'seoFilters'])->name('sitemap.seo-filters');
Route::get('/sitemap-blog.xml',        [\App\Http\Controllers\SitemapController::class, 'blog'])->name('sitemap.blog');

// Autopilot report download (admin, authenticated)
Route::get('/admin/reports/{id}/download', [\App\Http\Controllers\AutopilotReportDownloadController::class, 'download'])
    ->name('admin.reports.download')
    ->middleware(['web', 'auth'])
    ->whereNumber('id');

Route::redirect('/admin/enrichment-tasks', '/admin/catalog-enrichment-tasks');

// Kaspi stock feed — public, no auth (Kaspi reads this)
// In OBSERVE mode this generates hypothetical stock (not yet live).
// Switch to production Kaspi settings ONLY after manual verification.
Route::get('/kaspi-feed.xml', KaspiStockFeedController::class)->name('kaspi.stock.feed');

// SEO filter pages: /{categorySlug}/{brandSlug} (must be before single-segment catch-all)
// Pattern: only lowercase slugs, letters/digits/hyphens, min length 2
Route::get('/{categorySlug}/{brandSlug}', [\App\Http\Controllers\SeoPageController::class, 'filter'])
    ->name('seo.filter')
    ->where([
        'categorySlug' => '[a-z0-9][a-z0-9\-]*',
        'brandSlug'    => '[a-z0-9][a-z0-9\-]*',
    ]);

// SEO custom pages: /{slug} (must be LAST — catch-all single-segment)
Route::get('/{slug}', [\App\Http\Controllers\SeoPageController::class, 'show'])
    ->name('seo.page')
    ->where('slug', '[a-z0-9][a-z0-9\-]*');
