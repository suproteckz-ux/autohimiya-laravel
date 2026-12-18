<?php

namespace App\Filament\Resources\SeoCategoryResource\Pages;

use App\Filament\Resources\SeoCategoryResource;
use App\Models\SeoDraft;
use App\Models\SeoRevision;
use App\Services\Seo\SeoGenerationService;
use Filament\Actions\Action;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\DB;

class EditSeoCategory extends EditRecord
{
    protected static string $resource = SeoCategoryResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('generate_ai')
                ->label('Сгенерировать SEO')
                ->icon('heroicon-o-sparkles')
                ->color('primary')
                ->requiresConfirmation()
                ->modalHeading('Сгенерировать SEO категории через AI?')
                ->modalDescription('Результат будет сохранён как черновик в seo_drafts. Текущие опубликованные данные не изменятся.')
                ->action(fn (SeoGenerationService $seoGen) => $this->handleGenerate($seoGen, false))
                ->visible(fn () => !SeoDraft::forEntity('category', (string) $this->record->id)->exists()),

            Action::make('regenerate_ai')
                ->label('Перегенерировать')
                ->icon('heroicon-o-arrow-path')
                ->color('warning')
                ->requiresConfirmation()
                ->modalHeading('Перегенерировать SEO категории?')
                ->modalDescription('Существующий черновик будет заменён новым. Статус сбросится до "Черновик".')
                ->action(fn (SeoGenerationService $seoGen) => $this->handleGenerate($seoGen, true))
                ->visible(fn () => SeoDraft::forEntity('category', (string) $this->record->id)->exists()),

            Action::make('publish')
                ->label('Опубликовать черновик')
                ->icon('heroicon-o-globe-alt')
                ->color('success')
                ->requiresConfirmation()
                ->modalHeading(function () {
                    $draft = SeoDraft::forEntity('category', (string) $this->record->id)
                        ->where('status', 'draft')->first();
                    return $draft?->has_blocking_warnings
                        ? 'Публикация с блокирующими предупреждениями'
                        : 'Опубликовать черновик SEO категории?';
                })
                ->modalDescription(function () {
                    $draft = SeoDraft::forEntity('category', (string) $this->record->id)
                        ->where('status', 'draft')->first();
                    return $draft?->has_blocking_warnings
                        ? 'AI обнаружил противоречия. Подтвердите публикацию явно.'
                        : 'SEO данные из черновика будут применены к категории. Действие записывается в историю.';
                })
                ->form(function () {
                    $draft = SeoDraft::forEntity('category', (string) $this->record->id)
                        ->where('status', 'draft')->first();
                    if (!$draft?->has_blocking_warnings) return [];
                    return [
                        Toggle::make('confirmed')
                            ->label('Я проверил(а) данные и подтверждаю публикацию несмотря на обнаруженные противоречия')
                            ->required()->accepted()
                            ->validationMessages(['accepted' => 'Необходимо подтвердить публикацию.']),
                    ];
                })
                ->action(function (array $data, SeoGenerationService $seoGen) {
                    $draft = SeoDraft::forEntity('category', (string) $this->record->id)
                        ->where('status', 'draft')->first();
                    if (!$draft) {
                        Notification::make()->title('Нет черновика для публикации')->warning()->send();
                        return;
                    }
                    if ($draft->has_blocking_warnings && empty($data['confirmed'])) {
                        Notification::make()->title('Требуется подтверждение')->warning()->send();
                        return;
                    }
                    try {
                        $seoGen->publishCategoryDraft($this->record->id, auth()->user()?->email);
                        Notification::make()->title('SEO категории опубликовано')->success()->send();
                        $this->redirect($this->getResource()::getUrl('edit', ['record' => $this->record->id]));
                    } catch (\Throwable $e) {
                        Notification::make()->title('Ошибка публикации')->body($e->getMessage())->danger()->send();
                    }
                })
                ->visible(fn () => SeoDraft::forEntity('category', (string) $this->record->id)
                    ->where('status', 'draft')->exists()),

