<?php

namespace App\Filament\Resources\SeoGenerationBatchResource\Pages;

use App\Filament\Resources\SeoGenerationBatchResource;
use App\Jobs\GenerateCategorySeoJob;
use App\Jobs\GenerateProductSeoJob;
use App\Models\AiUsageLog;
use App\Models\SeoGenerationBatch;
use App\Services\Seo\SeoQualityValidator;
use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

class ListSeoGenerationBatches extends ListRecords
{
    protected static string $resource = SeoGenerationBatchResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('new_batch')
                ->label('Новое задание')
                ->icon('heroicon-o-plus-circle')
                ->color('primary')
                ->modalHeading('Создать задание массовой генерации SEO')
                ->modalWidth('2xl')
                ->form([
                    Radio::make('type')
                        ->label('Тип объектов')
                        ->options([
                            'product'  => 'Товары',
                            'category' => 'Категории',
                        ])
                        ->default('product')
                        ->required()
                        ->live(),

                    Radio::make('filter_mode')
                        ->label('Охват')
                        ->options([
                            'no_seo'      => 'Только без SEO (meta_title пустой)',
                            'partial'     => 'Частично заполненное SEO (нет title, desc или h1)',
                            'low_quality' => 'Низкое качество (есть блокирующие ошибки в SEO)',
                            'all_active'  => 'Все активные',
                            'by_category' => 'Товары выбранной категории (только для товаров)',
                        ])
                        ->default('no_seo')
                        ->required()
                        ->live(),

                    Select::make('category_id')
                        ->label('Категория')
                        ->options(fn () => DB::table('categories')
                            ->where('is_active', 1)
                            ->orderBy('name')
                            ->pluck('name', 'id')
                            ->toArray()
                        )
                        ->searchable()
                        ->visible(fn ($get) => $get('type') === 'product' && $get('filter_mode') === 'by_category')
                        ->required(fn ($get) => $get('type') === 'product' && $get('filter_mode') === 'by_category'),

                    Toggle::make('overwrite_published')
                        ->label('Перезаписать уже опубликованное SEO')
                        ->helperText('По умолчанию — пропускаем товары/категории с полным опубликованным SEO.')
                        ->default(false),

                    Toggle::make('pilot_mode')
                        ->label('Пилотный режим (10 товаров / 5 категорий)')
                        ->helperText('Задание обработает первую партию и встанет на паузу для проверки качества.')
                        ->default(true),

                    Placeholder::make('estimate')
                        ->label('Оценка')
                        ->content(function ($get) {
                            $type       = $get('type') ?? 'product';
                            $filterMode = $get('filter_mode') ?? 'no_seo';
                            $catId      = $get('category_id');

                            try {
                                $count = $this->countCandidates($type, $filterMode, $catId, (bool) $get('overwrite_published'));
                                $costPer = 0.001; // ~$0.001 per item with gpt-4o-mini
                                $estCost = number_format($count * $costPer, 3);
                                $label   = $type === 'product' ? 'товаров' : 'категорий';

                                $model = 'gpt-4o-mini';
                                try {
                                    $model = \App\Models\SeoAiSetting::current()->model;
                                } catch (\Throwable) {}

                                return new HtmlString(
                                    "<div class='text-sm'>"
                                    . "<b>{$count}</b> {$label} будет обработано. "
                                    . "Ориентировочная стоимость: <b>\${$estCost}</b> (модель: {$model}, ~\$0.001/объект).<br>"
                                    . "<span class='text-gray-500 text-xs'>Фактические расходы зависят от длины промптов и ответов AI.</span>"
                                    . "</div>"
                                );
                            } catch (\Throwable $e) {
                                return new HtmlString('<span class="text-red-500 text-sm">Ошибка расчёта: ' . e($e->getMessage()) . '</span>');
                            }
                        })
                        ->live()
                        ->columnSpanFull(),
                ])
                ->action(function (array $data) {
                    $type       = $data['type'];
                    $filterMode = $data['filter_mode'];
                    $catId      = $data['category_id'] ?? null;
                    $overwrite  = (bool) ($data['overwrite_published'] ?? false);
                    $pilot      = (bool) ($data['pilot_mode'] ?? true);

                    $ids   = $this->getItemIds($type, $filterMode, $catId, $overwrite);
                    $count = count($ids);

                    if ($count === 0) {
                        Notification::make()
                            ->title('Нет объектов для обработки')
                            ->body('По выбранным критериям не найдено товаров/категорий.')
                            ->warning()->send();
                        return;
                    }

                    $filterDesc = $this->buildFilterDescription($type, $filterMode, $catId);

                    $batch = SeoGenerationBatch::create([
                        'type'                => $type,
                        'status'              => 'running',
                        'total_items'         => $count,
                        'pilot_limit'         => $pilot ? ($type === 'category' ? 5 : 10) : null,
                        'success_count'       => 0,
                        'error_count'         => 0,
                        'skipped_count'       => 0,
                        'estimated_cost_usd'  => round($count * 0.001, 4),
                        'actual_cost_usd'     => 0,
                        'filter_description'  => $filterDesc,
                        'started_by'          => auth()->user()?->email,
                        'started_at'          => now(),
                    ]);

                    if ($type === 'product') {
                        foreach ($ids as $id) {
                            GenerateProductSeoJob::dispatch((int) $id, $overwrite, $batch->id, 'manual');
                        }
                    } else {
                        foreach ($ids as $id) {
                            GenerateCategorySeoJob::dispatch((int) $id, $overwrite, $batch->id);
                        }
                    }

                    Notification::make()
                        ->title("Задание создано: {$count} объектов в очереди")
                        ->body($pilot ? 'Пилотный режим: пауза после первой партии.' : 'Обработка запущена.')
                        ->success()->send();
                }),
        ];
    }

    private function countCandidates(string $type, string $filterMode, ?int $catId, bool $overwrite): int
    {
        return count($this->getItemIds($type, $filterMode, $catId, $overwrite));
    }

    private function getItemIds(string $type, string $filterMode, ?int $catId, bool $overwrite): array
    {
        if ($filterMode === 'low_quality') {
            return $this->getLowQualityIds($type, $overwrite);
        }

        if ($type === 'category') {
            $q = DB::table('categories')->where('is_active', 1);
            if ($filterMode === 'no_seo') {
                $q->where(fn ($x) => $x->whereNull('meta_title')->orWhere('meta_title', ''));
            } elseif ($filterMode === 'partial') {
                $q->where(fn ($x) =>
                    $x->whereNull('meta_title')->orWhere('meta_title', '')
                      ->orWhereNull('meta_description')->orWhere('meta_description', '')
                      ->orWhereNull('h1')->orWhere('h1', '')
                );
            }
            if (!$overwrite) {
                $q->whereNotExists(fn ($sub) =>
                    $sub->from('seo_drafts')
                        ->whereColumn('entity_id', DB::raw('CAST(categories.id AS CHAR)'))
                        ->where('entity_type', 'category')
                        ->where('status', 'published')
                );
            }
            return $q->pluck('id')->map(fn ($id) => (int) $id)->toArray();
        }

        // products
        $q = DB::table('products')->where('is_active', 1);

        if ($filterMode === 'no_seo') {
            $q->where(fn ($x) => $x->whereNull('meta_title')->orWhere('meta_title', ''));
        } elseif ($filterMode === 'partial') {
            $q->where(fn ($x) =>
                $x->whereNull('meta_title')->orWhere('meta_title', '')
                  ->orWhereNull('meta_description')->orWhere('meta_description', '')
                  ->orWhereNull('h1')->orWhere('h1', '')
            );
        }

        if ($filterMode === 'by_category' && $catId) {
            $q->where('category_id', $catId);
        }

        if (!$overwrite) {
            $q->whereNotExists(fn ($sub) =>
                $sub->from('seo_drafts')
                    ->whereColumn('entity_id', DB::raw('CAST(products.id AS CHAR)'))
                    ->where('entity_type', 'product')
                    ->where('status', 'published')
            );
        }

        return $q->pluck('id')->map(fn ($id) => (int) $id)->toArray();
    }

    /**
     * Find items whose live SEO fields (in products/categories table) have blocking
     * validation errors — formally non-empty but qualitatively broken.
     * Excludes items already covered by partial/no_seo modes (empty fields).
     */
    private function getLowQualityIds(string $type, bool $overwrite): array
    {
        $validator = new SeoQualityValidator();
        $table     = $type === 'category' ? 'categories' : 'products';
        $entity    = $type;

        // Only check items with ALL three fields non-empty (empty items belong to no_seo/partial)
        $rows = DB::table($table)
            ->where('is_active', 1)
            ->whereNotNull('meta_title')->where('meta_title', '!=', '')
            ->whereNotNull('meta_description')->where('meta_description', '!=', '')
            ->whereNotNull('h1')->where('h1', '!=', '')
            ->select('id', 'meta_title', 'meta_description', 'h1')
            ->get();

        $ids = [];
        foreach ($rows as $row) {
            $result = $validator->validate([
                'meta_title'       => $row->meta_title,
                'meta_description' => $row->meta_description,
                'h1'               => $row->h1,
            ], $entity);
            if (!empty($result['errors'])) {
                $ids[] = (int) $row->id;
            }
        }

        if (!$overwrite && !empty($ids)) {
            // Exclude items that already have a published complete draft
            $published = DB::table('seo_drafts')
                ->where('entity_type', $entity)
                ->where('status', 'published')
                ->whereIn('entity_id', array_map('strval', $ids))
                ->pluck('entity_id')
                ->map(fn ($v) => (int) $v)
                ->toArray();
            $ids = array_values(array_diff($ids, $published));
        }

        return $ids;
    }

    private function buildFilterDescription(string $type, string $filterMode, ?int $catId): string
    {
        $typeLabel = $type === 'product' ? 'Товары' : 'Категории';
        $modeLabel = match ($filterMode) {
            'no_seo'      => 'без SEO',
            'partial'     => 'с частичным SEO',
            'low_quality' => 'с блокирующими ошибками SEO (низкое качество)',
            'by_category' => 'категория #' . $catId,
            'all_active'  => 'все активные',
            default       => $filterMode,
        };
        return "{$typeLabel}: {$modeLabel}";
    }
}
