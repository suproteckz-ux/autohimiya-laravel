<?php

namespace App\Filament\Resources\SeoProductResource\Pages;

use App\Filament\Resources\SeoProductResource;
use App\Jobs\GenerateProductSeoJob;
use App\Models\AiUsageLog;
use App\Models\SeoDraft;
use App\Models\SeoGenerationBatch;
use App\Services\Seo\SeoGenerationService;
use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

class ListSeoProducts extends ListRecords
{
    protected static string $resource = SeoProductResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

    protected function getHeaderActions(): array
    {
        $counts = $this->scopeCounts();

        return [
            Action::make('mass_generate')
                ->label('Массовая генерация')
                ->icon('heroicon-o-sparkles')
                ->color('primary')
                ->form([
                    Select::make('scope')
                        ->label('Категория товаров')
                        ->options([
                            'missing'    => "Без SEO ({$counts['missing']} товаров)",
                            'incomplete' => "Неполное SEO ({$counts['incomplete']} товаров)",
                            'ai_draft'   => "AI-черновики — повтор ({$counts['ai_draft']} товаров)",
                            'all_active' => "Все активные ({$counts['all_active']} товаров)",
                        ])
                        ->default('missing')
                        ->required(),

                    Toggle::make('overwrite_published')
                        ->label('Включить товары с готовым SEO')
                        ->helperText('По умолчанию товары с заполненными meta_title/description/h1 пропускаются.')
                        ->default(false),

                    Placeholder::make('cost_note')
                        ->label('Оценка стоимости')
                        ->content(new HtmlString(
                            '<span class="text-sm text-gray-500">'
                            . 'gpt-4o-mini ≈ $0.00075/товар · итоговая стоимость зависит от размера данных товара'
                            . '</span>'
                        )),
                ])
                ->modalHeading('Запустить массовую генерацию SEO')
                ->modalDescription('Задания поставятся в очередь. Результаты сохраняются как черновики в seo_drafts.')
                ->modalSubmitActionLabel('Запустить')
                ->action(function (array $data) {
                    $scope              = $data['scope'] ?? 'missing';
                    $overwritePublished = (bool) ($data['overwrite_published'] ?? false);

                    $ids = $this->idsForScope($scope);

                    if ($ids->isEmpty()) {
                        Notification::make()->title('Нет товаров для генерации')->warning()->send();
                        return;
                    }

                    $scopeLabel = match($scope) {
                        'missing'    => 'Без SEO',
                        'incomplete' => 'Неполное SEO',
                        'ai_draft'   => 'AI-черновики',
                        'all_active' => 'Все активные',
                        default      => $scope,
                    };

                    $estimatedCost = AiUsageLog::estimateCost('gpt-4o-mini', 600, 1200) * count($ids);

                    $batch = SeoGenerationBatch::create([
                        'type'               => 'product',
                        'status'             => 'running',
                        'total_items'        => count($ids),
                        'estimated_cost_usd' => $estimatedCost,
                        'filter_description' => $scopeLabel . ' · ' . count($ids) . ' товаров',
                        'started_by'         => auth()->user()?->email,
                        'started_at'         => now(),
                    ]);

                    foreach ($ids as $id) {
                        GenerateProductSeoJob::dispatch((int) $id, $overwritePublished, $batch->id);
                    }

                    $autoPublish = false;
                    try {
                        $autoPublish = (bool) \App\Models\SeoAiSetting::current()->auto_publish_on_success;
                    } catch (\Throwable) {}
                    $modeNote = $autoPublish ? ' Автопубликация включена.' : ' Результаты сохраняются как черновики в seo_drafts.';

                    Notification::make()
                        ->title('Генерация запущена: ' . count($ids) . ' товаров')
                        ->body("Охват: {$scopeLabel}. Задание #{$batch->id}.{$modeNote}")
                        ->success()->send();
                }),

            Action::make('publish_all_drafts')
                ->label('Опубликовать все черновики')
                ->icon('heroicon-o-globe-alt')
                ->color('success')
                ->requiresConfirmation()
                ->modalHeading('Опубликовать все готовые черновики?')
                ->modalDescription('Черновики seo_drafts без блокирующих предупреждений будут применены к products.meta_title/description/h1.')
                ->action(function () {
                    $seoGen    = app(SeoGenerationService::class);
                    $published = 0;
                    $skipped   = 0;
                    $blocked   = 0;
                    $errors    = [];

                    $drafts = SeoDraft::where('entity_type', 'product')
                        ->where('status', 'draft')
                        ->get(['id', 'entity_id', 'has_blocking_warnings', 'meta_title', 'meta_description', 'h1']);

                    foreach ($drafts as $draft) {
                        if (!$draft->meta_title && !$draft->meta_description && !$draft->h1) {
                            $skipped++;
                            continue;
                        }
                        if ($draft->has_blocking_warnings) {
                            $blocked++;
                            continue;
                        }
                        try {
                            $seoGen->publishProductDraft((int) $draft->entity_id, auth()->user()?->email ?? 'auto');
                            $published++;
                        } catch (\Throwable $e) {
                            $errors[] = $draft->entity_id;
                        }
                    }

                    $body = "Опубликовано: {$published}.";
                    if ($blocked) $body .= " Исключено (противоречия): {$blocked}.";
                    if ($skipped) $body .= " Пропущено (нет данных): {$skipped}.";
                    if ($errors)  $body .= ' Ошибки: ' . implode(', ', array_slice($errors, 0, 5));

                    Notification::make()
                        ->title($errors ? 'Публикация завершена с ошибками' : 'Массовая публикация выполнена')
                        ->body($body)
                        ->color($errors ? 'warning' : 'success')
                        ->send();
                }),
        ];
    }

    // ─── Scope helpers ────────────────────────────────────────────────

    private function scopeCounts(): array
    {
        try {
            return [
                'missing'    => $this->idsForScope('missing')->count(),
                'incomplete' => $this->idsForScope('incomplete')->count(),
                'ai_draft'   => $this->idsForScope('ai_draft')->count(),
                'all_active' => $this->idsForScope('all_active')->count(),
            ];
        } catch (\Throwable) {
            return ['missing' => 0, 'incomplete' => 0, 'ai_draft' => 0, 'all_active' => 0];
        }
    }

    private function idsForScope(string $scope): \Illuminate\Support\Collection
    {
        return match($scope) {
            // No meta_title at all
            'missing' => DB::table('products')
                ->where('is_active', 1)
                ->where(fn ($q) => $q->whereNull('meta_title')->orWhere('meta_title', ''))
                ->pluck('id'),

            // Has some SEO but not all three fields
            'incomplete' => DB::table('products')
                ->where('is_active', 1)
                ->where(fn ($q) =>
                    $q->whereNull('meta_title')->orWhere('meta_title', '')
                      ->orWhereNull('meta_description')->orWhere('meta_description', '')
                      ->orWhereNull('h1')->orWhere('h1', '')
                )
                ->pluck('id'),

            // Has an existing AI draft (status=draft in seo_drafts)
            'ai_draft' => DB::table('products')
                ->where('is_active', 1)
                ->whereExists(fn ($sub) =>
                    $sub->from('seo_drafts')
                        ->whereColumn('entity_id', DB::raw('CAST(products.id AS CHAR)'))
                        ->where('entity_type', 'product')
                        ->where('status', 'draft')
                )
                ->pluck('id'),

            'all_active' => DB::table('products')
                ->where('is_active', 1)
                ->pluck('id'),

            default => collect(),
        };
    }
}
