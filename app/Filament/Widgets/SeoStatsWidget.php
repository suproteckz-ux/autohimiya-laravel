<?php

namespace App\Filament\Widgets;

use App\Models\AiUsageLog;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\DB;

class SeoStatsWidget extends StatsOverviewWidget
{
    protected static ?int $sort = 1;
    protected static bool $isLazy = false;
    protected ?string $pollingInterval = null;
    protected int | string | array $columnSpan = 'full';

    protected function getStats(): array
    {
        try {
            // Products
            $totalActive = DB::table('products')->where('is_active', 1)->count();

            $withTitle = DB::table('products')
                ->where('is_active', 1)
                ->whereNotNull('meta_title')->where('meta_title', '!=', '')
                ->count();

            $complete = DB::table('products')
                ->where('is_active', 1)
                ->whereNotNull('meta_title')->where('meta_title', '!=', '')
                ->whereNotNull('meta_description')->where('meta_description', '!=', '')
                ->whereNotNull('h1')->where('h1', '!=', '')
                ->count();

            $partial  = $withTitle - $complete;
            $autoOnly = $totalActive - $withTitle;

            // AI drafts (from seo_drafts table)
            $aiDrafts = DB::table('seo_drafts')
                ->where('entity_type', 'product')
                ->where('status', 'draft')
                ->count();

            $aiPublished = DB::table('seo_drafts')
                ->where('entity_type', 'product')
                ->where('status', 'published')
                ->count();

            // Categories
            $catTotal = DB::table('categories')->count();

            $catWithSeo = DB::table('categories')
                ->whereNotNull('meta_title')->where('meta_title', '!=', '')
                ->count();

            $catFull = DB::table('categories')
                ->whereNotNull('meta_title')->where('meta_title', '!=', '')
                ->whereNotNull('meta_description')->where('meta_description', '!=', '')
                ->whereNotNull('h1')->where('h1', '!=', '')
                ->count();

            $catPartial = $catWithSeo - $catFull;
            $catNone    = $catTotal - $catWithSeo;

            // Pages
            $pagesWithSeo = DB::table('seo_page_settings')
                ->whereNotNull('meta_title')->where('meta_title', '!=', '')
                ->count();

            // AI errors
            $aiErrors = 0;
            if (DB::getSchemaBuilder()->hasTable('ai_usage_logs')) {
                $aiErrors = DB::table('ai_usage_logs')
                    ->where('status', 'error')
                    ->whereDate('created_at', '>=', now()->subDays(7))
                    ->count();
            }

        } catch (\Throwable) {
            $totalActive = $withTitle = $complete = $partial = $autoOnly = 0;
            $aiDrafts = $aiPublished = 0;
            $catTotal = $catWithSeo = $catFull = $catPartial = $catNone = 0;
            $pagesWithSeo = $aiErrors = 0;
        }

        $pct = fn ($n, $t) => $t > 0 ? number_format($n / $t * 100, 1) . '%' : '0.0%';

        return [
            Stat::make('Активных товаров', number_format($totalActive, 0, '.', ' '))
                ->description('В каталоге')
                ->color('gray'),

            Stat::make('Товаров с SEO Title', number_format($withTitle, 0, '.', ' '))
                ->description($pct($withTitle, $totalActive) . ' каталога')
                ->color($withTitle > 0 ? 'success' : 'gray'),

            Stat::make('SEO заполнено полностью', number_format($complete, 0, '.', ' '))
                ->description($pct($complete, $totalActive) . ' — title + desc + h1')
                ->color($complete > 0 ? 'success' : 'gray'),

            Stat::make('Частично оптимизировано', number_format($partial, 0, '.', ' '))
                ->description($pct($partial, $totalActive) . ' — не все поля')
                ->color($partial > 0 ? 'warning' : 'gray'),

            Stat::make('Только авто-SEO', number_format($autoOnly, 0, '.', ' '))
                ->description($pct($autoOnly, $totalActive) . ' — без ручного SEO')
                ->color($autoOnly > 0 ? 'danger' : 'success'),

            Stat::make('AI черновики (товары)', number_format($aiDrafts, 0, '.', ' '))
                ->description('Ожидают публикации')
                ->color($aiDrafts > 0 ? 'info' : 'gray'),

            Stat::make('Опубликовано через AI', number_format($aiPublished, 0, '.', ' '))
                ->description($pct($aiPublished, $totalActive) . ' каталога')
                ->color($aiPublished > 0 ? 'success' : 'gray'),

            Stat::make('Категорий с SEO', number_format($catWithSeo, 0, '.', ' ') . ' / ' . number_format($catTotal, 0, '.', ' '))
                ->description("Полн: {$catFull} · Частич: {$catPartial} · Пусто: {$catNone}")
                ->color($catFull > 0 ? 'success' : 'gray'),

            Stat::make('Страниц с SEO', number_format($pagesWithSeo, 0, '.', ' '))
                ->description('Коммерческих страниц из 5')
                ->color($pagesWithSeo === 5 ? 'success' : ($pagesWithSeo > 0 ? 'warning' : 'gray')),

            Stat::make('Ошибок AI (7 дней)', number_format($aiErrors, 0, '.', ' '))
                ->description($aiErrors > 0 ? 'Требуют внимания' : 'Всё в порядке')
                ->color($aiErrors > 0 ? 'danger' : 'success'),
        ];
    }
}
