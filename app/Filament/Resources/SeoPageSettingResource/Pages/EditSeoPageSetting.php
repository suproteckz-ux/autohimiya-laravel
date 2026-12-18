<?php

namespace App\Filament\Resources\SeoPageSettingResource\Pages;

use App\Filament\Resources\SeoPageSettingResource;
use App\Services\Seo\SeoGenerationService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Enums\Width;

class EditSeoPageSetting extends EditRecord
{
    protected static string $resource = SeoPageSettingResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('publish_draft')
                ->label('Опубликовать черновик SEO')
                ->icon('heroicon-o-cloud-arrow-up')
                ->color('success')
                ->requiresConfirmation()
                ->modalHeading('Опубликовать черновик SEO страницы?')
                ->modalDescription('Черновик из seo_drafts заменит текущее SEO на сайте.')
                ->action(function () {
                    try {
                        $service = app(SeoGenerationService::class);
                        $service->publishPageDraft($this->record->page_key);
                        $this->record = $this->record->fresh() ?? $this->record;
                        $this->fillForm();
                        Notification::make()->title('SEO страницы опубликовано')->success()->send();
                    } catch (\Throwable $e) {
                        Notification::make()->title('Ошибка публикации')->body($e->getMessage())->danger()->send();
                    }
                })
                ->visible(function () {
                    // Show if there is a pending draft in seo_drafts or legacy draft_meta_title
                    if (!empty($this->record->draft_meta_title)) return true;
                    return \App\Models\SeoDraft::forEntity('page', $this->record->page_key)
                        ->where('status', 'draft')
                        ->exists();
                }),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
