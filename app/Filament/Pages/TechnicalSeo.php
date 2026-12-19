<?php

namespace App\Filament\Pages;

use App\Jobs\GscSubmitSitemapJob;
use App\Models\GscSetting;
use App\Models\SeoTechLog;
use App\Services\CacheService;
use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\HtmlString;

class TechnicalSeo extends Page
{
    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-wrench-screwdriver';
    protected static ?string $navigationLabel = 'Технический SEO';
    protected static ?int    $navigationSort  = 11;

    protected Width|string|null $maxContentWidth = Width::Full;

    public function getTitle(): string { return 'Технический SEO'; }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return 'SEO и продвижение';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('refresh_sitemap')
                ->label('Сбросить кеш sitemap')
                ->icon('heroicon-o-arrow-path')
                ->color('warning')
                ->requiresConfirmation()
                ->action(function () {
                    CacheService::forgetSitemap();
                    SeoTechLog::record('sitemap_refresh', 'manual');
                    Notification::make()->title('Кеш sitemap сброшен')->success()->send();
                }),

            Action::make('submit_sitemap_gsc')
                ->label('Отправить sitemap в GSC')
                ->icon('heroicon-o-paper-airplane')
                ->color('primary')
                ->requiresConfirmation()
                ->action(function () {
                    $setting = GscSetting::first();
                    if (! $setting || ! $setting->is_active) {
                        Notification::make()->title('GSC не настроен')->danger()->send();
                        return;
                    }
                    // Sitemap URL must match the registered GSC property prefix, not APP_URL.
                    GscSubmitSitemapJob::dispatch(rtrim($setting->site_url, '/') . '/sitemap.xml');
                    Notification::make()->title('Задание поставлено в очередь')->success()->send();
                }),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Robots.txt')
                ->schema([
                    Placeholder::make('robots_status')
                        ->label('')
                        ->content(function () {
                            $appUrl  = config('app.url');
                            $url     = $appUrl . '/robots.txt';

                            try {
                                $content = \Illuminate\Support\Facades\Http::timeout(5)->get($url)->body();
                            } catch (\Throwable) {
                                $content = null;
                            }

                            if (! $content) {
                                return new HtmlString('<span class="text-red-500">Не удалось получить robots.txt</span>');
                            }

                            $hasConflict = str_contains($content, 'User-agent: Yandex') || str_contains($content, 'User-agent: Googlebot');
                            $hasSitemap  = str_contains($content, 'Sitemap:');

                            $status = $hasConflict
                                ? '<span class="text-red-500 font-bold">⚠ Конфликтующие группы User-agent</span>'
                                : '<span class="text-green-600 font-bold">✓ Единая группа User-agent: *</span>';

                            $sitemapStatus = $hasSitemap
                                ? '<span class="text-green-600">✓ Директива Sitemap присутствует</span>'
                                : '<span class="text-red-500">✗ Директива Sitemap отсутствует</span>';

                            $escaped = e($content);
                            return new HtmlString(
                                "<div class='space-y-2'>{$status}<br>{$sitemapStatus}"
                                . "<pre class='mt-3 text-xs bg-gray-50 dark:bg-gray-800 p-3 rounded overflow-auto max-h-64'>{$escaped}</pre></div>"
                            );
                        }),
                ]),

            Section::make('Sitemap')
                ->schema([
                    Placeholder::make('sitemap_status')
                        ->label('')
                        ->content(function () {
                            $keys = [
                                CacheService::KEY_SITEMAP_INDEX        => 'sitemap.xml (индекс)',
                                CacheService::KEY_SITEMAP_PRODUCTS     => 'sitemap-products.xml',
                                CacheService::KEY_SITEMAP_CATEGORIES   => 'sitemap-categories.xml',
                                CacheService::KEY_SITEMAP_BRANDS       => 'sitemap-brands.xml',
                                CacheService::KEY_SITEMAP_BLOG         => 'sitemap-blog.xml',
                                CacheService::KEY_SITEMAP_SEO_PAGES    => 'sitemap-seo-pages.xml',
                                CacheService::KEY_SITEMAP_SEO_FILTERS  => 'sitemap-seo-filters.xml',
                            ];

                            $rows = '';
                            foreach ($keys as $key => $label) {
                                $cached = Cache::has($key);
                                $icon   = $cached ? '✓' : '○';
                                $color  = $cached ? 'text-green-600' : 'text-gray-400';
                                $rows  .= "<tr><td class='pr-4 py-1'>{$label}</td>"
                                    . "<td class='{$color}'>{$icon} " . ($cached ? 'в кеше' : 'не кеширован') . '</td></tr>';
                            }

                            return new HtmlString(
                                "<table class='text-sm'>{$rows}</table>"
                                . "<p class='text-xs text-gray-500 mt-2'>TTL кеша: 2 ч. Автообновление ежедневно в 04:00.</p>"
                            );
                        }),
                ]),

