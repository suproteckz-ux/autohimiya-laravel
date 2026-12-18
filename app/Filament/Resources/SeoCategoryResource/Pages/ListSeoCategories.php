<?php

namespace App\Filament\Resources\SeoCategoryResource\Pages;

use App\Filament\Resources\SeoCategoryResource;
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

class ListSeoCategories extends ListRecords
{
    protected static string $resource = SeoCategoryResource::class;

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
                        ->label('Охват категорий')
                        ->options([
                            'missing'    => "Без SEO ({$counts['missing']} категорий)",
                            'incomplete' => "Неполное SEO ({$counts['incomplete']} категорий)",
                            'all_active' => "Все активные ({$counts['all_active']} категорий)",
                        ])
                        ->default('missing')
                        ->required(),

                    Toggle::make('overwrite_published')
                        ->label('Включить категории с готовым SEO')
                        ->helperText('По умолчанию категории с заполненными meta_title/description/h1 пропускаются.')
                        ->default(false),

                    Placeholder::make('cost_note')
                        ->label('Оценка стоимости')
                        ->content(new HtmlString(
                            '<span class="text-sm text-gray-500">'
                            . 'gpt-4o-mini ≈ $0.001/категория · стоимость зависит от количества товаров в категории'
                            . '</span>'
                        )),
                ])
                ->modalHeading('Запустить массовую генерацию SEO категорий')
                ->modalDescription('Задания поставятся в очередь. Результаты сохраняются как черновики в seo_drafts.')
                ->modalSubmitActionLabel('Запустить')
                ->action(function (array $data) {
                    $scope              = $data['scope'] ?? 'missing';
                    $overwritePublished = (bool) ($data['overwrite_published'] ?? false);

                    $ids = $this->idsForScope($scope);

                    if ($ids->isEmpty()) {
                        Notification::make()->title('Нет категорий для генерации')->warning()->send();
                        return;
                    }

                    $scopeLabel = match($scope) {
                        'missing'    => 'Без SEO',
                        'incomplete' => 'Неполное SEO',
                        'all_active' => 'Все активные',
                        default      => $scope,
                    };

                    $estimatedCost = AiUsageLog::estimateCost('gpt-4o-mini', 800, 1200) * count($ids);

                    $batch = SeoGenerationBatch::create([
                        'type'               => 'category',
                        'status'             => 'running',
                        'total_items'        => count($ids),
                        'estimated_cost_usd' => $estimatedCost,
                        'filter_description' => $scopeLabel . ' · ' . count($ids) . ' категорий',
                        'started_by'         => auth()->user()?->email,
                        'started_at'         => now(),
                    ]);

                    $seoGen = app(SeoGenerationService::class);
                    $ok = 0; $fail = 0;
                    foreach ($ids as $id) {
                        try {
                            $seoGen->generateForCategory((int) $id, $overwritePublished);
                            $ok++;
                        } catch (\Throwable $e) {
                            $fail++;
                        }
                    }

                    $batch->update([
                        'status'          => $fail > 0 ? 'completed_with_errors' : 'completed',
                        'processed_items' => $ok,
                        'failed_items'    => $fail,
                        'completed_at'    => now(),
                    ]);

                    Notification::make()
                        ->title("Генерация завершена: {$ok} из " . ($ok + $fail) . ' категорий')
                        ->body("Охват: {$scopeLabel}. Задание #{$batch->id}. Результаты сохранены как черновики.")
                        ->color($fail > 0 ? 'warning' : 'success')
                        ->send();
                }),

            Action::make('publish_all_drafts')
                ->label('Опубликовать все черновики')
                ->icon('heroicon-o-globe-alt')
                ->color('success')
                ->requiresConfirmation()
                ->modalHeading('Опубликовать все готовые черновики категорий?')
                ->modalDescription('Черновики seo_drafts без блокирующих предупреждений будут применены к categories.meta_title/description/h1/seo_text_top.')
                ->action(function () {
                    $seoGen    = app(SeoGenerationService::class);
                    $published = 0;
                    $skipped   = 0;
                    $blocked   = 0;
                    $errors    = [];

                    $drafts = SeoDraft::where('entity_type', 'category')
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
                            $seoGen->publishCategoryDraft((int) $draft->entity_id, auth()->user()?->email ?? 'auto');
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
                'all_active' => $this->idsForScope('all_active')->count(),
            ];
        } catch (\Throwable) {
            return ['missing' => 0, 'incomplete' => 0, 'all_active' => 0];
        }
    }

    private function idsForScope(string $scope): \Illuminate\Support\Collection
    {
        return match($scope) {
            'missing' => DB::table('categories')
                ->where('is_active', 1)
                ->where(fn ($q) => $q->whereNull('meta_title')->orWhere('meta_title', ''))
                ->pluck('id'),

            'incomplete' => DB::table('categories')
                ->where('is_active', 1)
                ->where(fn ($q) =>
                    $q->whereNull('meta_title')->orWhere('meta_title', '')
                      ->orWhereNull('meta_description')->orWhere('meta_description', '')
                      ->orWhereNull('h1')->orWhere('h1', '')
                )
                ->pluck('id'),

            'all_active' => DB::table('categories')
                ->where('is_active', 1)
                ->pluck('id'),

            default => collect(),
        };
    }
}
