<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\GscClicksChartWidget;
use App\Filament\Widgets\GscStatsWidget;
use App\Models\GscSetting;
use Carbon\Carbon;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Components\Livewire as SchemaLivewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

class SearchAnalytics extends Page
{
    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-presentation-chart-line';
    protected static ?string $navigationLabel = 'Поисковая аналитика';
    protected static ?int    $navigationSort  = 11;

    protected Width|string|null $maxContentWidth = Width::Full;

    public string $period   = '28';
    public string $dateFrom = '';
    public string $dateTo   = '';

    public function getTitle(): string { return 'Аналитика поиска (GSC)'; }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return 'SEO и продвижение';
    }

    public function mount(): void
    {
        $this->applyPeriod(dispatch: false);
    }

    public function applyPeriod(bool $dispatch = true): void
    {
        if ($this->period === 'custom') {
            if ($dispatch && $this->dateFrom && $this->dateTo) {
                $this->dispatch('gscPeriodChanged', dateFrom: $this->dateFrom, dateTo: $this->dateTo);
            }
            return;
        }

        if ($this->period === 'all') {
            $setting = GscSetting::active();
            if ($setting) {
                try {
                    $this->dateFrom = DB::table('gsc_daily_stats')->where('gsc_setting_id', $setting->id)->min('date')
                        ?? now()->subMonths(16)->toDateString();
                    $this->dateTo   = DB::table('gsc_daily_stats')->where('gsc_setting_id', $setting->id)->max('date')
                        ?? now()->subDays(2)->toDateString();
                } catch (\Throwable) {
                    $this->dateFrom = now()->subMonths(16)->toDateString();
                    $this->dateTo   = now()->subDays(2)->toDateString();
                }
            }
        } else {
            $days = max(1, (int) $this->period);
            $this->dateTo   = now()->subDays(2)->toDateString();
            $this->dateFrom = now()->subDays($days + 1)->toDateString();
        }

        if ($dispatch) {
            $this->dispatch('gscPeriodChanged', dateFrom: $this->dateFrom, dateTo: $this->dateTo);
        }
    }

    public function updatedPeriod(): void { $this->applyPeriod(dispatch: true); }

    public function updatedDateFrom(): void
    {
        if ($this->period === 'custom' && $this->dateFrom && $this->dateTo) {
            $this->dispatch('gscPeriodChanged', dateFrom: $this->dateFrom, dateTo: $this->dateTo);
        }
    }

    public function updatedDateTo(): void
    {
        if ($this->period === 'custom' && $this->dateFrom && $this->dateTo) {
            $this->dispatch('gscPeriodChanged', dateFrom: $this->dateFrom, dateTo: $this->dateTo);
        }
    }

    public function content(Schema $schema): Schema
    {
        $setting = GscSetting::active();

        if (!$setting) {
            return $schema->components([
                Section::make('GSC не настроен')
                    ->description('Перейдите в «Настройки GSC» и подключите Google Search Console.')
                    ->schema([]),
            ]);
        }

        $widgetData = fn () => ['dateFrom' => $this->dateFrom, 'dateTo' => $this->dateTo];

        return $schema->components([
            \Filament\Forms\Components\Placeholder::make('gsc_table_fn')
                ->hiddenLabel()
                ->content(fn () => $this->gscTableFnScript())
                ->columnSpanFull(),

            Section::make('Период')
                ->schema([
                    Select::make('period')
                        ->label('Период')
                        ->options([
                            '7'      => 'Последние 7 дней',
                            '28'     => 'Последние 28 дней',
                            '90'     => 'Последние 90 дней',
                            '180'    => 'Последние 6 месяцев',
                            '365'    => 'Последние 12 месяцев',
                            'all'    => 'Все данные',
                            'custom' => 'Произвольный',
                        ])
                        ->default('28')
                        ->live()
                        ->afterStateUpdated(fn () => $this->applyPeriod()),
                    DatePicker::make('dateFrom')
                        ->label('С')
                        ->hidden(fn () => $this->period !== 'custom')
                        ->live()
                        ->afterStateUpdated(fn () => $this->updatedDateFrom()),
                    DatePicker::make('dateTo')
                        ->label('По')
                        ->hidden(fn () => $this->period !== 'custom')
                        ->live()
                        ->afterStateUpdated(fn () => $this->updatedDateTo()),
                    \Filament\Forms\Components\Placeholder::make('period_info')
                        ->hiddenLabel()
                        ->content(fn () => $this->renderStatusBar($setting))
                        ->columnSpanFull(),
                ])
                ->columns(4),

            SchemaLivewire::make(GscStatsWidget::class, $widgetData)
                ->key('gsc-stats-widget')
                ->columnSpanFull(),

            SchemaLivewire::make(GscClicksChartWidget::class, $widgetData)
                ->key('gsc-chart-widget')
                ->columnSpanFull(),

            Tabs::make('analytics_tabs')
                ->tabs([
                    Tabs\Tab::make('Запросы')
                        ->schema([
                            \Filament\Forms\Components\Placeholder::make('queries_table')
                                ->hiddenLabel()
                                ->content(fn () => $this->renderQueriesSection($setting))
                                ->columnSpanFull(),
                        ]),
                    Tabs\Tab::make('Страницы')
                        ->schema([
                            \Filament\Forms\Components\Placeholder::make('pages_table')
                                ->hiddenLabel()
                                ->content(fn () => $this->renderPagesSection($setting))
                                ->columnSpanFull(),
                        ]),
                    Tabs\Tab::make('Страны')
                        ->schema([
                            \Filament\Forms\Components\Placeholder::make('countries_table')
                                ->hiddenLabel()
                                ->content(fn () => $this->renderCountriesSection($setting))
                                ->columnSpanFull(),
                        ]),
                    Tabs\Tab::make('Устройства')
                        ->schema([
                            \Filament\Forms\Components\Placeholder::make('devices_table')
                                ->hiddenLabel()
                                ->content(fn () => $this->renderDevicesSection($setting))
                                ->columnSpanFull(),
                        ]),
                    Tabs\Tab::make('Журнал синхронизации')
                        ->schema([
                            \Filament\Forms\Components\Placeholder::make('sync_log')
                                ->hiddenLabel()
                                ->content(fn () => $this->renderSyncLogSection($setting))
                                ->columnSpanFull(),
                        ]),
                ]),
        ]);
    }

    private function renderStatusBar(GscSetting $setting): HtmlString
    {
        try {
            $lastSync = DB::table('gsc_sync_logs')
                ->where('gsc_setting_id', $setting->id)
                ->where('status', 'completed')
                ->orderByDesc('id')
                ->first(['completed_at', 'rows_imported', 'type']);

            $dailyMin = DB::table('gsc_daily_stats')->where('gsc_setting_id', $setting->id)->min('date');
            $dailyMax = DB::table('gsc_daily_stats')->where('gsc_setting_id', $setting->id)->max('date');
            $dailyCnt = DB::table('gsc_daily_stats')->where('gsc_setting_id', $setting->id)->count();

            $totalRows = $this->dateFrom && $this->dateTo
                ? DB::table('gsc_daily_stats')
                    ->where('gsc_setting_id', $setting->id)
                    ->whereBetween('date', [$this->dateFrom, $this->dateTo])
                    ->count()
                : 0;
        } catch (\Throwable) {
            $lastSync = null;
            $dailyMin = $dailyMax = null;
            $dailyCnt = $totalRows = 0;
        }

        $syncText = $lastSync
            ? Carbon::parse($lastSync->completed_at)->format('d.m.Y H:i')
              . ' (' . match ($lastSync->type) {
                    'initial'     => 'полный',
                    'incremental' => 'инкрем.',
                    'page_stats'  => 'стр.↻',
                    'query_stats' => 'зап.↻',
                    'page_query'  => 'PQ↻',
                    default       => $lastSync->type,
                } . ')'
              . ', ' . number_format((int)$lastSync->rows_imported, 0, '.', ' ') . ' стр.'
            : 'нет данных';

        $dataRange = ($dailyMin && $dailyMax)
            ? Carbon::parse($dailyMin)->format('d.m.Y') . ' — ' . Carbon::parse($dailyMax)->format('d.m.Y')
              . ' (' . $dailyCnt . ' дн.)'
            : '—';

        $period = $this->dateFrom && $this->dateTo
            ? Carbon::parse($this->dateFrom)->format('d.m.Y') . ' — ' . Carbon::parse($this->dateTo)->format('d.m.Y')
            : '—';

        $items = [
            ['Сайт',           htmlspecialchars($setting->site_url ?? '—', ENT_QUOTES)],
            ['Выбранный период', $period],
            ['Строк в периоде', number_format($totalRows, 0, '.', ' ')],
            ['Данные в БД',    $dataRange],
            ['Последний синк', $syncText],
        ];

        $html = '<div class="flex flex-wrap gap-4 text-sm text-gray-500 dark:text-gray-400 py-1">';
        foreach ($items as [$label, $value]) {
            $html .= "<span><strong class=\"text-gray-700 dark:text-gray-200\">{$label}:</strong>&nbsp;{$value}</span>";
        }
        return new HtmlString($html . '</div>');
    }

    private function gscTableFnScript(): HtmlString
    {
        return new HtmlString(<<<'HTML'
<div id="gsc-table-fn-def" wire:ignore>
<script>
if (!window.gscTable) {
  window.gscTable = function(cfg) {
    return {
      rows: cfg.rows||[], headers: cfg.headers||[],
      search:'', sortCol:cfg.sc||null, sortDir:cfg.sd||'desc',
      perPage:25, page:1,
      minImpr:0, minPos:0, maxPos:999, minCtr:0,
      get filteredRows() {
        var r = this.rows;
        if (this.minImpr>0) r=r.filter(function(x){return+(x.impr||0)>=this.minImpr;}.bind(this));
        if (this.minPos>0)  r=r.filter(function(x){return+(x.pos||0)>=this.minPos;}.bind(this));
        if (this.maxPos<999) r=r.filter(function(x){return+(x.pos||0)<=this.maxPos;}.bind(this));
        if (this.minCtr>0)  r=r.filter(function(x){return+(x.ctr||0)>=this.minCtr;}.bind(this));
        var q=this.search.toLowerCase().trim();
        if (q) r=r.filter(function(row){
          return Object.values(row).some(function(v){return String(v||'').toLowerCase().indexOf(q)!==-1;});
        });
        if (this.sortCol) {
          var col=this.sortCol, d=this.sortDir==='asc'?1:-1;
          r=r.slice().sort(function(a,b){
            var va=a[col]!=null?a[col]:0, vb=b[col]!=null?b[col]:0;
            if(typeof va==='number'&&typeof vb==='number') return (va-vb)*d;
            return String(va).localeCompare(String(vb),'ru')*d;
          });
        }
        return r;
      },
      get paged()      { var s=(this.page-1)*this.perPage; return this.filteredRows.slice(s,s+this.perPage); },
      get totalPages() { return Math.max(1,Math.ceil(this.filteredRows.length/this.perPage)); },
      get total()      { return this.filteredRows.length; },
      sort: function(col) {
        if(this.sortCol===col) this.sortDir=this.sortDir==='asc'?'desc':'asc';
        else { this.sortCol=col; this.sortDir='desc'; }
        this.page=1;
      },
      doSearch: function() { this.page=1; },
      csv: function(fn) {
        var r=this.filteredRows;
        var hs=this.headers.map(function(h){return'"'+h.label.replace(/"/g,'""')+'"';}).join(',');
        var rows=r.map(function(row){
          return this.headers.map(function(h){
            var v=row[h.dk||h.key]; return'"'+String(v!=null?v:'').replace(/"/g,'""')+'"';
          }.bind(this)).join(',');
        }.bind(this));
        var a=document.createElement('a');
        a.href='data:text/csv;charset=utf-8,%EF%BB%BF'+encodeURIComponent(hs+'\n'+rows.join('\n'));
        a.download=(fn||'export')+'.csv';
        document.body.appendChild(a); a.click(); a.remove();
      },
    };
  };
}
</script>
</div>
HTML);
    }

    private function alpineTable(array $headers, array $rows, string $wireKey, array $opts = []): HtmlString
    {
        $showSearch    = $opts['search']  ?? true;
        $showCsv       = $opts['csv']     ?? false;
        $csvFilename   = $opts['csvFile'] ?? 'gsc-export';
        $showFilters   = $opts['filters'] ?? false;
        $showPagination = $opts['paging'] ?? true;
        $defaultSort   = $opts['sc']      ?? null;
        $defaultDir    = $opts['sd']      ?? 'desc';

        $cfg = json_encode([
            'rows'    => array_values($rows),
            'headers' => array_values($headers),
            'sc'      => $defaultSort,
            'sd'      => $defaultDir,
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_UNESCAPED_UNICODE);

        $csvBtn = $showCsv
            ? "<button @click=\"csv('{$csvFilename}')\" class=\"px-3 py-1.5 bg-gray-100 dark:bg-gray-700 border border-gray-300 dark:border-gray-600 rounded text-xs text-gray-700 dark:text-gray-300 cursor-pointer\">↓ CSV</button>"
            : '';

        $searchBar = $showSearch ? <<<HTML
  <div class="flex items-center gap-2 mb-3 flex-wrap">
    <input type="text" x-model.debounce.400ms="search" @input="doSearch()"
           placeholder="Поиск..."
           class="flex-1 min-w-48 px-3 py-1.5 border border-gray-300 dark:border-gray-600 rounded text-sm bg-white dark:bg-gray-800 text-gray-900 dark:text-gray-100 focus:outline-none focus:ring-2 focus:ring-indigo-500">
    <select x-model.number="perPage" @change="page=1"
            class="px-2 py-1.5 border border-gray-300 dark:border-gray-600 rounded text-sm bg-white dark:bg-gray-800 text-gray-900 dark:text-gray-100">
      <option value="25">25 / стр.</option>
      <option value="50">50 / стр.</option>
      <option value="100">100 / стр.</option>
    </select>
    <span class="text-xs text-gray-500 dark:text-gray-400 whitespace-nowrap" x-text="total+' строк'"></span>
    {$csvBtn}
  </div>
HTML : '';

        $filtersHtml = $showFilters ? <<<'HTML'
  <div class="flex items-center gap-4 mb-3 flex-wrap text-sm text-gray-500 dark:text-gray-400">
    <label class="flex items-center gap-1.5">Мин. показов:
      <input type="number" x-model.number="minImpr" min="0" @input="page=1"
             class="w-16 px-2 py-1 border border-gray-300 dark:border-gray-600 rounded bg-white dark:bg-gray-800 text-gray-900 dark:text-gray-100 text-sm"></label>
    <label class="flex items-center gap-1.5">Позиция от:
      <input type="number" x-model.number="minPos" min="0" max="100" step="0.1" @input="page=1"
             class="w-14 px-2 py-1 border border-gray-300 dark:border-gray-600 rounded bg-white dark:bg-gray-800 text-gray-900 dark:text-gray-100 text-sm"></label>
    <label class="flex items-center gap-1.5">до:
      <input type="number" x-model.number="maxPos" min="0" max="999" step="0.1" @input="page=1"
             class="w-14 px-2 py-1 border border-gray-300 dark:border-gray-600 rounded bg-white dark:bg-gray-800 text-gray-900 dark:text-gray-100 text-sm"></label>
    <label class="flex items-center gap-1.5">Мин. CTR %:
      <input type="number" x-model.number="minCtr" min="0" max="100" step="0.1" @input="page=1"
             class="w-14 px-2 py-1 border border-gray-300 dark:border-gray-600 rounded bg-white dark:bg-gray-800 text-gray-900 dark:text-gray-100 text-sm"></label>
    <button @click="minImpr=0;minPos=0;maxPos=999;minCtr=0;page=1"
            class="px-2 py-1 border border-gray-300 dark:border-gray-600 rounded cursor-pointer bg-white dark:bg-gray-800 text-gray-700 dark:text-gray-300 text-sm">Сброс</button>
  </div>
HTML : '';

        $pagination = $showPagination ? <<<'HTML'
  <div x-show="totalPages>1" class="flex items-center justify-between mt-3">
    <button @click="page=Math.max(1,page-1)" :disabled="page===1"
            :class="page===1?'opacity-40 cursor-default':''"
            class="px-3 py-1.5 border border-gray-300 dark:border-gray-600 rounded cursor-pointer text-sm bg-white dark:bg-gray-800 text-gray-700 dark:text-gray-300">← Назад</button>
    <span class="text-sm text-gray-500 dark:text-gray-400" x-text="'Стр. '+page+' из '+totalPages+' ('+total+' строк)'"></span>
    <button @click="page=Math.min(totalPages,page+1)" :disabled="page===totalPages"
            :class="page===totalPages?'opacity-40 cursor-default':''"
            class="px-3 py-1.5 border border-gray-300 dark:border-gray-600 rounded cursor-pointer text-sm bg-white dark:bg-gray-800 text-gray-700 dark:text-gray-300">Вперёд →</button>
  </div>
HTML : '';

        return new HtmlString(<<<HTML
<div wire:key="{$wireKey}">
<div x-data='gscTable({$cfg})'>
{$searchBar}
{$filtersHtml}
<div class="overflow-x-auto border border-gray-200 dark:border-gray-700 rounded-lg">
  <table class="w-full border-collapse">
    <thead class="bg-gray-50 dark:bg-gray-800">
      <tr>
        <template x-for="h in headers" :key="h.key">
          <th @click="sort(h.key)"
              class="px-3 py-2.5 text-xs font-semibold text-gray-600 dark:text-gray-300 uppercase cursor-pointer whitespace-nowrap border-b-2 border-gray-200 dark:border-gray-700 select-none"
              :class="{'text-right': h.num, 'text-left': !h.num}">
            <span x-text="h.label"></span>
            <span x-show="sortCol===h.key" x-text="sortDir==='asc'?'↑':'↓'" class="text-indigo-500 dark:text-indigo-400 ml-0.5"></span>
          </th>
        </template>
      </tr>
    </thead>
    <tbody>
      <template x-if="paged.length===0">
        <tr><td :colspan="headers.length" class="p-6 text-center text-gray-400 dark:text-gray-500 text-sm">Нет данных за выбранный период</td></tr>
      </template>
      <template x-for="(row,ri) in paged" :key="ri">
        <tr class="border-b border-gray-100 dark:border-gray-800"
            :class="ri%2===0?'bg-white dark:bg-gray-900':'bg-gray-50 dark:bg-gray-800/60'">
          <template x-for="h in headers" :key="h.key">
            <td class="px-3 py-2 text-sm text-gray-700 dark:text-gray-200"
                :class="{'text-right': h.num, 'max-w-xs overflow-hidden text-ellipsis whitespace-nowrap': h.tr!==false}"
                :title="h.tr!==false?String(row[h.key]!=null?row[h.key]:''):''"
                x-html="row[h.dk||h.key]!=null?String(row[h.dk||h.key]):'—'">
            </td>
          </template>
        </tr>
      </template>
    </tbody>
  </table>
</div>
{$pagination}
</div>
</div>
HTML);
    }

    private function renderQueriesSection(GscSetting $setting): HtmlString
    {
        try {
            $rows = DB::table('gsc_query_stats')
                ->where('gsc_setting_id', $setting->id)
                ->whereBetween('date', [$this->dateFrom, $this->dateTo])
                ->selectRaw('query, SUM(clicks) as clicks, SUM(impressions) as impressions,
                    SUM(clicks)/NULLIF(SUM(impressions),0)*100 as ctr,
                    SUM(position*impressions)/NULLIF(SUM(impressions),0) as position')
                ->groupBy('query')->orderByDesc('clicks')->limit(500)->get();
        } catch (\Throwable) {
            return new HtmlString('<span class="text-sm text-gray-400 dark:text-gray-500">Нет данных</span>');
        }

        $mapped = $rows->map(fn ($r) => [
            'query'    => htmlspecialchars($r->query ?? '', ENT_QUOTES, 'UTF-8'),
            'clicks'   => (int) $r->clicks,
            'impr'     => (int) $r->impressions,
            'ctr'      => round((float)($r->ctr ?? 0), 4),
            'pos'      => round((float)($r->position ?? 0), 2),
            'd_clicks' => number_format((int) $r->clicks, 0, '.', ' '),
            'd_impr'   => number_format((int) $r->impressions, 0, '.', ' '),
            'd_ctr'    => round((float)($r->ctr ?? 0), 2) . '%',
            'd_pos'    => number_format((float)($r->position ?? 0), 1, '.', ''),
        ])->toArray();

        return $this->alpineTable([
            ['key' => 'query',  'label' => 'Запрос',  'num' => false, 'tr' => true],
            ['key' => 'clicks', 'dk' => 'd_clicks', 'label' => 'Клики',   'num' => true, 'tr' => false],
            ['key' => 'impr',   'dk' => 'd_impr',   'label' => 'Показы',  'num' => true, 'tr' => false],
            ['key' => 'ctr',    'dk' => 'd_ctr',    'label' => 'CTR',     'num' => true, 'tr' => false],
            ['key' => 'pos',    'dk' => 'd_pos',    'label' => 'Позиция', 'num' => true, 'tr' => false],
        ], $mapped, 'queries-' . substr(md5($this->dateFrom . $this->dateTo), 0, 8), [
            'search' => true, 'csv' => true, 'csvFile' => 'gsc-queries',
            'filters' => true, 'paging' => true, 'sc' => 'clicks',
        ]);
    }

    private function renderPagesSection(GscSetting $setting): HtmlString
    {
        try {
            $rows = DB::table('gsc_page_stats')
                ->where('gsc_setting_id', $setting->id)
                ->whereBetween('date', [$this->dateFrom, $this->dateTo])
                ->selectRaw('page, entity_type, entity_id,
                    SUM(clicks) as clicks, SUM(impressions) as impressions,
                    SUM(clicks)/NULLIF(SUM(impressions),0)*100 as ctr,
                    SUM(position*impressions)/NULLIF(SUM(impressions),0) as position')
                ->groupBy('page', 'entity_type', 'entity_id')
                ->orderByDesc('clicks')->limit(300)->get();
        } catch (\Throwable) {
            return new HtmlString('<span class="text-sm text-gray-400 dark:text-gray-500">Нет данных</span>');
        }

        $mapped = $rows->map(function ($r) {
            $path = htmlspecialchars(parse_url($r->page ?? '', PHP_URL_PATH) ?? $r->page ?? '—', ENT_QUOTES, 'UTF-8');
            $typeLabel = match ($r->entity_type) {
                'product'  => 'Товар',
                'category' => 'Категория',
                default    => 'Прочее',
            };
            return [
                'page'      => $path,
                'page_full' => htmlspecialchars($r->page ?? '', ENT_QUOTES, 'UTF-8'),
                'type'      => $typeLabel,
                'edit'      => $this->entityEditHtml($r->entity_type, $r->entity_id),
                'clicks'    => (int) $r->clicks,
                'impr'      => (int) $r->impressions,
                'ctr'       => round((float)($r->ctr ?? 0), 4),
                'pos'       => round((float)($r->position ?? 0), 2),
                'd_clicks'  => number_format((int) $r->clicks, 0, '.', ' '),
                'd_impr'    => number_format((int) $r->impressions, 0, '.', ' '),
                'd_ctr'     => round((float)($r->ctr ?? 0), 2) . '%',
                'd_pos'     => number_format((float)($r->position ?? 0), 1, '.', ''),
            ];
        })->toArray();

        return $this->alpineTable([
            ['key' => 'page',   'label' => 'Страница', 'num' => false, 'tr' => true],
            ['key' => 'type',   'label' => 'Тип',      'num' => false, 'tr' => false],
            ['key' => 'edit',   'label' => '✏',        'num' => false, 'tr' => false],
            ['key' => 'clicks', 'dk' => 'd_clicks', 'label' => 'Клики',   'num' => true, 'tr' => false],
            ['key' => 'impr',   'dk' => 'd_impr',   'label' => 'Показы',  'num' => true, 'tr' => false],
            ['key' => 'ctr',    'dk' => 'd_ctr',    'label' => 'CTR',     'num' => true, 'tr' => false],
            ['key' => 'pos',    'dk' => 'd_pos',    'label' => 'Позиция', 'num' => true, 'tr' => false],
        ], $mapped, 'pages-' . substr(md5($this->dateFrom . $this->dateTo), 0, 8), [
            'search' => true, 'csv' => true, 'csvFile' => 'gsc-pages', 'paging' => true, 'sc' => 'clicks',
        ]);
    }

    private function renderCountriesSection(GscSetting $setting): HtmlString
    {
        try {
            $rows = DB::table('gsc_country_stats')
                ->where('gsc_setting_id', $setting->id)
                ->whereBetween('date', [$this->dateFrom, $this->dateTo])
                ->selectRaw('country, SUM(clicks) as clicks, SUM(impressions) as impressions')
                ->groupBy('country')->orderByDesc('clicks')->limit(50)->get();
        } catch (\Throwable) {
            return new HtmlString('<span class="text-sm text-gray-400 dark:text-gray-500">Нет данных</span>');
        }

        $totalClicks = $rows->sum('clicks');
        $mapped = $rows->map(fn ($r) => [
            'country'  => self::countryName(strtoupper($r->country ?? '')),
            'code'     => strtoupper($r->country ?? '—'),
            'clicks'   => (int) $r->clicks,
            'impr'     => (int) $r->impressions,
            'ctr'      => $totalClicks > 0 ? round((int)$r->clicks / $totalClicks * 100, 1) : 0.0,
            'd_clicks' => number_format((int) $r->clicks, 0, '.', ' '),
            'd_impr'   => number_format((int) $r->impressions, 0, '.', ' '),
            'd_share'  => $totalClicks > 0 ? round((int)$r->clicks / $totalClicks * 100, 1) . '%' : '—',
        ])->toArray();

        return $this->alpineTable([
            ['key' => 'country', 'label' => 'Страна',    'num' => false, 'tr' => false],
            ['key' => 'code',    'label' => 'Код',       'num' => false, 'tr' => false],
            ['key' => 'clicks',  'dk' => 'd_clicks', 'label' => 'Клики',    'num' => true, 'tr' => false],
            ['key' => 'impr',    'dk' => 'd_impr',   'label' => 'Показы',   'num' => true, 'tr' => false],
            ['key' => 'ctr',     'dk' => 'd_share',  'label' => '% кликов', 'num' => true, 'tr' => false],
        ], $mapped, 'countries-' . substr(md5($this->dateFrom . $this->dateTo), 0, 8), [
            'search' => false, 'paging' => false, 'sc' => 'clicks',
        ]);
    }

    private function renderDevicesSection(GscSetting $setting): HtmlString
    {
        try {
            $rows = DB::table('gsc_device_stats')
                ->where('gsc_setting_id', $setting->id)
                ->whereBetween('date', [$this->dateFrom, $this->dateTo])
                ->selectRaw('device, SUM(clicks) as clicks, SUM(impressions) as impressions')
                ->groupBy('device')->orderByDesc('clicks')->limit(10)->get();
        } catch (\Throwable) {
            return new HtmlString('<span class="text-sm text-gray-400 dark:text-gray-500">Нет данных</span>');
        }

        $totalClicks = $rows->sum('clicks');
        $mapped = $rows->map(fn ($r) => [
            'device'   => self::deviceName($r->device ?? ''),
            'clicks'   => (int) $r->clicks,
            'impr'     => (int) $r->impressions,
            'ctr'      => $totalClicks > 0 ? round((int)$r->clicks / $totalClicks * 100, 1) : 0.0,
            'd_clicks' => number_format((int) $r->clicks, 0, '.', ' '),
            'd_impr'   => number_format((int) $r->impressions, 0, '.', ' '),
            'd_share'  => $totalClicks > 0 ? round((int)$r->clicks / $totalClicks * 100, 1) . '%' : '—',
        ])->toArray();

        return $this->alpineTable([
            ['key' => 'device', 'label' => 'Устройство', 'num' => false, 'tr' => false],
            ['key' => 'clicks', 'dk' => 'd_clicks', 'label' => 'Клики',    'num' => true, 'tr' => false],
            ['key' => 'impr',   'dk' => 'd_impr',   'label' => 'Показы',   'num' => true, 'tr' => false],
            ['key' => 'ctr',    'dk' => 'd_share',  'label' => '% кликов', 'num' => true, 'tr' => false],
        ], $mapped, 'devices-' . substr(md5($this->dateFrom . $this->dateTo), 0, 8), [
            'search' => false, 'paging' => false, 'sc' => 'clicks',
        ]);
    }

    private function renderSyncLogSection(GscSetting $setting): HtmlString
    {
        try {
            $rows = DB::table('gsc_sync_logs')
                ->where('gsc_setting_id', $setting->id)
                ->orderByDesc('id')->limit(30)->get();
        } catch (\Throwable) {
            return new HtmlString('<span class="text-sm text-gray-400 dark:text-gray-500">Нет данных</span>');
        }

        $mapped = $rows->map(fn ($r) => [
            'type'     => match ($r->type) {
                'initial'     => 'Полный',
                'incremental' => 'Инкрем.',
                'page_stats'  => 'Страницы ↻',
                'query_stats' => 'Запросы ↻',
                'page_query'  => 'Page×Query ↻',
                default       => $r->type,
            },
            'status'   => $r->status,
            'd_status' => $this->syncStatusBadge($r->status),
            'from'     => $r->date_from ?? '—',
            'to'       => $r->date_to   ?? '—',
            'rows'     => (int) ($r->rows_imported ?? 0),
            'd_rows'   => number_format((int)($r->rows_imported ?? 0), 0, '.', ' '),
            'started'  => $r->started_at ? Carbon::parse($r->started_at)->format('d.m H:i') : '—',
            'error'    => $r->error_message
                ? '<span class="text-xs text-red-600 dark:text-red-400" title="' . htmlspecialchars($r->error_message, ENT_QUOTES) . '">'
                  . htmlspecialchars(mb_substr($r->error_message, 0, 100), ENT_QUOTES) . '</span>'
                : '',
        ])->toArray();

        return $this->alpineTable([
            ['key' => 'type',    'label' => 'Тип',    'num' => false, 'tr' => false],
            ['key' => 'status',  'dk' => 'd_status', 'label' => 'Статус',  'num' => false, 'tr' => false],
            ['key' => 'from',    'label' => 'С',      'num' => false, 'tr' => false],
            ['key' => 'to',      'label' => 'По',     'num' => false, 'tr' => false],
            ['key' => 'rows',    'dk' => 'd_rows',   'label' => 'Строк',   'num' => true,  'tr' => false],
            ['key' => 'started', 'label' => 'Старт',  'num' => false, 'tr' => false],
            ['key' => 'error',   'label' => 'Ошибка', 'num' => false, 'tr' => true],
        ], $mapped, 'synclog-' . substr(md5(now()->format('YmdH')), 0, 8), [
            'search' => false, 'paging' => false,
        ]);
    }

    private function entityEditHtml(?string $entityType, ?string $entityId): string
    {
        if (!$entityType || !$entityId) return '—';
        $url = match ($entityType) {
            'product'  => "/admin/seo-products/{$entityId}/edit",
            'category' => "/admin/categories/{$entityId}/edit",
            default    => null,
        };
        if (!$url) return '—';
        return '<a href="' . $url . '" target="_blank" class="text-indigo-600 dark:text-indigo-400 hover:underline" title="Редактировать">✏</a>';
    }

    private function syncStatusBadge(string $status): string
    {
        $cls = match ($status) {
            'completed' => 'bg-green-100 dark:bg-green-900/40 text-green-700 dark:text-green-400',
            'running'   => 'bg-amber-100 dark:bg-amber-900/40 text-amber-700 dark:text-amber-400',
            'failed'    => 'bg-red-100 dark:bg-red-900/40 text-red-700 dark:text-red-400',
            default     => 'bg-gray-100 dark:bg-gray-700 text-gray-600 dark:text-gray-300',
        };
        $lbl = match ($status) {
            'completed' => 'Завершён', 'running' => 'В работе', 'failed' => 'Ошибка',
            default     => htmlspecialchars($status),
        };
        return "<span class=\"inline-block px-2 py-0.5 rounded-full text-xs font-semibold {$cls}\">{$lbl}</span>";
    }

    private static function countryName(string $code): string
    {
        return match ($code) {
            'KAZ' => 'Казахстан', 'RUS' => 'Россия', 'UKR' => 'Украина',
            'BLR' => 'Беларусь', 'UZB' => 'Узбекистан', 'KGZ' => 'Кыргызстан',
            'TJK' => 'Таджикистан', 'TKM' => 'Туркменистан', 'AZE' => 'Азербайджан',
            'ARM' => 'Армения', 'GEO' => 'Грузия', 'MDA' => 'Молдова',
            'DEU' => 'Германия', 'USA' => 'США', 'GBR' => 'Великобритания',
            'TUR' => 'Турция', 'CHN' => 'Китай',
            default => $code,
        };
    }

    private static function deviceName(string $device): string
    {
        return match (strtolower($device)) {
            'mobile'  => 'Мобильные устройства',
            'desktop' => 'Компьютеры',
            'tablet'  => 'Планшеты',
            default   => ucfirst($device),
        };
    }
}
