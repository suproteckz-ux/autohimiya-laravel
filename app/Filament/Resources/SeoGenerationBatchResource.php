<?php

namespace App\Filament\Resources;

use App\Filament\Resources\SeoGenerationBatchResource\Pages;
use App\Models\SeoDraft;
use App\Models\SeoGenerationBatch;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class SeoGenerationBatchResource extends Resource
{
    protected static ?string $model       = SeoGenerationBatch::class;
    protected static ?string $label       = 'Задание генерации';
    protected static ?string $pluralLabel = 'Задания генерации';
    protected static ?string $slug        = 'seo-batches';
    protected static ?int    $navigationSort = 5;

    public static function getNavigationIcon(): string|\BackedEnum|\Illuminate\Contracts\Support\Htmlable|null
    {
        return 'heroicon-o-queue-list';
    }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return 'SEO и продвижение';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\BadgeColumn::make('status')
                    ->label('Статус')
                    ->formatStateUsing(fn ($state) => match($state) {
                        'pending'   => 'Ожидание',
                        'running'   => 'Выполняется',
                        'paused'    => 'Пауза (пилот)',
                        'completed' => 'Завершено',
                        'failed'    => 'Ошибка',
                        'cancelled' => 'Отменено',
                        default     => $state,
                    })
                    ->colors([
                        'info'    => 'pending',
                        'warning' => ['running', 'paused'],
                        'success' => 'completed',
                        'danger'  => ['failed', 'cancelled'],
                    ]),

                Tables\Columns\TextColumn::make('error_message')
                    ->label('Причина ошибки')
                    ->limit(100)
                    ->placeholder('—')
                    ->color('danger')
                    ->wrap(),

                Tables\Columns\TextColumn::make('type')
                    ->label('Тип')
                    ->formatStateUsing(fn ($state) => match($state) {
                        'product'  => 'Товары',
                        'category' => 'Категории',
                        'page'     => 'Страницы',
                        default    => $state,
                    }),

                Tables\Columns\TextColumn::make('filter_description')
                    ->label('Охват')
                    ->limit(50)
                    ->placeholder('—'),

                Tables\Columns\TextColumn::make('progress')
                    ->label('Прогресс')
                    ->getStateUsing(function ($record) {
                        $done = $record->success_count + $record->error_count + $record->skipped_count;
                        $pct  = $record->total_items > 0
                            ? (int) round($done / $record->total_items * 100)
                            : 0;
                        $pilot = $record->pilot_limit ? " / пилот {$record->pilot_limit}" : '';
                        return "{$done}/{$record->total_items} ({$pct}%){$pilot}";
                    }),

                Tables\Columns\TextColumn::make('success_count')
                    ->label('✓ Ок')
                    ->sortable(),

                Tables\Columns\TextColumn::make('error_count')
                    ->label('✗ Ошибок')
                    ->color(fn ($state) => $state > 0 ? 'danger' : null)
                    ->sortable(),

                Tables\Columns\TextColumn::make('skipped_count')
                    ->label('→ Пропущено')
                    ->sortable(),

                Tables\Columns\TextColumn::make('actual_cost_usd')
                    ->label('Расход $')
                    ->getStateUsing(function ($record) {
                        $cost = (float) $record->actual_cost_usd;
                        if ($record->status === 'completed' && $cost === 0.0 && $record->success_count > 0) {
                            return 'Недоступно';
                        }
                        return '$' . number_format($cost, 4);
                    })
                    ->sortable(),

                Tables\Columns\TextColumn::make('started_by')
                    ->label('Запустил')
                    ->limit(25)
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('started_at')
                    ->label('Запущено')
                    ->dateTime('d.m.y H:i')
                    ->placeholder('—')
                    ->sortable(),

                Tables\Columns\TextColumn::make('completed_at')
                    ->label('Завершено')
                    ->dateTime('d.m.y H:i')
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('id', 'desc')
            ->actions([
                Action::make('set_pilot')
                    ->label(fn ($record) => $record->type === 'category' ? 'Пилот: 5 кат.' : 'Пилот: 10 тов.')
                    ->icon('heroicon-o-beaker')
                    ->color('info')
                    ->requiresConfirmation()
                    ->modalHeading(fn ($record) => $record->type === 'category'
                        ? 'Включить пилотный режим (5 категорий)?'
                        : 'Включить пилотный режим (10 товаров)?'
                    )
                    ->modalDescription(fn ($record) => $record->type === 'category'
                        ? 'Задание обработает 5 категорий и автоматически встанет на паузу для проверки качества.'
                        : 'Задание обработает 10 товаров и автоматически встанет на паузу для проверки качества.'
                    )
                    ->visible(fn ($record) => in_array($record->status, ['pending', 'running']) && !$record->pilot_limit)
                    ->action(fn ($record) => $record->update([
                        'pilot_limit' => $record->type === 'category' ? 5 : 10,
                        'status'      => 'running',
                    ])),

                Action::make('resume')
                    ->label('Возобновить')
                    ->icon('heroicon-o-play')
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('Возобновить обработку?')
                    ->modalDescription('Пилотный лимит будет снят. Задание продолжит обработку оставшихся товаров.')
                    ->visible(fn ($record) => $record->status === 'paused')
                    ->action(fn ($record) => $record->update(['status' => 'running', 'pilot_limit' => null])),

                Action::make('cancel')
                    ->label('Отменить')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn ($record) => in_array($record->status, ['pending', 'running', 'paused']))
                    ->action(fn ($record) => $record->update(['status' => 'cancelled', 'completed_at' => now()])),

                Action::make('publish_batch_drafts')
                    ->label('Опубликовать черновики')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('Опубликовать готовые черновики из задания?')
                    ->modalDescription('Будут опубликованы черновики без блокирующих предупреждений, созданные в период выполнения этого задания.')
                    ->visible(fn ($record) => in_array($record->status, ['completed', 'failed', 'paused']) && $record->success_count > 0)
                    ->action(function ($record) {
                        $seoGen   = app(\App\Services\Seo\SeoGenerationService::class);
                        $type     = $record->type;
                        $approver = auth()->user()?->email;

                        $q = SeoDraft::where('entity_type', $type)
                            ->where('status', 'draft')
                            ->where('has_blocking_warnings', false)
                            ->whereNotNull('meta_title')->where('meta_title', '!=', '')
                            ->whereNotNull('meta_description')->where('meta_description', '!=', '')
                            ->whereNotNull('h1')->where('h1', '!=', '');

                        if ($record->started_at) {
                            $q->where('generated_at', '>=', $record->started_at);
                        }

                        $published = $skipped = 0;
                        foreach ($q->get() as $draft) {
                            try {
                                $entityId = (int) $draft->entity_id;
                                if ($type === 'product') {
                                    $seoGen->publishProductDraft($entityId, $approver);
                                } else {
                                    $seoGen->publishCategoryDraft($entityId, $approver);
                                }
                                $published++;
                            } catch (\Throwable) {
                                $skipped++;
                            }
                        }

                        $title = "Опубликовано: {$published}";
                        if ($skipped) {
                            $title .= ", не удалось: {$skipped}";
                        }
                        Notification::make()->title($title)->success()->send();
                    }),
            ])
            ->bulkActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSeoGenerationBatches::route('/'),
        ];
    }

    public static function canCreate(): bool { return false; } // creation via header action on ListSeoGenerationBatches
}
