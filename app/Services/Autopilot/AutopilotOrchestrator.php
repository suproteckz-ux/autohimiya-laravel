<?php

namespace App\Services\Autopilot;

use App\Exceptions\BudgetLimitException;
use App\Models\AutopilotBaselineHistory;
use App\Models\AutopilotOpportunity;
use App\Models\AutopilotOptimization;
use App\Models\AutopilotRun;
use App\Models\AutopilotSetting;
use App\Models\GscSetting;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AutopilotOrchestrator
{
    private AutopilotSetting $setting;

    public function __construct()
    {
        $this->setting = AutopilotSetting::current();
    }

    /**
     * Run the daily autopilot cycle:
     * 1. Data suitability check
     * 2. Opportunity analysis
     * 3. AI optimization + validation + publication (up to max_pages_per_day)
     * 4. Effectiveness monitoring checkpoint
     */
    public function runDailyCycle(): AutopilotRun
    {
        $run = AutopilotRun::create(['type' => 'cycle', 'status' => 'queued']);
        $run->markRunning();

        try {
            $gsc = GscSetting::active();

            // Step 1: Data suitability
            $checker = new GscDataSuitabilityChecker();
            $report  = $checker->check($gsc);

            if (!$report['is_suitable']) {
                $run->markFailed('Данные GSC не готовы: ' . implode('; ', $report['blocking_issues']));
                Log::info('Autopilot: data not suitable', $report['blocking_issues']);
                return $run;
            }

            // Step 2: Opportunity analysis
            $analyzer      = new SeoOpportunityAnalyzer($this->setting);
            $opportunities = $analyzer->analyze($gsc, $run);

            $oppsFound = $opportunities->count();
            $run->update(['pages_analyzed' => $oppsFound, 'opportunities_found' => $oppsFound]);

            // Step 3: Deduplicate by entity (merge multiple scenarios into one optimization)
            [$deduped, $mergedData] = $this->deduplicateOpportunities(
                $opportunities->filter(fn ($o) => $o->status === 'pending')
            );

            // Daily limit: count distinct entity keys already processed today (across ALL runs)
            $todayEntityKeys = DB::table('autopilot_optimizations')
                ->whereIn('status', ['processing', 'published', 'validating'])
                ->whereDate('created_at', today())
                ->get(['entity_type', 'entity_id'])
                ->map(fn ($r) => "{$r->entity_type}:{$r->entity_id}")
                ->unique()
                ->values()
                ->all();

            $slotsLeft  = max(0, $this->setting->max_pages_per_day - count($todayEntityKeys));
            $actionable = $deduped
                ->filter(fn ($o) => !in_array("{$o->entity_type}:{$o->entity_id}", $todayEntityKeys, true))
                ->sortByDesc('priority_score')
                ->take($slotsLeft);

            $optimizer = new AutopilotAiOptimizer($this->setting);
            $validator = new SeoChangeValidator();
            $publisher = new AutopilotPublisher();

            $optimized = 0;
            $published = 0;
            $totalCost = 0.0;

            foreach ($actionable as $opp) {
                $key = "{$opp->entity_type}:{$opp->entity_id}";

                try {
                    // Idempotency: skip if this run already created an optimization for this entity
                    $existing = AutopilotOptimization::where('run_id', $run->id)
                        ->where('entity_type', $opp->entity_type)
                        ->where('entity_id', $opp->entity_id)
                        ->exists();
                    if ($existing) {
                        $opp->markSkipped('Идемпотентность: оптимизация для этой сущности уже создана в текущем запуске.');
                        continue;
                    }

                    // Pre-flight cooldown: re-check if published within min_days_between_changes
                    $recentOpt = AutopilotOptimization::where('entity_type', $opp->entity_type)
                        ->where('entity_id', $opp->entity_id)
                        ->where('status', 'published')
                        ->where('published_at', '>=', now()->subDays($this->setting->min_days_between_changes))
                        ->exists();
                    if ($recentOpt) {
                        $opp->markSkipped("Cooldown: страница была оптимизирована менее {$this->setting->min_days_between_changes} дн. назад.");
                        continue;
                    }

                    $opp->markProcessing();

                    $mergedScenarios = $mergedData[$key]['scenarios'] ?? [];
                    $mergedQueries   = $mergedData[$key]['queries']   ?? [];

                    $aiResult   = $optimizer->optimize($opp, $mergedScenarios, $mergedQueries);
                    $opt        = $publisher->createOptimization($opp, $aiResult, $mergedScenarios);

                    $validation = $validator->validate($aiResult['response'], $opp->entity_type, $opp->entity_id);
                    $opt->update(['validation_warnings' => $validation['warnings']]);

                    if ($this->setting->auto_publish) {
                        $publisher->publish($opt, $validation);
                    }

                    $optimized++;
                    if ($opt->fresh()->status === 'published') {
                        $published++;
                        $opp->markOptimized();
                    } elseif ($opt->fresh()->status === 'rejected') {
                        $reason = $opt->fresh()->rejection_reason ?? 'validation failed';
                        $opp->markSkipped($reason);
                    }

                    $totalCost += (float) $aiResult['ai_cost_usd'];

                } catch (BudgetLimitException $e) {
                    $opp->markSkipped('Бюджет автопилота: ' . $e->getMessage());
                    Log::info("Autopilot: budget limit reached", ['opp' => $opp->id, 'msg' => $e->getMessage()]);
                    break;
                } catch (\Throwable $e) {
                    $opp->markSkipped('Ошибка: ' . mb_substr($e->getMessage(), 0, 300));
                    Log::warning("Autopilot: optimization failed", ['opp' => $opp->id, 'error' => $e->getMessage()]);
                }
            }

            // Step 4: Effectiveness monitoring
            $monitor = new EffectivenessMonitor();
            $checked = $monitor->runCheckpoints();

            $run->markCompleted([
                'pages_optimized' => $optimized,
                'pages_published' => $published,
                'ai_cost_usd'     => round($totalCost, 6),
                'metadata'        => [
                    'monitoring_checked' => $checked,
                    'data_warnings'      => $report['warnings'],
                    'available_days'     => $report['data_ranges']['gsc_daily_stats']['row_count'] ?? 0,
                    'entity_mapping'     => $report['entity_mapping'],
                ],
            ]);

            Log::info("Autopilot cycle completed", [
                'optimized' => $optimized, 'published' => $published, 'cost' => $totalCost,
            ]);

        } catch (\Throwable $e) {
            $run->markFailed($e->getMessage());
            Log::error("Autopilot cycle failed", ['error' => $e->getMessage()]);
        }

        return $run;
    }

    /**
     * Run only effectiveness monitoring (can be called independently).
     */
    public function runMonitoringOnly(): AutopilotRun
    {
        $run = AutopilotRun::create(['type' => 'monitoring', 'status' => 'queued']);
        $run->markRunning();

        try {
            $monitor = new EffectivenessMonitor();
            $checked = $monitor->runCheckpoints();
            $run->markCompleted(['metadata' => ['checkpoints_processed' => $checked]]);
        } catch (\Throwable $e) {
            $run->markFailed($e->getMessage());
        }

        return $run;
    }

    /**
     * Store baseline stats when autopilot is first enabled.
     * Uses AnalysisPeriodResolver so the baseline window matches the analysis window exactly.
     * Called from the Filament page (relockBaseline wraps this in a transaction).
     */
    public function lockBaseline(): void
    {
        if ($this->setting->baseline_date) return; // already locked

        $gsc = GscSetting::active();
        if (!$gsc) return;

        try {
            $period = AnalysisPeriodResolver::resolve($gsc->id, $this->setting->analysis_period_days);

            if (!$period['is_complete']) {
                Log::warning("Autopilot: cannot lock baseline — {$period['reason']}");
                return;
            }

            $stats = DB::table('gsc_daily_stats')
                ->where('gsc_setting_id', $gsc->id)
                ->whereBetween('date', [$period['date_from'], $period['date_to']])
                ->selectRaw(
                    'SUM(clicks) as clicks, SUM(impressions) as impressions,
                     SUM(clicks)/NULLIF(SUM(impressions),0) as ctr,
                     SUM(impressions*position)/NULLIF(SUM(impressions),0) as position'
                )
                ->first();

            $this->setting->update([
                'baseline_date'  => today()->toDateString(),
                'baseline_stats' => [
                    'locked_at'   => today()->toDateString(),
                    'period_from' => $period['date_from'],
                    'period_to'   => $period['date_to'],
                    'period_days' => $period['distinct_days'],
                    'clicks'      => (int)   ($stats?->clicks ?? 0),
                    'impressions' => (int)   ($stats?->impressions ?? 0),
                    'ctr'         => (float) ($stats?->ctr ?? 0),
                    'position'    => (float) ($stats?->position ?? 0),
                ],
            ]);
        } catch (\Throwable $e) {
            Log::warning("Autopilot: could not lock baseline", ['error' => $e->getMessage()]);
        }
    }

    /**
     * Deduplicate opportunities by entity_type+entity_id.
     * Returns the primary opportunity per entity (highest priority_score) and
     * a merged data map keyed by "entity_type:entity_id".
     *
     * @return array{0: Collection, 1: array<string, array{scenarios: array, queries: array}>}
     */
    private function deduplicateOpportunities(Collection $pending): array
    {
        $primaryOpps = collect();
        $mergedData  = [];

        $pending->groupBy(fn ($o) => "{$o->entity_type}:{$o->entity_id}")
            ->each(function (Collection $group) use (&$primaryOpps, &$mergedData) {
                $sorted  = $group->sortByDesc('priority_score');
                $primary = $sorted->first();
                $key     = "{$primary->entity_type}:{$primary->entity_id}";

                $mergedData[$key] = [
                    'scenarios' => $sorted->map(fn ($o) => [
                        'scenario'       => $o->scenario,
                        'opportunity_id' => $o->id,
                        'priority_score' => $o->priority_score,
                        'priority_reason'=> $o->priority_reason,
                    ])->values()->toArray(),
                    'queries' => $group->count() > 1
                        ? $group->flatMap(fn ($o) => $o->top_queries ?? [])
                                ->unique(fn ($q) => $q['query'] ?? '')
                                ->values()
                                ->take(15)
                                ->toArray()
                        : ($primary->top_queries ?? []),
                ];

                $primaryOpps->push($primary);
            });

        return [$primaryOpps->sortByDesc('priority_score'), $mergedData];
    }
}
