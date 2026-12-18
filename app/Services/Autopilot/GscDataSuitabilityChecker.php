<?php

namespace App\Services\Autopilot;

use App\Models\GscSetting;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class GscDataSuitabilityChecker
{
    /** Minimum days of data required for the analysis to be meaningful. */
    private const MIN_DAYS = 28;

    /**
     * Returns a structured suitability report.
     *
     * @return array{
     *   is_suitable: bool,
     *   blocking_issues: string[],
     *   warnings: string[],
     *   data_ranges: array<string, array{min_date: string|null, max_date: string|null, row_count: int}>,
     *   entity_mapping: array{total_pages: int, mapped_pages: int, mapping_pct: float},
     *   no_previous_period_explanation: string|null,
     *   recommended_analysis_days: int,
     * }
     */
    public function check(?GscSetting $setting): array
    {
        $blocking = [];
        $warnings = [];

        if (!$setting) {
            return $this->buildReport(false, ['GSC не настроен — нет активного подключения.'], [], [], [], null, 28);
        }

        $ranges          = $this->checkDataRanges($setting->id);
        $entityMapping   = $this->checkEntityMapping($setting->id);
        $noDataExplanation = null;

        // Blocking: active sync in progress
        $activeSyncError = $this->checkActiveSyncRunning($setting->id);
        if ($activeSyncError) {
            $blocking[] = $activeSyncError;
        }

        // Blocking: last incremental sync failed without recovery
        if (empty($blocking)) {
            $failedSyncError = $this->checkLastSyncFailed($setting->id);
            if ($failedSyncError) {
                $blocking[] = $failedSyncError;
            }
        }

        // Blocking: no data at all
        $dailyRange = $ranges['gsc_daily_stats'];
        if ($dailyRange['row_count'] === 0) {
            $blocking[] = 'gsc_daily_stats пуста — необходимо выполнить синхронизацию GSC.';
        }

        $pageRange = $ranges['gsc_page_stats'];
        if ($pageRange['row_count'] === 0) {
            $blocking[] = 'gsc_page_stats пуста — данные по страницам отсутствуют. Выполните полный импорт.';
        }

        if (!empty($blocking)) {
            return $this->buildReport(false, $blocking, $warnings, $ranges, $entityMapping, null, 28);
        }

        // Blocking: data stale (GSC lag > MAX_STALENESS_DAYS)
        $stalenessError = $this->checkDataStaleness($dailyRange['max_date']);
        if ($stalenessError) {
            $blocking[] = $stalenessError;
            return $this->buildReport(false, $blocking, $warnings, $ranges, $entityMapping, null, 28);
        }

        // Blocking: analysis period incomplete (uses AnalysisPeriodResolver)
        $period = AnalysisPeriodResolver::resolve($setting->id, self::MIN_DAYS);
        if (!$period['is_complete']) {
            $blocking[] = "Период анализа неполный: {$period['reason']}";
            return $this->buildReport(false, $blocking, $warnings, $ranges, $entityMapping, null, 28);
        }

        // Warn if entity mapping is very low
        if ($entityMapping['mapping_pct'] < 30 && $entityMapping['total_pages'] > 10) {
            $warnings[] = "Только {$entityMapping['mapping_pct']}% страниц GSC сопоставлены с товарами/категориями. "
                        . 'Проверьте GscUrlResolver или URL-слаги в каталоге.';
        }

        // Warn if no page-query stats
        if ($ranges['gsc_page_query_stats']['row_count'] === 0) {
            $warnings[] = 'gsc_page_query_stats пуста — анализ запросов по страницам недоступен (Сценарий C).';
        }

        // Explain "no previous period data" issue — common after initial sync
        $maxDate       = $dailyRange['max_date'];
        $minDate       = $dailyRange['min_date'];
        $availableDays = $minDate && $maxDate
            ? (int) Carbon::parse($minDate)->diffInDays(Carbon::parse($maxDate)) + 1
            : 0;

        $analysisWindow = self::MIN_DAYS;

        if ($availableDays < 56) {
            $prevFrom = Carbon::parse($maxDate)->subDays($analysisWindow * 2 - 1);
            $prevTo   = Carbon::parse($maxDate)->subDays($analysisWindow);

            $prevCount = DB::table('gsc_daily_stats')
                ->where('gsc_setting_id', $setting->id)
                ->whereBetween('date', [$prevFrom->toDateString(), $prevTo->toDateString()])
                ->count();

            if ($prevCount === 0) {
                $noDataExplanation = "Предыдущий период ({$prevFrom->format('d.m.Y')} — {$prevTo->format('d.m.Y')}) "
                    . "находится вне диапазона данных GSC ({$minDate} — {$maxDate}). "
                    . "KPI «Предыдущий период» пуст — это ожидаемо для сайта с историей данных < 56 дн.";
                $warnings[] = $noDataExplanation;
            }
        }

        $recommendedDays = min($availableDays - 1, 90);

        return $this->buildReport(
            true, $blocking, $warnings, $ranges, $entityMapping,
            $noDataExplanation,
            min($recommendedDays, 28)
        );
    }

    private function checkDataRanges(int $settingId): array
    {
        $tables = [
            'gsc_daily_stats',
            'gsc_page_stats',
            'gsc_query_stats',
            'gsc_page_query_stats',
        ];

        $result = [];
        foreach ($tables as $table) {
            try {
                $row = DB::table($table)
                    ->where('gsc_setting_id', $settingId)
                    ->selectRaw('MIN(date) as min_date, MAX(date) as max_date, COUNT(*) as row_count')
                    ->first();

                $result[$table] = [
                    'min_date'  => $row?->min_date,
                    'max_date'  => $row?->max_date,
                    'row_count' => (int) ($row?->row_count ?? 0),
                ];
            } catch (\Throwable) {
                $result[$table] = ['min_date' => null, 'max_date' => null, 'row_count' => 0];
            }
        }

        return $result;
    }

    private function checkEntityMapping(int $settingId): array
    {
        try {
            $total  = (int) DB::table('gsc_page_stats')
                ->where('gsc_setting_id', $settingId)
                ->distinct('page')
                ->count('page');

            $mapped = (int) DB::table('gsc_page_stats')
                ->where('gsc_setting_id', $settingId)
                ->whereIn('entity_type', ['product', 'category'])
                ->distinct('page')
                ->count('page');

            $pct = $total > 0 ? round($mapped / $total * 100, 1) : 0.0;

            return ['total_pages' => $total, 'mapped_pages' => $mapped, 'mapping_pct' => $pct];
        } catch (\Throwable) {
            return ['total_pages' => 0, 'mapped_pages' => 0, 'mapping_pct' => 0.0];
        }
    }

    private function checkActiveSyncRunning(int $settingId): ?string
    {
        try {
            $twoHoursAgo = Carbon::now()->subHours(2);
            $running = DB::table('gsc_sync_logs')
                ->where('gsc_setting_id', $settingId)
                ->where('type', 'incremental')
                ->where('status', 'running')
                ->where('started_at', '>=', $twoHoursAgo)
                ->exists();

            if ($running) {
                return 'Синхронизация GSC выполняется в данный момент — повторите через несколько минут.';
            }
        } catch (\Throwable) {}

        return null;
    }

    private function checkLastSyncFailed(int $settingId): ?string
    {
        try {
            $last = DB::table('gsc_sync_logs')
                ->where('gsc_setting_id', $settingId)
                ->whereIn('type', ['incremental', 'initial'])
                ->orderByDesc('started_at')
                ->select(['status', 'started_at', 'error_message'])
                ->first();

            if (!$last) return null;

            if (!in_array($last->status, ['failed', 'interrupted'], true)) {
                return null;
            }

            // Check if there was a successful sync AFTER this failure
            $recovered = DB::table('gsc_sync_logs')
                ->where('gsc_setting_id', $settingId)
                ->whereIn('type', ['incremental', 'initial'])
                ->where('status', 'completed')
                ->where('started_at', '>', $last->started_at)
                ->exists();

            if (!$recovered) {
                $errShort = mb_substr($last->error_message ?? '', 0, 120);
                $when     = Carbon::parse($last->started_at)->format('d.m.Y H:i');
                return "Последняя синхронизация GSC завершилась с ошибкой ({$when}): {$errShort}. "
                     . 'Выполните синхронизацию повторно перед запуском автопилота.';
            }
        } catch (\Throwable) {}

        return null;
    }

    private function checkDataStaleness(?string $maxDate): ?string
    {
        if (!$maxDate) return null;

        try {
            $lagDays = (int) Carbon::parse($maxDate)->diffInDays(Carbon::today());
            if ($lagDays > AnalysisPeriodResolver::MAX_STALENESS_DAYS) {
                return "Данные GSC устарели: последняя запись {$maxDate} ({$lagDays} дн. назад). "
                     . 'Допустимый лаг: ' . AnalysisPeriodResolver::MAX_STALENESS_DAYS . ' дн. '
                     . 'Выполните синхронизацию GSC.';
            }
        } catch (\Throwable) {}

        return null;
    }

    private function buildReport(
        bool    $isSuitable,
        array   $blocking,
        array   $warnings,
        array   $ranges,
        array   $entityMapping,
        ?string $noPreviousExplanation,
        int     $recommendedDays,
    ): array {
        return [
            'is_suitable'                   => $isSuitable,
            'blocking_issues'               => $blocking,
            'warnings'                      => $warnings,
            'data_ranges'                   => $ranges,
            'entity_mapping'                => $entityMapping,
            'no_previous_period_explanation'=> $noPreviousExplanation,
            'recommended_analysis_days'     => $recommendedDays,
        ];
    }
}