            Section::make('Google Search Console')
                ->schema([
                    Placeholder::make('gsc_status')
                        ->label('')
                        ->content(function () {
                            try {
                                $setting = GscSetting::first();
                            } catch (\Throwable) {
                                return new HtmlString('<span class="text-gray-400">GSC не настроен</span>');
                            }
                            if (! $setting) {
                                return new HtmlString('<span class="text-red-500">GSC не настроен</span>');
                            }
                            $active = $setting->is_active;
                            $color  = $active ? 'text-green-600' : 'text-red-500';
                            $status = $active ? '✓ Подключён' : '✗ Отключён';

                            try {
                                $lastAttempt = SeoTechLog::where('type', 'gsc_sitemap_submit')->latest()->first();
                                $lastSuccess = SeoTechLog::where('type', 'gsc_sitemap_submit')
                                    ->latest()->limit(100)->get()
                                    ->first(fn ($l) => ($l->details['status'] ?? '') === 'submitted');
                                $submitHtml = $this->renderSubmitStatus($lastAttempt, $lastSuccess);
                            } catch (\Throwable) {
                                $submitHtml = '';
                            }

                            return new HtmlString(
                                "<p class='{$color} font-semibold'>{$status} — " . e($setting->site_url) . "</p>"
                                . $submitHtml
                                . "<p class='text-xs text-gray-400 mt-2'>Scope: webmasters (read-write). Отправка sitemap — еженедельно пн 04:30.</p>"
                            );
                        }),
                ]),

            Section::make('Яндекс Вебмастер')
                ->schema([
                    Placeholder::make('yandex_status')
                        ->label('')
                        ->content(fn () => new HtmlString(
                            '<span class="text-gray-400">Архитектура подготовлена. '
                            . 'Интеграция будет выполнена после отдельного согласования с владельцем.</span>'
                        )),
                ]),

            Section::make('Журнал операций')
                ->schema([
                    Placeholder::make('tech_log')
                        ->label('')
                        ->content(function () {
                            try {
                                $logs = SeoTechLog::latest()->limit(20)->get();
                            } catch (\Throwable) {
                                return new HtmlString('<span class="text-gray-400">Таблица журнала не инициализирована.</span>');
                            }

                            if ($logs->isEmpty()) {
                                return new HtmlString('<span class="text-gray-400">Операций пока не было.</span>');
                            }

                            $rows = '';
                            foreach ($logs as $log) {
                                $details = $log->details ? json_encode($log->details, JSON_UNESCAPED_UNICODE) : '—';
                                $rows   .= "<tr class='border-b border-gray-100 dark:border-gray-700'>"
                                    . "<td class='py-1 pr-3 text-xs text-gray-500'>{$log->created_at->format('d.m H:i')}</td>"
                                    . "<td class='py-1 pr-3 font-mono text-xs'>" . e($log->type) . "</td>"
                                    . "<td class='py-1 pr-3 text-xs text-gray-400'>" . e($log->source ?? '') . "</td>"
                                    . "<td class='py-1 text-xs text-gray-500'>" . e($details) . "</td>"
                                    . "</tr>";
                            }

                            return new HtmlString(
                                "<div class='overflow-auto max-h-72'><table class='w-full'>{$rows}</table></div>"
                            );
                        }),
                ]),
        ]);
    }

    private function renderSubmitStatus(?SeoTechLog $lastAttempt, ?SeoTechLog $lastSuccess): string
    {
        if (! $lastAttempt) {
            return "<p class='text-sm text-gray-400 mt-1'>Sitemap ещё не отправлялся.</p>";
        }

        $status = $lastAttempt->details['status'] ?? null;

        $labels = [
            'submitted' => ['Успешно отправлен',   'text-green-600'],
            'failed'    => ['Ошибка отправки',      'text-red-500'],
            'pending'   => ['Ожидает выполнения',   'text-yellow-500'],
        ];

        [$label, $labelColor] = $labels[$status] ?? ['Неизвестно', 'text-gray-400'];

        $html = "<p class='text-sm {$labelColor} mt-1'>"
            . 'Последняя попытка: ' . $lastAttempt->created_at->diffForHumans()
            . " — {$label}</p>";

        if ($status === 'failed') {
            $httpCode  = $lastAttempt->details['http_code'] ?? null;
            $errMsg    = $lastAttempt->details['error'] ?? 'Неизвестная ошибка';
            $codeLabel = $httpCode
                ? "HTTP {$httpCode}" . $this->httpErrorDescription($httpCode)
                : '';
            $html .= "<p class='text-xs text-red-400 mt-1'>"
                . ($codeLabel ? "{$codeLabel}: " : '')
                . e($errMsg) . '</p>';
        }

        if ($lastSuccess && $status !== 'submitted') {
            $html .= "<p class='text-xs text-gray-400 mt-1'>Последний успех: "
                . $lastSuccess->created_at->diffForHumans() . '</p>';
        }

        return $html;
    }

    private function httpErrorDescription(?int $code): string
    {
        return match ($code) {
            400 => ' — неверный URL или параметр запроса',
            401 => ' — срок действия OAuth-токена истёк',
            403 => ' — недостаточно прав (проверьте OAuth scope webmasters)',
            404 => ' — сайт не подтверждён в GSC',
            429 => ' — превышен лимит запросов Google API',
            500, 502, 503 => ' — ошибка сервера Google',
            default => '',
        };
    }
}
