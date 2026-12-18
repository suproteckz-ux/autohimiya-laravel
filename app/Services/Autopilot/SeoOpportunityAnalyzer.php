<?php

namespace App\Services\Autopilot;

use App\Models\AutopilotOpportunity;
use App\Models\AutopilotRun;
use App\Models\AutopilotSetting;
use App\Models\GscSetting;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SeoOpportunityAnalyzer
{
    // Expected CTR by position (industry benchmark, positions 1-20)
    private const EXPECTED_CTR = [
        1 => 0.280, 2 => 0.150, 3 => 0.110, 4 => 0.080,
        5 => 0.064, 6 => 0.050, 7 => 0.040, 8 => 0.034,
        9 => 0.028, 10 => 0.024, 11 => 0.018, 12 => 0.015,
        13 => 0.013, 14 => 0.012, 15 => 0.011, 16 => 0.010,
        17 => 0.009, 18 => 0.008, 19 => 0.007, 20 => 0.006,
    ];

    public function __construct(private AutopilotSetting $setting) {}

    /**
     * Run all 5 scenarios and return saved AutopilotOpportunity models,
     * sorted by priority_score descending.
     */
    public function analyze(GscSetting $gsc, AutopilotRun $run): Collection
    {
        $period   = AnalysisPeriodResolver::resolve($gsc->id, $this->setting->analysis_period_days);
        $dateTo   = $period['date_to']   ? Carbon::parse($period['date_to'])   : Carbon::today()->subDays(2);
        $dateFrom = $period['date_from'] ? Carbon::parse($period['date_from']) : $dateTo->copy()->subDays($this->setting->analysis_period_days - 1);

        $pageStats = $this->loadPageStats($gsc->id, $dateFrom, $dateTo);

        if ($pageStats->isEmpty()) {
            return collect();
        }

        $pageQueries     = $this->loadTopQueriesPerPage($gsc->id, $dateFrom, $dateTo);
        $recentlyChanged = $this->loadRecentlyChanged();
        $excluded        = $this->loadExcluded();

        $opportunities = collect();

        foreach ($pageStats as $row) {
            $entityKey = "{$row->entity_type}:{$row->entity_id}";

            if (in_array($entityKey, $excluded, true)) continue;
            if (in_array($entityKey, $recentlyChanged, true)) continue;

            $queries = $pageQueries[$row->page] ?? [];

            $opps = $this->runScenariosForPage($row, $queries, $dateFrom, $dateTo);

            foreach ($opps as $opp) {
                $opp['gsc_setting_id'] = $gsc->id;
                $opp['run_id']         = $run->id;
                $opp['identified_at']  = now();
                $opp['expires_at']     = now()->addDays(14);
                $opportunities->push(AutopilotOpportunity::create($opp));
            }
        }

        return $opportunities->sortByDesc('priority_score')->values();
    }

    private function runScenariosForPage(object $row, array $queries, Carbon $dateFrom, Carbon $dateTo): array
    {
        $results = [];

        $impressions = (int) $row->impressions_28d;
        $clicks      = (int) $row->clicks_28d;
        $position    = (float) $row->avg_position;
        $ctr         = $impressions > 0 ? $clicks / $impressions : 0.0;

        $base = [
            'entity_type'     => $row->entity_type,
            'entity_id'       => $row->entity_id,
            'page_url'        => mb_substr($row->page, 0, 700),
            'impressions_28d' => $impressions,
            'clicks_28d'      => $clicks,
            'avg_position_28d'=> round($position, 2),
            'avg_ctr_28d'     => round($ctr, 6),
            'top_queries'     => array_slice($queries, 0, 10),
            'data_period_from'=> $dateFrom->toDateString(),
            'data_period_to'  => $dateTo->toDateString(),
            'status'          => 'pending',
        ];

        // Scenario E: Successful pages — protect, do not optimize
        if ($this->setting->protect_successful_pages && $this->isSuccessful($ctr, $position, $impressions)) {
            $results[] = array_merge($base, [
                'scenario'       => 'successful',
                'priority_score' => 0,
                'priority_reason'=> 'Страница успешна — защита от автоматической оптимизации.',
                'status'         => 'blocked',
                'skip_reason'    => 'Успешная страница защищена настройкой protect_successful_pages.',
            ]);
            return $results;
        }

        // In-stock boost: products currently in stock get higher priority
        // (OOS products may still be optimized but are deprioritized)
        $inStockMultiplier = $this->resolveInStockMultiplier($row->entity_type, $row->entity_id);

        // Scenario A: Low CTR (enough impressions but low CTR)
        if ($impressions >= $this->setting->min_impressions_low_ctr && $position <= 20) {
            $expectedCtr = $this->expectedCtr($position);
            if ($ctr < $expectedCtr * 0.6) { // below 60% of expected → low CTR
                $ctrGap = round(($expectedCtr - $ctr) * 100, 1);
                $score  = $this->priorityScore($impressions, 1.5 * $inStockMultiplier, $ctrGap);
                $results[] = array_merge($base, [
                    'scenario'       => 'low_ctr',
                    'priority_score' => $score,
                    'priority_reason'=> "CTR {$this->pct($ctr)}% при позиции " . round($position, 1)
                        . " (ожидается ≥{$this->pct($expectedCtr * 0.6)}%, разрыв {$ctrGap}%).",
                ]);
            }
        }

        // Scenario B: Position growth potential (positions 4–20)
        if ($impressions >= $this->setting->min_impressions_position
            && $position >= $this->setting->position_growth_min
            && $position <= $this->setting->position_growth_max
        ) {
            $distanceToTop3 = max(0, $position - 3.0);
            $score = $this->priorityScore($impressions, 1.3 * $inStockMultiplier, $distanceToTop3 * 2);
            $results[] = array_merge($base, [
                'scenario'       => 'position_growth',
                'priority_score' => $score,
                'priority_reason'=> 'Средняя позиция ' . round($position, 1) . " — потенциал для продвижения в топ-3.",
            ]);
        }

        // Scenario C: Keyword gap (queries with impressions but low click integration)
        if (!empty($queries)) {
            $gapQueries = array_filter($queries, fn ($q) => ($q['impressions'] ?? 0) >= 20 && ($q['ctr'] ?? 1) < 0.015);
            if (count($gapQueries) >= 2) {
                $totalGapImpressions = array_sum(array_column($gapQueries, 'impressions'));
                $score = $this->priorityScore($totalGapImpressions, 1.0 * $inStockMultiplier, 5);
                $results[] = array_merge($base, [
                    'scenario'       => 'keyword_gap',
                    'priority_score' => $score,
                    'priority_reason'=> count($gapQueries) . " запросов с низким CTR (< 1.5%) суммарно "
                        . $totalGapImpressions . " показов — не интегрированы в контент.",
                    'top_queries'    => array_values(array_slice($gapQueries, 0, 10)),
                ]);
            }
        }

        // Scenario D: Performance decline
        $decline = $this->checkDecline($row->entity_type, $row->entity_id, $row->page);
        if ($decline !== null) {
            $score = $this->priorityScore($impressions, 1.4 * $inStockMultiplier, $decline['severity']);
            $results[] = array_merge($base, [
                'scenario'       => 'performance_drop',
                'priority_score' => $score,
                'priority_reason'=> $decline['reason'],
            ]);
        }

        return $results;
    }

    private function checkDecline(string $entityType, string $entityId, string $page): ?array
    {
        try {
            $gscId = $this->currentGscSettingId();
            if (!$gscId) return null;

            $now     = Carbon::today()->subDays(2);
            $periods = [];

            // Split extended period into weekly buckets
            $weeks = max(2, $this->setting->decline_check_weeks + 1);
            for ($i = 0; $i < $weeks; $i++) {
                $wTo   = $now->copy()->subDays($i * 7);
                $wFrom = $wTo->copy()->subDays(6);
                $stats = DB::table('gsc_page_stats')
                    ->where('gsc_setting_id', $gscId)
                    ->where('page', $page)
                    ->whereBetween('date', [$wFrom->toDateString(), $wTo->toDateString()])
                    ->selectRaw('SUM(clicks) as clicks, SUM(impressions) as imps')
                    ->first();
                $periods[] = ['clicks' => (int)($stats?->clicks ?? 0), 'imps' => (int)($stats?->imps ?? 0)];
            }

            if (count($periods) < $this->setting->decline_check_weeks) return null;

            // Check if latest N weeks show consistent decline vs the week before them
            $recent  = array_slice($periods, 0, $this->setting->decline_check_weeks);
            $baseRef = $periods[$this->setting->decline_check_weeks] ?? null;
            if (!$baseRef || $baseRef['imps'] < 10) return null;

            $decliningClicks = 0;
            $decliningImps   = 0;
            foreach ($recent as $w) {
                if ($w['clicks'] < $baseRef['clicks']) $decliningClicks++;
                if ($w['imps']   < $baseRef['imps'])   $decliningImps++;
            }

            $threshold = $this->setting->decline_check_weeks;
            if ($decliningClicks < $threshold && $decliningImps < $threshold) return null;

            $latestClicks = $recent[0]['clicks'] ?? 0;
            $pctDrop      = $baseRef['clicks'] > 0
                ? round((1 - $latestClicks / $baseRef['clicks']) * 100, 0)
                : 0;

            return [
                'reason'   => "{$this->setting->decline_check_weeks} недели подряд снижение кликов/показов "
                            . "(-{$pctDrop}% от базового уровня {$baseRef['clicks']} кл./нед.).",
                'severity' => max(5, (float) $pctDrop),
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    private function loadPageStats(int $gscId, Carbon $from, Carbon $to): Collection
    {
        $types = collect();
        if ($this->setting->optimize_products)   $types->push('product');
        if ($this->setting->optimize_categories) $types->push('category');
        if ($types->isEmpty()) return collect();

        return DB::table('gsc_page_stats')
            ->where('gsc_setting_id', $gscId)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->whereIn('entity_type', $types->toArray())
            ->groupBy('entity_type', 'entity_id', 'page')
            ->selectRaw(
                'entity_type, entity_id, page,
                 SUM(clicks) as clicks_28d,
                 SUM(impressions) as impressions_28d,
                 SUM(impressions * position) / NULLIF(SUM(impressions), 0) as avg_position'
            )
            ->orderByDesc('impressions_28d')
            ->limit(500)
            ->get();
    }

    private function loadTopQueriesPerPage(int $gscId, Carbon $from, Carbon $to): array
    {
        try {
            $rows = DB::table('gsc_page_query_stats')
                ->where('gsc_setting_id', $gscId)
                ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
                ->groupBy('page', 'query')
                ->selectRaw(
                    'page, query,
                     SUM(impressions) as impressions,
                     SUM(clicks) as clicks,
                     SUM(clicks) / NULLIF(SUM(impressions), 0) as ctr'
                )
                ->orderByDesc('impressions')
                ->limit(5000)
                ->get();

            $byPage = [];
            foreach ($rows as $row) {
                $p = $row->page;
                if (!isset($byPage[$p])) $byPage[$p] = [];
                if (count($byPage[$p]) < 15) {
                    $byPage[$p][] = [
                        'query'       => $row->query,
                        'impressions' => (int) $row->impressions,
                        'clicks'      => (int) $row->clicks,
                        'ctr'         => round((float) $row->ctr, 6),
                    ];
                }
            }
            return $byPage;
        } catch (\Throwable) {
            return [];
        }
    }

    private function loadRecentlyChanged(): array
    {
        $minDays = $this->setting->min_days_between_changes;

        $productIds = DB::table('autopilot_optimizations as ao')
            ->where('ao.entity_type', 'product')
            ->where('ao.status', 'published')
            ->where('ao.published_at', '>=', now()->subDays($minDays))
            ->pluck('ao.entity_id')
            ->map(fn ($id) => "product:{$id}")
            ->toArray();

        $categoryIds = DB::table('autopilot_optimizations as ao')
            ->where('ao.entity_type', 'category')
            ->where('ao.status', 'published')
            ->where('ao.published_at', '>=', now()->subDays($minDays))
            ->pluck('ao.entity_id')
            ->map(fn ($id) => "category:{$id}")
            ->toArray();

        return array_merge($productIds, $categoryIds);
    }

    private function loadExcluded(): array
    {
        return $this->setting->excluded_entity_keys ?? [];
    }

    private function currentGscSettingId(): ?int
    {
        try {
            return GscSetting::where('is_active', true)->value('id');
        } catch (\Throwable) {
            return null;
        }
    }

    private function isSuccessful(float $ctr, float $position, int $impressions): bool
    {
        if ($impressions < 50) return false;
        $expected = $this->expectedCtr($position);
        return $ctr >= $expected * 1.2 && $position <= 10;
    }

    private function expectedCtr(float $position): float
    {
        $rounded = max(1, min(20, (int) round($position)));
        return self::EXPECTED_CTR[$rounded] ?? 0.005;
    }

    private function priorityScore(int $impressions, float $scenarioWeight, float $urgencyBonus): float
    {
        $base = min(log10(max($impressions, 1)) * 15, 40);
        return min(100, round(($base + $urgencyBonus) * $scenarioWeight, 2));
    }

    /**
     * Return a priority multiplier based on product stock status.
     * In-stock products receive a 1.2× boost; OOS products use 1.0×.
     * Non-product entities always get 1.0× (no stock concept applies).
     */
    private function resolveInStockMultiplier(string $entityType, string $entityId): float
    {
        if ($entityType !== 'product') {
            return 1.0;
        }

        try {
            $product = DB::table('products')
                ->where('id', $entityId)
                ->select('in_stock', 'quantity')
                ->first();

            if ($product === null) {
                return 1.0;
            }

            $inStock = (bool) $product->in_stock;
            $qty     = (int) ($product->quantity ?? 0);

            return ($inStock || $qty > 0) ? 1.2 : 1.0;
        } catch (\Throwable) {
            return 1.0;
        }
    }

    private function pct(float $value): string
    {
        return number_format($value * 100, 1);
    }
}
