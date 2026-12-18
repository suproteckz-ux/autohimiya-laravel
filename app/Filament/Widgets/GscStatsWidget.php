<?php

namespace App\Filament\Widgets;

use App\Models\GscSetting;
use Carbon\Carbon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\On;

class GscStatsWidget extends StatsOverviewWidget
{
    protected static bool $isLazy = false;
    protected ?string $pollingInterval = null;
    protected int | string | array $columnSpan = 'full';

    public string $dateFrom = '';
    public string $dateTo   = '';

    #[On('gscPeriodChanged')]
    public function updatePeriod(string $dateFrom, string $dateTo): void
    {
        $this->dateFrom = $dateFrom;
        $this->dateTo   = $dateTo;
    }

    protected function getStats(): array
    {
        $setting = GscSetting::active();
        if (!$setting) {
            return [
                Stat::make('GSC не настроен', '—')
                    ->description('Настройте подключение в «Настройки GSC»')
                    ->color('gray'),
            ];
        }

        $dateFrom = $this->dateFrom ?: now()->subDays(30)->toDateString();
        $dateTo   = $this->dateTo   ?: now()->subDays(2)->toDateString();

        try {
            $totals = DB::table('gsc_daily_stats')
                ->where('gsc_setting_id', $setting->id)
                ->whereBetween('date', [$dateFrom, $dateTo])
                ->selectRaw('SUM(clicks) as clicks, SUM(impressions) as impressions')
                ->first();

            $clicks      = (int) ($totals?->clicks ?? 0);
            $impressions = (int) ($totals?->impressions ?? 0);
            $ctr         = $impressions > 0 ? round($clicks / $impressions * 100, 2) : 0.0;

            $avgPosition = DB::table('gsc_daily_stats')
                ->where('gsc_setting_id', $setting->id)
                ->whereBetween('date', [$dateFrom, $dateTo])
                ->whereRaw('impressions > 0')
                ->selectRaw('SUM(position * impressions) / SUM(impressions) as avg_pos')
                ->value('avg_pos');
            $avgPosition = $avgPosition ? round((float) $avgPosition, 1) : 0.0;

            $days    = Carbon::parse($dateTo)->diffInDays(Carbon::parse($dateFrom)) + 1;
            $prevTo  = Carbon::parse($dateFrom)->subDay()->toDateString();
            $prevFrom = Carbon::parse($dateFrom)->subDays($days)->toDateString();

            $prevTotals = DB::table('gsc_daily_stats')
                ->where('gsc_setting_id', $setting->id)
                ->whereBetween('date', [$prevFrom, $prevTo])
                ->selectRaw('SUM(clicks) as clicks, SUM(impressions) as impressions')
                ->first();

            $prevClicks      = (int) ($prevTotals?->clicks ?? 0);
            $prevImpressions = (int) ($prevTotals?->impressions ?? 0);
            $prevCtr         = $prevImpressions > 0 ? round($prevClicks / $prevImpressions * 100, 2) : 0.0;

            $prevAvgPos = DB::table('gsc_daily_stats')
                ->where('gsc_setting_id', $setting->id)
                ->whereBetween('date', [$prevFrom, $prevTo])
                ->whereRaw('impressions > 0')
                ->selectRaw('SUM(position * impressions) / SUM(impressions) as avg_pos')
                ->value('avg_pos');
            $prevAvgPos = $prevAvgPos ? round((float) $prevAvgPos, 1) : 0.0;

        } catch (\Throwable) {
            $clicks = $impressions = 0;
            $ctr = $avgPosition = 0.0;
            $prevClicks = $prevImpressions = 0;
            $prevCtr = $prevAvgPos = 0.0;
        }

        $diff = fn (int|float $cur, int|float $prev): string => $prev > 0
            ? (($cur >= $prev ? '+' : '') . round(($cur - $prev) / $prev * 100, 1) . '% vs пред. период')
            : ($cur > 0 ? 'Нет данных за прошлый период' : 'Нет данных');

        $posNote = $prevAvgPos > 0 && $avgPosition > 0
            ? ($avgPosition < $prevAvgPos ? '↑ Позиции улучшились' : '↓ Позиции снизились')
            : 'Нет данных для сравнения';

        return [
            Stat::make('Клики', $clicks > 0 ? number_format($clicks, 0, '.', ' ') : '—')
                ->description($diff($clicks, $prevClicks))
                ->descriptionIcon($clicks >= $prevClicks ? 'heroicon-o-arrow-trending-up' : 'heroicon-o-arrow-trending-down')
                ->color($clicks > 0 ? 'success' : 'gray'),

            Stat::make('Показы', $impressions > 0 ? number_format($impressions, 0, '.', ' ') : '—')
                ->description($diff($impressions, $prevImpressions))
                ->color($impressions > 0 ? 'info' : 'gray'),

            Stat::make('CTR', $ctr > 0 ? $ctr . '%' : '—')
                ->description($prevCtr > 0 ? $diff($ctr, $prevCtr) : Carbon::parse($dateFrom)->format('d.m') . '–' . Carbon::parse($dateTo)->format('d.m.Y'))
                ->color($ctr > 2 ? 'success' : ($ctr > 0 ? 'warning' : 'gray')),

            Stat::make('Средняя позиция', $avgPosition > 0 ? $avgPosition : '—')
                ->description($posNote)
                ->color($avgPosition > 0 && $avgPosition <= 10 ? 'success' : ($avgPosition > 0 ? 'warning' : 'gray')),
        ];
    }
}
