<?php

namespace App\Filament\Resources;

use App\Filament\Resources\SeoProductResource\Pages;
use App\Jobs\GenerateProductSeoJob;
use App\Models\Product;
use App\Models\SeoDraft;
use App\Models\SeoAiSetting;
use App\Models\SeoGenerationBatch;
use App\Models\AiUsageLog;
use App\Services\Seo\SeoGenerationService;
use Filament\Actions\Action as TableAction;
use Filament\Actions\BulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

class SeoProductResource extends Resource
{
    protected static ?string $model       = Product::class;
    protected static ?string $label       = 'SEO товара';
    protected static ?string $pluralLabel = 'SEO товаров';
    protected static ?string $slug        = 'seo-products';
    protected static ?int    $navigationSort = 2;

    public static function getNavigationIcon(): string|\BackedEnum|\Illuminate\Contracts\Support\Htmlable|null
    {
        return 'heroicon-o-magnifying-glass';
    }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return 'SEO и продвижение';
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->select([
                'products.id',
                'products.name',
                'products.slug',
                'products.product_status',
                'products.meta_title',
                'products.meta_description',
                'products.h1',
                'products.seo_text',
            ]);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([

            Section::make('Данные товара')
                ->schema([
                    TextInput::make('name')
                        ->label('Название товара')
                        ->disabled()
                        ->dehydrated(false),

                    TextInput::make('slug')
                        ->label('URL Slug')
                        ->disabled()
                        ->dehydrated(false),
                ])
                ->columns(2)
                ->collapsed(),

            // Live SEO (stored directly on products table)
            Section::make('SEO')
                ->description('Данные сохраняются непосредственно в таблице products. Пустые поля — используется автоматическое значение на основе названия товара.')
                ->schema([
                    TextInput::make('meta_title')
                        ->label('Meta Title')
                        ->maxLength(255)
                        ->helperText('Рекомендуется 50–70 символов.')
                        ->live(debounce: 600)
                        ->columnSpanFull(),

                    Textarea::make('meta_description')
                        ->label('Meta Description')
                        ->maxLength(500)
                        ->rows(3)
                        ->helperText('Рекомендуется 120–160 символов.')
                        ->live(debounce: 600)
                        ->columnSpanFull(),

                    TextInput::make('h1')
                        ->label('SEO H1')
                        ->maxLength(255)
                        ->helperText('Пусто — используется исходное название товара.')
                        ->columnSpanFull(),

                    Textarea::make('seo_text')
                        ->label('SEO текст')
                        ->rows(5)
                        ->maxLength(5000)
                        ->helperText('SEO текст для блока внизу страницы товара.')
                        ->columnSpanFull(),
                ])
                ->columns(1),

            // AI Draft (from seo_drafts table — read-only view)
            Section::make('AI Черновик')
                ->description('AI-черновик не затрагивает публичный сайт до нажатия «Опубликовать черновик».')
                ->schema([
                    Placeholder::make('ai_draft_info')
                        ->label('')
                        ->content(function ($record) {
                            if (!$record?->id) {
                                return new HtmlString('<span class="text-sm text-gray-400">Черновик отсутствует.</span>');
                            }

                            $draft = SeoDraft::forEntity('product', (string) $record->id)
                                ->orderByDesc('created_at')
                                ->first();

                            if (!$draft) {
                                return new HtmlString('<span class="text-sm text-gray-400">Черновик отсутствует. Нажмите «Сгенерировать SEO».</span>');
                            }

                            $status = match($draft->status) {
                                'published' => '<span class="text-green-600 dark:text-green-400 font-semibold">✓ Опубликован</span>',
                                'draft'     => '<span class="text-amber-600 dark:text-amber-400 font-semibold">⚠ Есть неопубликованный черновик</span>',
                                default     => '<span class="text-gray-500 dark:text-gray-400">' . e($draft->status) . '</span>',
                            };

                            $html = '<div class="mb-3">' . $status . '</div>';

                            $titleLen = mb_strlen($draft->meta_title ?? '');
                            $descLen  = mb_strlen($draft->meta_description ?? '');

                            $fields = [
                                ['Meta Title',       $draft->meta_title,       $titleLen . ' симв.' . ($titleLen > 70 ? ' ⚠' : '')],
                                ['Meta Description', $draft->meta_description, $descLen . ' симв.'  . ($descLen > 160 ? ' ⚠' : '')],
                                ['H1',               $draft->h1,               null],
                            ];

                            $html .= '<div class="space-y-3 text-sm">';
                            foreach ($fields as [$label, $value, $hint]) {
                                $html .= '<div>'
                                    . '<div class="text-gray-500 font-medium mb-0.5">' . e($label)
                                    . ($hint ? '<span class="ml-2 text-xs font-normal text-gray-400">' . e($hint) . '</span>' : '')
                                    . '</div>'
                                    . '<div class="text-gray-900 dark:text-gray-100 bg-gray-50 dark:bg-gray-800 rounded px-2 py-1 break-words">'
                                    . e($value ?? '—')
                                    . '</div></div>';
                            }

                            if ($draft->seo_text) {
                                $html .= '<div>'
                                    . '<div class="text-gray-500 font-medium mb-0.5">SEO текст <span class="text-xs font-normal text-gray-400">' . mb_strlen($draft->seo_text) . ' симв.</span></div>'
                                    . '<div class="text-gray-900 dark:text-gray-100 bg-gray-50 dark:bg-gray-800 rounded px-2 py-1 text-xs whitespace-pre-wrap max-h-40 overflow-y-auto">'
                                    . e($draft->seo_text)
                                    . '</div></div>';
                            }

                            $html .= '<div class="text-xs text-gray-400">'
                                . 'AI: ' . e($draft->ai_model ?? '—')
                                . ' · Создан: ' . e($draft->created_at?->format('d.m.Y H:i') ?? '—')
                                . '</div>';

                            $html .= '</div>';

                            if (!empty($draft->ai_warnings) && is_array($draft->ai_warnings)) {
                                $warnings = array_values(array_filter($draft->ai_warnings));
                                if ($warnings) {
                                    $html .= '<div class="mt-2 text-sm text-amber-700 dark:text-amber-400">'
                                        . '<strong>Предупреждения:</strong><ul class="list-disc ml-4 mt-1">';
                                    foreach (array_slice($warnings, 0, 5) as $w) {
                                        $html .= '<li>' . e((string) $w) . '</li>';
                                    }
                                    $html .= '</ul></div>';
                                }
                            }

                            return new HtmlString($html);
                        })
                        ->columnSpanFull(),
                ])
                ->columns(1)
                ->collapsed()
                ->collapsible(),

            // SERP preview
            Section::make('Превью в поисковике')
                ->schema([
                    Placeholder::make('serp_preview')
                        ->label('')
                        ->content(function ($record) {
                            if (!$record?->id) {
                                return new HtmlString('<span class="text-sm text-gray-400">Нет данных.</span>');
                            }

                            // Prefer unpublished draft values so the preview reflects what will be published
                            $draft = SeoDraft::forEntity('product', (string) $record->id)
                                ->where('status', 'draft')
                                ->orderByDesc('created_at')
                                ->first();

                            $isDraft = (bool) $draft;
                            $title   = $draft?->meta_title ?: ($record->meta_title ?: ($record->name ?? 'Название товара'));
                            $desc    = $draft?->meta_description ?: ($record->meta_description ?? '');
                            $slug    = $record->slug ?? 'product';
                            $url     = 'автохимия.kz/product/' . e($slug);

                            $titleTrunc = mb_strlen($title) > 70 ? mb_substr($title, 0, 67) . '…' : $title;
                            $descTrunc  = mb_strlen($desc)  > 160 ? mb_substr($desc, 0, 157) . '…' : $desc;

                            $badge = $isDraft
                                ? '<div class="mb-2 text-xs text-amber-600 dark:text-amber-400 font-medium">⚠ Черновик (не опубликован) — превью отражает значения черновика</div>'
                                : '';

                            return new HtmlString(
                                $badge
                                . '<div class="rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900 p-5 max-w-2xl font-sans">'
                                . '<div class="text-xs text-green-700 dark:text-green-500 mb-1 truncate">' . $url . '</div>'
                                . '<div class="text-blue-700 dark:text-blue-400 text-lg font-medium hover:underline cursor-default leading-snug">' . e($titleTrunc) . '</div>'
                                . ($descTrunc
                                    ? '<div class="text-gray-600 dark:text-gray-400 text-sm mt-1 leading-relaxed">' . e($descTrunc) . '</div>'
                                    : '<div class="text-gray-400 text-sm mt-1 italic">Meta description не задан</div>')
                                . '</div>'
                            );
                        })
                        ->columnSpanFull(),
                ])
                ->collapsible(),

            // AI context diagnostics
            Section::make('Данные для AI')
                ->description('Контекст, который передаётся AI при генерации SEO. Только для чтения.')
                ->schema([
                    Placeholder::make('ai_context_info')
                        ->label('')
                        ->content(function ($record) {
                            if (!$record?->id) {
                                return new HtmlString('<p class="text-sm text-gray-400">Нет данных.</p>');
                            }

                            $product = DB::table('products as p')
                                ->leftJoin('brands as b', 'b.id', '=', 'p.brand_id')
                                ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
                                ->where('p.id', $record->id)
                                ->select('p.id', 'p.name', 'p.slug', 'b.name as brand_name', 'c.name as category_name', 'c.slug as category_slug')
                                ->first();

                            try {
                                $aiModel = SeoAiSetting::current()->model;
                            } catch (\Throwable) {
                                $aiModel = 'mock';
                            }

                            $rows = [
                                ['Категория сайта', $product?->category_name ?? '—'],
                                ['Бренд',           $product?->brand_name ?? '—'],
                                ['Slug',            $product?->slug ?? '—'],
                                ['Модель AI',       $aiModel],
                            ];

                            $html = '<dl class="grid grid-cols-2 gap-x-6 gap-y-1 text-sm max-w-xl">';
                            foreach ($rows as [$label, $value]) {
                                $html .= '<dt class="text-gray-500">' . e($label) . '</dt>'
                                    . '<dd class="font-medium">' . e($value) . '</dd>';
                            }
                            return new HtmlString($html . '</dl>');
                        })
                        ->columnSpanFull(),
                ])
                ->collapsed()
                ->collapsible(),

            // Revision history
            Section::make('История изменений')
                ->schema([
                    Placeholder::make('revision_history')
                        ->label('')
                        ->content(function ($record) {
                            if (!$record?->id) {
                                return new HtmlString('<p class="text-sm text-gray-400">История пуста.</p>');
                            }

                            $revisions = DB::table('seo_revisions')
                                ->where('entity_type', 'product')
                                ->where('entity_id', (string) $record->id)
                                ->orderByDesc('created_at')
                                ->limit(20)
                                ->get(['field', 'old_value', 'new_value', 'source', 'changed_by', 'ai_model', 'created_at']);

                            if ($revisions->isEmpty()) {
                                return new HtmlString('<p class="text-sm text-gray-400">История пуста.</p>');
                            }

                            $fieldLabels  = ['meta_title' => 'Meta Title', 'meta_description' => 'Meta Desc.', 'h1' => 'H1', 'seo_text' => 'SEO текст'];
                            $sourceLabels = ['ai' => 'AI', 'manual' => 'Вручную', 'autopilot' => 'Автопилот', 'rollback' => 'Откат'];

                            $rows = '';
                            foreach ($revisions as $rev) {
                                $field  = $fieldLabels[$rev->field] ?? $rev->field;
                                $source = $sourceLabels[$rev->source] ?? $rev->source;
                                $who    = $rev->ai_model ?: $rev->changed_by ?: '—';
                                $date   = $rev->created_at ? substr($rev->created_at, 0, 16) : '';
                                $old    = mb_strlen((string) $rev->old_value) > 40
                                    ? mb_substr($rev->old_value, 0, 37) . '…' : ($rev->old_value ?: '—');
                                $new    = mb_strlen((string) $rev->new_value) > 40
                                    ? mb_substr($rev->new_value, 0, 37) . '…' : ($rev->new_value ?: '—');

                                $rows .= '<tr class="border-t border-gray-100 dark:border-gray-800">'
                                    . '<td class="py-1 pr-3 text-gray-500">' . e($date) . '</td>'
                                    . '<td class="py-1 pr-3">' . e($field) . '</td>'
                                    . '<td class="py-1 pr-3">' . e($source) . ' · ' . e($who) . '</td>'
                                    . '<td class="py-1 pr-3 text-red-500 line-through">' . e($old) . '</td>'
                                    . '<td class="py-1 text-green-600">' . e($new) . '</td>'
                                    . '</tr>';
                            }

                            return new HtmlString(
                                '<div class="overflow-x-auto">'
                                . '<table class="w-full text-xs"><thead><tr class="text-left text-gray-400">'
                                . '<th class="pb-1 pr-3">Время</th><th class="pb-1 pr-3">Поле</th>'
                                . '<th class="pb-1 pr-3">Источник</th><th class="pb-1 pr-3">Было</th><th class="pb-1">Стало</th>'
                                . '</tr></thead><tbody>' . $rows . '</tbody></table></div>'
                            );
                        })
                        ->columnSpanFull(),
                ])
                ->collapsed()
                ->collapsible(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->label('Товар')
                    ->searchable()
                    ->sortable()
                    ->tooltip(fn ($record) => $record->name)
                    ->limit(48)
                    ->description(fn ($record) => 'ID: ' . $record->id . ' · ' . ($record->slug ?? ''))
                    ->color(fn ($record) => in_array($record->product_status, \App\Support\ProductStatus::visibleValues()) ? null : 'gray'),

                Tables\Columns\IconColumn::make('has_title')
                    ->label('T')
                    ->getStateUsing(fn ($record) => !empty($record->meta_title))
                    ->boolean()
                    ->trueColor('success')->falseColor('gray')
                    ->trueIcon('heroicon-m-check')->falseIcon('heroicon-m-minus'),

                Tables\Columns\IconColumn::make('has_desc')
                    ->label('D')
                    ->getStateUsing(fn ($record) => !empty($record->meta_description))
                    ->boolean()
                    ->trueColor('success')->falseColor('gray')
                    ->trueIcon('heroicon-m-check')->falseIcon('heroicon-m-minus'),

                Tables\Columns\IconColumn::make('has_h1')
                    ->label('H1')
                    ->getStateUsing(fn ($record) => !empty($record->h1))
                    ->boolean()
                    ->trueColor('success')->falseColor('gray')
                    ->trueIcon('heroicon-m-check')->falseIcon('heroicon-m-minus'),

                Tables\Columns\IconColumn::make('has_seo_text')
                    ->label('SEO')
                    ->getStateUsing(fn ($record) => !empty($record->seo_text))
                    ->boolean()
                    ->trueColor('info')->falseColor('gray')
                    ->trueIcon('heroicon-m-document-text')->falseIcon('heroicon-m-minus'),

                Tables\Columns\BadgeColumn::make('seo_fill_status')
                    ->label('Заполнение')
                    ->getStateUsing(function ($record) {
                        $hasTitle = !empty($record->meta_title);
                        $hasDesc  = !empty($record->meta_description);
                        $hasH1    = !empty($record->h1);
                        if ($hasTitle && $hasDesc && $hasH1) return 'full';
                        if ($hasTitle || $hasDesc || $hasH1) return 'partial';
                        return 'empty';
                    })
                    ->colors([
                        'success' => 'full',
                        'warning' => 'partial',
                        'gray'    => 'empty',
                    ])
                    ->formatStateUsing(fn ($state) => match($state) {
                        'full'    => 'Полное',
                        'partial' => 'Частичное',
                        default   => 'Нет SEO',
                    }),

                Tables\Columns\TextColumn::make('meta_title')
                    ->label('Meta Title')
                    ->limit(55)
                    ->placeholder('авто')
                    ->tooltip(fn ($record) => $record->meta_title)
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('meta_description')
                    ->label('Meta Description')
                    ->limit(60)
                    ->placeholder('авто')
                    ->tooltip(fn ($record) => $record->meta_description)
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('h1')
                    ->label('H1')
                    ->limit(45)
                    ->placeholder('авто')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('name')
            ->paginationPageOptions([10, 25, 50, 100])
            ->defaultPaginationPageOption(25)
            ->filters([
                SelectFilter::make('product_status')
                    ->label('Статус')
                    ->options(array_combine(
                        \App\Support\ProductStatus::visibleValues(),
                        array_map(fn ($v) => ucfirst($v), \App\Support\ProductStatus::visibleValues())
                    )),

                SelectFilter::make('seo_filled')
                    ->label('SEO заполнено')
                    ->options([
                        'any'      => 'Все',
                        'complete' => 'Полностью',
                        'partial'  => 'Частично',
                        'missing'  => 'Нет SEO',
                    ])
                    ->query(function (Builder $query, array $data) {
                        return match($data['value'] ?? null) {
                            'complete' => $query
                                ->whereNotNull('meta_title')->where('meta_title', '!=', '')
                                ->whereNotNull('meta_description')->where('meta_description', '!=', '')
                                ->whereNotNull('h1')->where('h1', '!=', ''),
                            'partial'  => $query->where(fn ($q) =>
                                $q->where(fn ($x) => $x->whereNotNull('meta_title')->where('meta_title', '!=', ''))
                                  ->orWhere(fn ($x) => $x->whereNotNull('meta_description')->where('meta_description', '!=', ''))
                                  ->orWhere(fn ($x) => $x->whereNotNull('h1')->where('h1', '!=', ''))
                            ),
                            'missing'  => $query
                                ->whereNull('meta_title')->orWhere('meta_title', ''),
                            default    => $query,
                        };
                    }),

                SelectFilter::make('ai_draft')
                    ->label('AI черновик')
                    ->options(['yes' => 'Есть черновик', 'no' => 'Нет черновика'])
                    ->query(function (Builder $query, array $data) {
                        $val = $data['value'] ?? null;
                        if ($val === 'yes') {
                            return $query->whereExists(fn ($sub) =>
                                $sub->from('seo_drafts')
                                    ->whereColumn('entity_id', DB::raw('CAST(products.id AS CHAR)'))
                                    ->where('entity_type', 'product')
                                    ->where('status', 'draft')
                            );
                        }
                        if ($val === 'no') {
                            return $query->whereNotExists(fn ($sub) =>
                                $sub->from('seo_drafts')
                                    ->whereColumn('entity_id', DB::raw('CAST(products.id AS CHAR)'))
                                    ->where('entity_type', 'product')
                                    ->where('status', 'draft')
                            );
                        }
                        return $query;
                    }),
            ])
            ->actions([
                EditAction::make()->label('SEO'),
                TableAction::make('view_public')
                    ->label('Страница')
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->url(fn ($record) => $record->slug
                        ? rtrim(config('app.url', 'https://автохимия.kz'), '/') . '/product/' . $record->slug
                        : null
                    )
                    ->openUrlInNewTab()
                    ->visible(fn ($record) => !empty($record->slug)),
            ])
            ->bulkActions([
                BulkAction::make('generate_seo_bulk')
                    ->label('Сгенерировать SEO выбранных')
                    ->icon('heroicon-o-sparkles')
                    ->color('primary')
                    ->requiresConfirmation()
                    ->modalHeading('Запустить AI генерацию SEO?')
                    ->modalDescription('Для каждого выбранного товара будет поставлена задача в очередь. Результаты сохраняются в seo_drafts.')
                    ->action(function ($records) {
                        $count = 0;
                        foreach ($records as $record) {
                            GenerateProductSeoJob::dispatch($record->id, overwritePublished: false, source: 'manual');
                            $count++;
                        }
                        Notification::make()
                            ->title("Поставлено в очередь: {$count} товаров")
                            ->body('Результаты появятся в колонке «AI черновик» через несколько минут.')
                            ->success()->send();
                    }),

                BulkAction::make('publish_seo')
                    ->label('Опубликовать черновики выбранных')
                    ->icon('heroicon-o-globe-alt')
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('Опубликовать AI черновики?')
                    ->modalDescription('Черновики seo_drafts будут применены к products.meta_title/meta_description/h1. Только товары с готовым черновиком.')
                    ->action(function ($records) {
                        $seoGen    = app(SeoGenerationService::class);
                        $published = 0;
                        $skipped   = 0;
                        $blocked   = 0;
                        $errors    = [];
                        foreach ($records as $record) {
                            $draft = SeoDraft::forEntity('product', (string) $record->id)
                                ->where('status', 'draft')
                                ->first();
                            if (!$draft) { $skipped++; continue; }
                            if ($draft->has_blocking_warnings) { $blocked++; continue; }
                            try {
                                $seoGen->publishProductDraft($record->id, auth()->user()?->email);
                                $published++;
                            } catch (\Throwable $e) {
                                $errors[] = $record->id . ': ' . $e->getMessage();
                            }
                        }
                        $body = "Опубликовано: {$published}";
                        if ($blocked) $body .= " · Заблокировано (противоречия): {$blocked}";
                        if ($skipped) $body .= " · Нет черновика: {$skipped}";
                        if ($errors)  $body .= ' · Ошибки: ' . implode(', ', array_slice($errors, 0, 3));
                        Notification::make()
                            ->title($errors ? 'Публикация завершена с ошибками' : 'Публикация выполнена')
                            ->body($body)
                            ->color($errors ? 'warning' : 'success')
                            ->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSeoProducts::route('/'),
            'edit'  => Pages\EditSeoProduct::route('/{record}/edit'),
        ];
    }
}
