<?php

namespace App\Services\Autopilot;

use App\Models\AutopilotMonitoring;
use App\Models\AutopilotOptimization;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class EffectivenessMonitor
{
    // Positive: clicks +10% AND (impressions +5% OR position improved 0.5+)
    private const POSITIVE_CLICKS_DELTA      = 0.10;
    private const POSITIVE_IMPRESSIONS_DELTA = 0.05;
    private const POSITIVE_POSITION_DELTA    = 0.5; // improvement (position decrease)

    // Negative: clicks -15%, only for 28-day+ checkpoints with sufficient data
    private const NEGATIVE_CLICKS_DELTA = -0.15;

    // Minimum impressions for a statistically meaningful signal
    private const MIN_IMPRESSIONS_FOR_SIGNAL = 20;

    // GSC publication lag in days (data for day D appears ~2 days later)
    private const GSC_LAG_DAYS = 2;

    public function runCheckpoints(): int
    {
        $checked = 0;

        AutopilotMonitoring::where('status', 'monitoring')
            ->with('optimization')
            ->get()
            ->each(function (AutopilotMonitoring $m) use (&$checked) {
                try {
                    $pending = $m->pendingCheckpoints();
                    if (empty($pending)) return;

                    foreach ($pending as $days) {
                        $filled = $this->fillCheckpoint($m, $days);
                        if ($filled) $checked++;
                    }

                    $m->refresh();
                    $this->updateStatus($m);
                } catch (\Throwable $e) {
                    Log::warning("EffectivenessMonitor: checkpoint failed for monitoring #{$m->id}", [
                        'error' => $e->getMessage(),
                    ]);
                }
            });

        return $checked;
    }

    /**
     * Attempt to fill a checkpoint. Returns false and skips if GSC data has not
     * yet covered the full checkpoint window — the next monitor run will retry.
     */
    private function fillCheckpoint(AutopilotMonitoring $m, int $days): bool
    {
        $opt = $m->optimization;
        if (!$opt || !$opt->published_at) return false;

        $gscId   = $m->gsc_setting_id;
        $pageUrl = $m->page_url;

        if (!$gscId || !$pageUrl) {
            $this->writeCheckpoint($m, $days, null, null, null, null);
            return true;
        }

        $publishedAt = Carbon::parse($opt->published_at);

        // Checkpoint window: from day after publication to published_at + days,
        // minus the GSC publication lag.  This window matches the duration used
        // for the baseline (N days), enabling like-for-like comparison.
        $wFrom = $publishedAt->copy()->addDay();
        $wTo   = $publishedAt->copy()->addDays($days)->subDays(self::GSC_LAG_DAYS);

        if ($wTo->lt($wFrom)) {
            // Window is too narrow (e.g., days=1 with lag=2) — skip
            return false;
        }

        // Guard: only fill when GSC actually has data through the checkpoint window end.
        // Without this guard, we would record zeros for data that simply hasn't arrived yet.
        $lastGscDate = $this->getLastGscDate($gscId);
        if ($lastGscDate === null || $lastGscDate < $wTo->toDateString()) {
            // GSC data has not reached the checkpoint window yet — retry next run
            return false;
        }

        try {
            $row = DB::table('gsc_page_stats')
                ->where('gsc_setting_id', $gscId)
                ->where('page', $pageUrl)
                ->whereBetween('date', [$wFrom->toDateString(), $wTo->toDateString()])
                ->selectRaw(
                    'SUM(clicks) as clicks, SUM(impressions) as impressions,
                     SUM(clicks)/NULLIF(SUM(impressions),0) as ctr,
                     SUM(impressions*position)/NULLIF(SUM(impressions),0) as position'
                )
                ->first();

            // SUM() with no matching rows returns a row with all-NULL aggregates.
            // Distinguish "no data for this URL in this window" (NULL impressions)
            // from "measured, zero performance" (impressions = 0 but row exists).
            $hasData = $row !== null && $row->impressions !== null;

            $this->writeCheckpoint(
                $m, $days,
                $hasData ? (int) $row->clicks      : null,
                $hasData ? (int) $row->impressions  : null,
                $hasData ? (float) ($row->ctr ?? 0) : null,
                $hasData ? (float) ($row->position ?? 0) : null,
            );
        } catch (\Throwable $e) {
            Log::warning("EffectivenessMonitor: DB query failed for cp{$days}", ['error' => $e->getMessage()]);
            $this->writeCheckpoint($m, $days, null, null, null, null);
        }

        return true;
    }

    private function writeCheckpoint(AutopilotMonitoring $m, int $days, ?int $clicks, ?int $imps, ?float $ctr, ?float $pos): void
    {
        $m->update([
            "cp{$days}_clicks"      => $clicks,
            "cp{$days}_impressions" => $imps,
            "cp{$days}_ctr"         => $ctr,
            "cp{$days}_position"    => $pos,
            "cp{$days}_checked_at"  => now(),
        ]);
    }

    private function updateStatus(AutopilotMonitoring $m): void
    {
        // Primary decision checkpoint is cp14 (not cp7).
        // cp7 is used for early signal only — never marks a final state.
        $checkpoint = $this->mostMatureCheckpoint($m);
        if ($checkpoint === null) {
            return; // no filled checkpoints yet
        }

        ['clicks' => $cpClicks, 'impressions' => $cpImps, 'position' => $cpPos, 'days' => $cpDays] = $checkpoint;

        // No data: either GSC has no data for this URL, or the page wasn't indexed
        if ($cpImps === null) {
            $status = 'insufficient_data';
            if ($m->status !== $status) {
                $m->update(['status' => $status, 'status_updated_at' => now()]);
            }
            return;
        }

        // For the equal-duration baseline, query the N-day window BEFORE publication
        // using the same measurement method. This is more accurate than the stored
        // 28-day baseline when checking cp7 or cp14.
        $baselineForPeriod = $this->queryBaseline($m, $cpDays);
        $baseClicks = $baselineForPeriod['clicks'] ?? $m->baseline_clicks ?? 0;
        $baseImps   = $baselineForPeriod['impressions'] ?? $m->baseline_impressions ?? 0;
        $basePos    = $baselineForPeriod['position'] ?? $m->baseline_position ?? 0.0;

        // Insufficient data: not enough impressions to draw conclusions
        if ($cpImps < self::MIN_IMPRESSIONS_FOR_SIGNAL && $baseImps < self::MIN_IMPRESSIONS_FOR_SIGNAL) {
            $status = 'insufficient_data';
            if ($m->status !== $status) {
                $m->update(['status' => $status, 'status_updated_at' => now()]);
            }
            return;
        }

        $clicksDelta = $baseClicks > 0 ? ($cpClicks - $baseClicks) / $baseClicks : 0;
        $impsDelta   = $baseImps   > 0 ? ($cpImps   - $baseImps)   / $baseImps   : 0;
        $posDelta    = $basePos    > 0 ? $basePos   - $cpPos       : 0; // positive = improved

        $isPositive = $clicksDelta >= self::POSITIVE_CLICKS_DELTA
            && ($impsDelta >= self::POSITIVE_IMPRESSIONS_DELTA || $posDelta >= self::POSITIVE_POSITION_DELTA);

        // Negative decision only on cp28+ (more reliable) with sufficient data
        $isNegative = $cpDays >= 28
            && $cpImps >= self::MIN_IMPRESSIONS_FOR_SIGNAL
            && $clicksDelta <= self::NEGATIVE_CLICKS_DELTA;

        if ($isPositive) {
            $status = 'positive';
        } elseif ($isNegative) {
            $status = 'negative';
        } else {
            // cp7: always keep monitoring (too early for decisions)
            // cp14+: neutral when no clear signal
            $status = $cpDays >= 14 ? 'neutral' : 'monitoring';
        }

        if ($m->status !== $status) {
            $m->update(['status' => $status, 'status_updated_at' => now()]);
        }
    }

    /**
     * Return the most mature filled checkpoint, preferring cp14+ for final decisions.
     * cp7 is returned only when no later checkpoints exist.
     */
    private function mostMatureCheckpoint(AutopilotMonitoring $m): ?array
    {
        foreach ([56, 28, 14, 7] as $days) {
            if ($m->{"cp{$days}_checked_at"} !== null) {
                return [
                    'days'        => $days,
                    'clicks'      => $m->{"cp{$days}_clicks"},
                    'impressions' => $m->{"cp{$days}_impressions"},
                    'ctr'         => $m->{"cp{$days}_ctr"},
                    'position'    => $m->{"cp{$days}_position"},
                ];
            }
        }
        return null;
    }

    /**
     * Query the GSC page stats for the N days BEFORE publication.
     * This gives an equal-duration baseline for comparison with cpN.
     * Falls back to stored baseline when GSC data is unavailable.
     *
     * @return array{clicks:int, impressions:int, ctr:float, position:float}|null
     */
    private function queryBaseline(AutopilotMonitoring $m, int $days): ?array
    {
        $opt = $m->optimization;
        if (!$opt || !$opt->published_at || !$m->gsc_setting_id || !$m->page_url) {
            return null;
        }

        try {
            $publishedAt = Carbon::parse($opt->published_at);
            $bTo   = $publishedAt->copy()->subDay();
            $bFrom = $bTo->copy()->subDays($days - 1);

            $row = DB::table('gsc_page_stats')
                ->where('gsc_setting_id', $m->gsc_setting_id)
                ->where('page', $m->page_url)
                ->whereBetween('date', [$bFrom->toDateString(), $bTo->toDateString()])
                ->selectRaw(
                    'SUM(clicks) as clicks, SUM(impressions) as impressions,
                     SUM(clicks)/NULLIF(SUM(impressions),0) as ctr,
                     SUM(impressions*position)/NULLIF(SUM(impressions),0) as position'
                )
                ->first();

            if ($row === null || $row->impressions === null) {
                return null;
            }

            return [
                'clicks'      => (int)   $row->clicks,
                'impressions' => (int)   $row->impressions,
                'ctr'         => (float) ($row->ctr ?? 0),
                'position'    => (float) ($row->position ?? 0),
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Get the most recent date for which GSC data exists.
     * Returns null when no data is available.
     */
    private function getLastGscDate(int $gscId): ?string
    {
        try {
            return DB::table('gsc_daily_stats')
                ->where('gsc_setting_id', $gscId)
                ->max('date');
        } catch (\Throwable) {
            return null;
        }
    }

    /** Generate scaling recommendations based on monitoring results. */
    public function buildScalingRecommendations(): array
    {
        $monitored = AutopilotMonitoring::whereIn('status', ['monitoring', 'positive', 'neutral', 'negative', 'insufficient_data'])->count();
        $positive  = AutopilotMonitoring::where('status', 'positive')->count();
        $negative  = AutopilotMonitoring::where('status', 'negative')->count();

        if ($monitored === 0) {
            return ['Недостаточно данных для рекомендаций по масштабированию.'];
        }

        // Only use records with cp14 or better for scaling decisions
        $mature = AutopilotMonitoring::whereNotNull('cp14_checked_at')
            ->whereIn('status', ['positive', 'neutral', 'negative'])
            ->count();

        if ($mature === 0) {
            return ['Ожидание 14-дневных данных для рекомендаций по масштабированию.'];
        }

        $positivePct     = round($positive / max($mature, 1) * 100);
        $recommendations = [];

        if ($positive >= 3 && $positivePct >= 60) {
            $recommendations[] = "✓ Положительная динамика у {$positivePct}% оптимизированных страниц (cp14+) — рассмотрите увеличение лимита (max_pages_per_day).";
            $recommendations[] = "✓ Рассмотрите активацию дополнительной модели (ai_quality_model_enabled) для страниц с высоким трафиком.";
        } elseif ($negative > $positive) {
            $recommendations[] = "⚠ Больше страниц с отрицательной динамикой ({$negative}) чем с положительной ({$positive}) — не рекомендуется увеличивать масштаб.";
            $recommendations[] = "⚠ Пересмотрите пороги анализа (min_impressions_low_ctr, ctr_low_threshold) и промпт автопилота.";
        } else {
            $recommendations[] = "→ Нейтральный результат — сохраните текущие настройки, дождитесь 28/56-дневных данных.";
        }

        return $recommendations;
    }

    /**
     * Update all monitoring records (called from scheduled effectiveness monitor).
     */
    public function updateAll(): int
    {
        return $this->runCheckpoints();
    }
}
