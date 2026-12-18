<?php

namespace App\Filament\Widgets;

use App\Models\GscSetting;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\On;

class GscClicksChartWidget extends ChartWidget
{
    protected ?string $heading = 'Клики и показы по дням';
    protected ?string $pollingInterval = null;
    protected static bool $isLazy = false;
    protected ?string $maxHeight = '320px';
    protected int | string | array $columnSpan = 'full';

    public string $dateFrom = '';
    public string $dateTo   = '';

    #[On('gscPeriodChanged')]
    public function updatePeriod(string $dateFrom, string $dateTo): void
    {
        $this->dateFrom = $dateFrom;
        $this->dateTo   = $dateTo;
    }

    protected function getData(): array
    {
        $setting = GscSetting::active();
        if (!$setting) {
            return ['datasets' => [], 'labels' => []];
        }

        $dateFrom = $this->dateFrom ?: now()->subDays(28)->toDateString();
        $dateTo   = $this->dateTo   ?: now()->subDays(2)->toDateString();

        try {
            $rows = DB::table('gsc_daily_stats')
                ->where('gsc_setting_id', $setting->id)
                ->whereBetween('date', [$dateFrom, $dateTo])
                ->orderBy('date')
                ->get(['date', 'clicks', 'impressions']);
        } catch (\Throwable) {
            $rows = collect();
        }

        $labels      = $rows->pluck('date')->map(fn ($d) => substr($d, 5))->toArray();
        $clicks      = $rows->pluck('clicks')->toArray();
        $impressions = $rows->pluck('impressions')->toArray();

        return [
            'datasets' => [
                [
                    'label'           => 'Клики',
                    'data'            => $clicks,
                    'borderColor'     => '#22c55e',
                    'backgroundColor' => 'rgba(34,197,94,0.1)',
                    'tension'         => 0.3,
                    'fill'            => true,
                ],
                [
                    'label'           => 'Показы',
                    'data'            => $impressions,
                    'borderColor'     => '#3b82f6',
                    'backgroundColor' => 'rgba(59,130,246,0.1)',
                    'tension'         => 0.3,
                    'fill'            => true,
                    'yAxisID'         => 'impressions',
                ],
            ],
            'labels' => $labels,
        ];
    }

    protected function getType(): string
    {
        return 'line';
    }
}