            Action::make('view_public')
                ->label('Открыть страницу')
                ->icon('heroicon-o-arrow-top-right-on-square')
                ->url(function () {
                    $base = rtrim(config('app.url', 'https://автохимия.kz'), '/');
                    return $base . '/category/' . $this->record->slug;
                })
                ->openUrlInNewTab()
                ->visible(fn () => !empty($this->record->slug)),

            Action::make('rollback')
                ->label('Восстановить последнюю публикацию')
                ->icon('heroicon-o-arrow-uturn-left')
                ->color('gray')
                ->requiresConfirmation()
                ->modalHeading('Восстановить последнюю публикацию?')
                ->modalDescription('SEO вернётся к значениям на момент последней публикации. Прямое восстановление в categories.')
                ->action(function () {
                    $entityId = (string) $this->record->id;
                    $restored = [];

                    foreach (['meta_title', 'meta_description', 'h1', 'seo_text_top'] as $field) {
                        $val = DB::table('seo_revisions')
                            ->where('entity_type', 'category')
                            ->where('entity_id', $entityId)
                            ->where('field', $field)
                            ->where('status', 'published')
                            ->orderByDesc('created_at')
                            ->value('new_value');
                        if ($val !== null) $restored[$field] = $val;
                    }

                    if (empty($restored)) {
                        Notification::make()
                            ->title('Нет данных для восстановления')
                            ->body('SEO для этой категории ещё ни разу не публиковалось.')
                            ->warning()->send();
                        return;
                    }

                    DB::transaction(function () use ($restored, $entityId) {
                        $category = $this->record->fresh();

                        $oldValues = [];
                        foreach ($restored as $field => $value) {
                            $oldValues[$field] = $category->$field;
                        }

                        $category->update($restored);

                        foreach ($restored as $field => $value) {
                            SeoRevision::record(
                                entityType: 'category',
                                entityId:   $entityId,
                                field:      $field,
                                oldValue:   $oldValues[$field],
                                newValue:   $value,
                                source:     'rollback',
                                changedBy:  auth()->user()?->email,
                                status:     'published',
                            );
                        }
                    });

                    Notification::make()
                        ->title('Восстановлено из публикации')
                        ->body('Значения восстановлены. Проверьте SEO.')
                        ->success()->send();

                    $this->redirect($this->getResource()::getUrl('edit', ['record' => $this->record->id]));
                })
                ->visible(fn () => DB::table('seo_revisions')
                    ->where('entity_type', 'category')
                    ->where('entity_id', (string) $this->record->id)
                    ->where('status', 'published')
                    ->exists()
                ),
        ];
    }

    protected function handleGenerate(SeoGenerationService $seoGen, bool $overwrite): void
    {
        try {
            $seoGen->generateForCategory($this->record->id, $overwrite);
            Notification::make()
                ->title('SEO категории сгенерировано')
                ->body('Черновик сохранён в seo_drafts. Проверьте секцию «AI Черновик» и опубликуйте.')
                ->success()->send();
            $this->redirect($this->getResource()::getUrl('edit', ['record' => $this->record->id]));
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Ошибка генерации')
                ->body($e->getMessage())
                ->danger()->send();
        }
    }

    protected function afterSave(): void
    {
        $record   = $this->record->fresh();
        $entityId = (string) $record->id;

        foreach (['meta_title', 'meta_description', 'h1', 'seo_text_top'] as $field) {
            if ($record->wasChanged($field)) {
                SeoRevision::record(
                    entityType: 'category',
                    entityId:   $entityId,
                    field:      $field,
                    oldValue:   $record->getOriginal($field),
                    newValue:   $record->$field,
                    source:     'manual',
                    changedBy:  auth()->user()?->email,
                );
            }
        }
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('edit', ['record' => $this->getRecord()]);
    }
}
