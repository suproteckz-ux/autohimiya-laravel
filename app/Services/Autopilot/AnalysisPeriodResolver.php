<?php

namespace App\Services\Autopilot;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Single source of truth for the GSC analysis window.
 *
 * Uses MAX(gsc_daily_stats.date) as the anchor rather than today()-2 to avoid
 * treating a GSC publication lag as missing data.
 *
 * Shared by: SeoOpportunityAnalyzer, AutopilotOrchestrator (baseline),
 *            GscDataSuitabilityChecker, WeeklyReportExporter.
 */
class AnalysisPeriodResolver
{
    /**
     * Maximum days a GSC date can lag behind today before data is considered stale.
     * Google typically publishes stats 2-3 days late; 5 days is the allowed ceiling.
     */
    public const MAX_STALENESS_DAYS = 5;

    /**
     * Resolve the analysis period for the given GSC setting.
     *
     * @param int $gscSettingId
     * @param int $analysisDays  Configured analysis_period_days (default 28)
     *
     * @return array{
     *   date_from: string|null,
     *   date_to:   string|null,
     *   distinct_days: int,
     *   is_complete:   bool,
     *   reason:        string|null,
     * }
     */
    public static function resolve(int $gscSettingId, int $analysisDays = 28): array
    {
        $lastDate = DB::table('gsc_daily_stats')
            ->where('gsc_setting_id', $gscSettingId)
            ->max('date');

        if (!$lastDate) {
            return self::incomplete(null, null, 0, 'gsc_daily_stats пуста.');
        }

        $dateTo   = Carbon::parse($lastDate);
        $dateFrom = $dateTo->copy()->subDays($analysisDays - 1);

        $distinctDays = (int) DB::table('gsc_daily_stats')
            ->where('gsc_setting_id', $gscSettingId)
            ->whereBetween('date', [$dateFrom->toDateString(), $dateTo->toDateString()])
            ->distinct('date')
            ->count('date');

        $isComplete = $distinctDays >= $analysisDays;
        $reason     = $isComplete ? null
            : "Только {$distinctDays} из {$analysisDays} дней в периоде "
              . "{$dateFrom->toDateString()} — {$dateTo->toDateString()}.";

        return [
            'date_from'    => $dateFrom->toDateString(),
            'date_to'      => $dateTo->toDateString(),
            'distinct_days'=> $distinctDays,
            'is_complete'  => $isComplete,
            'reason'       => $reason,
        ];
    }

    private static function incomplete(?string $from, ?string $to, int $days, string $reason): array
    {
        return [
            'date_from'    => $from,
            'date_to'      => $to,
            'distinct_days'=> $days,
            'is_complete'  => false,
            'reason'       => $reason,
        ];
    }
}
