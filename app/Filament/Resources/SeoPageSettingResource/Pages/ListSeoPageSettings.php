<?php

namespace App\Filament\Resources\SeoPageSettingResource\Pages;

use App\Filament\Resources\SeoPageSettingResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;

class ListSeoPageSettings extends ListRecords
{
    protected static string $resource = SeoPageSettingResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
