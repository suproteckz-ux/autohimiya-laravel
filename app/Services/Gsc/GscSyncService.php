<?php

namespace App\Services\Gsc;

use App\Models\GscSetting;
use App\Models\GscSyncLog;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Imports Search Console data for a configured property.
 * Supports initial import (up to 16 months) and incremental (last N days).
 *
 * Architecture note:
 *   syncDaily / syncCountries / syncDevices — small result sets, still use fetchAllRows().
 *   syncPages / syncQueries / syncPageQueries — day-by-day via syncForDateRange():
 *     * avoids the GSC API's ~25000-row aggregate cap for multi-dimension queries
 *     * keeps peak memory bounded at pageSize rows per iteration
 *   Recovery commands (gsc:sync-page-stats, gsc:sync-query-stats, gsc:sync-page-queries)
 *   add checkpoint support so an interrupted import can resume from the last good day.
 */
class GscSyncService
{
    private const GSC_MAX_MONTHS   = 16;
    private const INCREMENTAL_DAYS = 5;
    private const ROW_LIMIT        = 25000;
    private const LOCK_TTL         = 7200; // 2 hours — for direct / CLI invocations
    // Queue jobs use JOB_LOCK_TTL so the lock expires between job timeout and retry_after:
    //   timeout = 280s  <  JOB_LOCK_TTL = 330s  <  retry_after = 360s
    // This lets the next retry re-acquire the lock and continue from checkpoint.
    private const JOB_LOCK_TTL     = 330;

    // Shared page-streaming constants (pages, queries, page×query)
    private const PQ_PAGE_SIZE   = 1000;   // GSC API rows per single-day request
    private const PQ_UPSERT_SIZE = 500;    // DB upsert batch size
    private const PQ_CKPT_TTL    = 2592000; // 30 days in seconds

    public function __construct(
        private GscApiClient $api,
        private GscUrlResolver $urlResolver,
    ) {}

    // ─── Public entry points ───────────────────────────────────────────

    public function runInitialSync(GscSetting $setting, int $months = self::GSC_MAX_MONTHS): GscSyncLog
    {
        $dateTo   = Carbon::today()->subDays(2)->toDateString();
        $dateFrom = Carbon::today()->subMonths($months)->toDateString();

        return $this->runSync($setting, $dateFrom, $dateTo, 'initial');
    }

    public function runIncrementalSync(GscSetting $setting): GscSyncLog
    {
        $dateTo   = Carbon::today()->subDays(2)->toDateString();
        $dateFrom = Carbon::today()->subDays(self::INCREMENTAL_DAYS)->toDateString();

        return $this->runSync($setting, $dateFrom, $dateTo, 'incremental');
    }

    /**
     * Standalone page×query sync — memory-safe day-by-day import with resumable checkpoint.
     *
     * @param bool     $resume    When true, resumes from the last saved checkpoint
     * @param callable $progress  fn(string $date, int $daySaved, int $totalSaved, int $peakMem): void
     */
    /**
     * Route a single named dimension to a standalone sync using JOB_LOCK_TTL (330 s).
     * Called from SyncGscDimensionJob so the lock expires before retry_after (360 s),
     * allowing the next attempt to re-acquire it and resume from checkpoint.
     *
     * Supports all 6 dimensions. daily / country / device are small batch syncs
     * (< 30 s, no checkpoint). page / query / page_query use day-by-day checkpoints.
     */
    public function runDimensionSync(
        GscSetting $setting,
        string     $dim,
        int        $months = self::GSC_MAX_MONTHS,
        bool       $resume = true,
    ): ?GscSyncLog {
        $ps   = self::PQ_PAGE_SIZE;
        $jTtl = self::JOB_LOCK_TTL;

        return match ($dim) {
            'page' => $this->runStandaloneSync(
                $setting, $months, $ps, $resume, null,
                type:    'page_stats',
                lockKey: 'gsc_ps_sync_' . $setting->id,
                ckptKey: $this->psCheckpointKey($setting->id),
                syncFn:  fn ($f, $t) => $this->syncPages($setting, $f, $t, $ps, null, useCheckpoint: true),
                lockTtl: $jTtl,
            ),
            'query' => $this->runStandaloneSync(
                $setting, $months, $ps, $resume, null,
                type:    'query_stats',
                lockKey: 'gsc_qs_sync_' . $setting->id,
                ckptKey: $this->qsCheckpointKey($setting->id),
                syncFn:  fn ($f, $t) => $this->syncQueries($setting, $f, $t, $ps, null, useCheckpoint: true),
                lockTtl: $jTtl,
            ),
            'page_query' => $this->runStandaloneSync(
                $setting, $months, $ps, $resume, null,
                type:    'page_query',
                lockKey: 'gsc_pq_sync_' . $setting->id,
                ckptKey: $this->pqCheckpointKey($setting->id),
                syncFn:  fn ($f, $t) => $this->syncPageQueries($setting, $f, $t, $ps, null, useCheckpoint: true),
                lockTtl: $jTtl,
            ),
            // daily / country / device: small batch, no checkpoint, always full re-sync
            'daily' => $this->runStandaloneSync(
                $setting, $months, $ps, false, null,
                type:    'daily',
                lockKey: 'gsc_daily_sync_' . $setting->id,
                ckptKey: '',
                syncFn:  fn ($f, $t) => $this->syncDaily($setting, $f, $t),
                lockTtl: $jTtl,
            ),
            'country' => $this->runStandaloneSync(
                $setting, $months, $ps, false, null,
                type:    'country',
                lockKey: 'gsc_country_sync_' . $setting->id,
                ckptKey: '',
                syncFn:  fn ($f, $t) => $this->syncCountries($setting, $f, $t),
                lockTtl: $jTtl,
            ),
            'device' => $this->runStandaloneSync(
                $setting, $months, $ps, false, null,
                type:    'device',
                lockKey: 'gsc_device_sync_' . $setting->id,
                ckptKey: '',
                syncFn:  fn ($f, $t) => $this->syncDevices($setting, $f, $t),
                lockTtl: $jTtl,
            ),
            default => null,
        };
    }

    public function runPageQuerySync(
        GscSetting $setting,
        int $months = self::GSC_MAX_MONTHS,
        int $pageSize = self::PQ_PAGE_SIZE,
        bool $resume = true,
        ?callable $progress = null,
    ): GscSyncLog {
        return $this->runStandaloneSync(
            $setting, $months, $pageSize, $resume, $progress,
            type:    'page_query',
            lockKey: 'gsc_pq_sync_' . $setting->id,
            ckptKey: $this->pqCheckpointKey($setting->id),
            syncFn:  fn ($dtFrom, $dtTo) =>
                $this->syncPageQueries($setting, $dtFrom, $dtTo, $pageSize, $progress, useCheckpoint: true),
        );
    }

    /**
     * Standalone page-stats sync — memory-safe day-by-day import with resumable checkpoint.
     * Use after the initial sync captured only 25000 rows due to the API aggregate cap.
     */
    public function runPageStatsSync(
        GscSetting $setting,
        int $months = self::GSC_MAX_MONTHS,
        int $pageSize = self::PQ_PAGE_SIZE,
        bool $resume = true,
        ?callable $progress = null,
    ): GscSyncLog {
        return $this->runStandaloneSync(
            $setting, $months, $pageSize, $resume, $progress,
            type:    'page_stats',
            lockKey: 'gsc_ps_sync_' . $setting->id,
            ckptKey: $this->psCheckpointKey($setting->id),
            syncFn:  fn ($dtFrom, $dtTo) =>
                $this->syncPages($setting, $dtFrom, $dtTo, $pageSize, $progress, useCheckpoint: true),
        );
    }

    /**
     * Standalone query-stats sync — memory-safe day-by-day import with resumable checkpoint.
     * Use after the initial sync captured only 25000 rows due to the API aggregate cap.
     */
    public function runQueryStatsSync(
        GscSetting $setting,
        int $months = self::GSC_MAX_MONTHS,
        int $pageSize = self::PQ_PAGE_SIZE,
        bool $resume = true,
        ?callable $progress = null,
    ): GscSyncLog {
        return $this->runStandaloneSync(
            $setting, $months, $pageSize, $resume, $progress,
            type:    'query_stats',
            lockKey: 'gsc_qs_sync_' . $setting->id,
            ckptKey: $this->qsCheckpointKey($setting->id),
            syncFn:  fn ($dtFrom, $dtTo) =>
                $this->syncQueries($setting, $dtFrom, $dtTo, $pageSize, $progress, useCheckpoint: true),
        );
    }

    /**
     * Re-resolve entity_type / entity_id for existing gsc_page_stats rows where
     * entity_type IS NULL.  Pure DB operation — no GSC API calls.
     *
     * @param callable $progress fn(int $processed, int $updated): void
     */
    public function remapEntities(GscSetting $setting, ?callable $progress = null): int
    {
        $updated = 0;
        $offset  = 0;
        $chunk   = 500;

        do {
            $rows = DB::table('gsc_page_stats')
                ->where('gsc_setting_id', $setting->id)
                ->whereNull('entity_type')
                ->select(['id', 'page'])
                ->orderBy('id')
                ->offset($offset)
                ->limit($chunk)
                ->get();

            foreach ($rows as $row) {
                try {
                    $entity = $this->urlResolver->resolve($row->page);
                } catch (\Throwable) {
                    $entity = ['entity_type' => null, 'entity_id' => null];
                }

                if ($entity['entity_type'] !== null) {
                    DB::table('gsc_page_stats')
                        ->where('id', $row->id)
                        ->update([
                            'entity_type' => $entity['entity_type'],
                            'entity_id'   => $entity['entity_id'],
                            'updated_at'  => now(),
                        ]);
                    $updated++;
                }
            }

            $offset += $chunk;

            if ($progress !== null) {
                $progress($offset, $updated);
            }

        } while ($rows->count() === $chunk);

        return $updated;
    }

    // Dimension job types that run in queue with JOB_LOCK_TTL (330 s).
    // A killed job leaves its log status=running; use a shorter threshold so
    // the stale record is caught within 2 retries (~720 s) instead of 7200 s.
    private const DIMENSION_TYPES = ['page_stats', 'query_stats', 'page_query', 'daily', 'country', 'device'];

    // Stale threshold for dimension jobs: JOB_LOCK_TTL + 180 s safety margin.
    private const DIM_STALE_TTL = self::JOB_LOCK_TTL + 180; // 330 + 180 = 510 s

    /**
     * Mark "running" sync logs that have exceeded their type-appropriate timeout as "interrupted".
     * Dimension jobs (page_stats, query_stats, page_query, daily, country, device) use
     * DIM_STALE_TTL (510 s); initial/incremental batch syncs use LOCK_TTL (7200 s).
     * Returns the total number of logs marked.
     */
    public function markStaleSyncLogs(GscSetting $setting): int
    {
        $base = DB::table('gsc_sync_logs')
            ->where('gsc_setting_id', $setting->id)
            ->where('status', 'running');

        $dimCount = (clone $base)
            ->whereIn('type', self::DIMENSION_TYPES)
            ->where('started_at', '<', now()->subSeconds(self::DIM_STALE_TTL))
            ->update([
                'status'        => 'interrupted',
                'completed_at'  => now(),
                'error_message' => 'Прервано (задание не завершилось за ' . self::DIM_STALE_TTL . ' с — OOM или timeout очереди)',
            ]);

        $batchCount = (clone $base)
            ->whereNotIn('type', self::DIMENSION_TYPES)
            ->where('started_at', '<', now()->subSeconds(self::LOCK_TTL))
            ->update([
                'status'        => 'interrupted',
                'completed_at'  => now(),
                'error_message' => 'Прервано (процесс не завершился за ' . self::LOCK_TTL . ' с — OOM или timeout)',
            ]);

        return $dimCount + $batchCount;
    }

    // ─── Checkpoint key helpers ────────────────────────────────────────

    private function pqCheckpointKey(int $settingId): string { return "gsc_pq_ckpt_{$settingId}"; }
    private function psCheckpointKey(int $settingId): string { return "gsc_ps_ckpt_{$settingId}"; }
    private function qsCheckpointKey(int $settingId): string { return "gsc_qs_ckpt_{$settingId}"; }

    // ─── Core sync orchestration ───────────────────────────────────────

    private function runSync(GscSetting $setting, string $dateFrom, string $dateTo, string $type): GscSyncLog
    {
        $this->markStaleSyncLogs($setting);

        $lock = Cache::lock('gsc_sync_' . $setting->id, self::LOCK_TTL);

        if (!$lock->get()) {
            return GscSyncLog::create([
                'gsc_setting_id' => $setting->id,
                'type'           => $type,
                'status'         => 'failed',
                'date_from'      => $dateFrom,
                'date_to'        => $dateTo,
                'started_at'     => now(),
                'completed_at'   => now(),
                'error_message'  => 'Синхронизация уже выполняется для этого GSC-ресурса',
            ]);
        }

        $log = GscSyncLog::create([
            'gsc_setting_id' => $setting->id,
            'type'           => $type,
            'status'         => 'running',
            'date_from'      => $dateFrom,
            'date_to'        => $dateTo,
            'started_at'     => now(),
        ]);

        try {
            $rows = 0;
            $rows += $this->syncDaily($setting, $dateFrom, $dateTo);
            $rows += $this->syncPages($setting, $dateFrom, $dateTo);
            $rows += $this->syncQueries($setting, $dateFrom, $dateTo);
            $rows += $this->syncCountries($setting, $dateFrom, $dateTo);
            $rows += $this->syncDevices($setting, $dateFrom, $dateTo);
            $rows += $this->syncPageQueries($setting, $dateFrom, $dateTo);

            $log->update([
                'status'        => 'completed',
                'rows_imported' => $rows,
                'completed_at'  => now(),
            ]);

            $setting->update(['last_sync_at' => now()]);

        } catch (\Throwable $e) {
            Log::error('GSC sync failed', ['setting_id' => $setting->id, 'error' => $e->getMessage()]);
            $log->update([
                'status'        => 'failed',
                'error_message' => $e->getMessage(),
                'completed_at'  => now(),
            ]);
        } finally {
            $lock->release();
        }

        return $log->fresh();
    }

    /**
     * Shared runner for standalone recovery syncs (page_stats, query_stats, page_query).
     * Handles locking, checkpoint clearing on reset, log creation, and error handling.
     */
    private function runStandaloneSync(
        GscSetting $setting,
        int $months,
        int $pageSize,
        bool $resume,
        ?callable $progress,
        string $type,
        string $lockKey,
        string $ckptKey,
        callable $syncFn,
        int $lockTtl = self::LOCK_TTL,
    ): GscSyncLog {
        $dateTo   = Carbon::today()->subDays(2)->toDateString();
        $dateFrom = Carbon::today()->subMonths($months)->toDateString();

        $this->markStaleSyncLogs($setting);

        $lock = Cache::lock($lockKey, $lockTtl);
        if (!$lock->get()) {
            return GscSyncLog::create([
                'gsc_setting_id' => $setting->id,
                'type'           => $type,
                'status'         => 'failed',
                'date_from'      => $dateFrom,
                'date_to'        => $dateTo,
                'started_at'     => now(),
                'completed_at'   => now(),
                'error_message'  => "{$type} sync already running",
            ]);
        }

        if (!$resume) {
            Cache::forget($ckptKey);
        }

        $log = GscSyncLog::create([
            'gsc_setting_id' => $setting->id,
            'type'           => $type,
            'status'         => 'running',
            'date_from'      => $dateFrom,
            'date_to'        => $dateTo,
            'started_at'     => now(),
        ]);

        try {
            $rows = $syncFn($dateFrom, $dateTo);
            $log->update(['status' => 'completed', 'rows_imported' => $rows, 'completed_at' => now()]);
            // last_sync_at is NOT updated here — standalone dimension syncs are partial.
            // Only runInitialSync / runIncrementalSync (which sync all 6 dimensions) update it.
        } catch (\Throwable $e) {
            Log::error("GSC {$type} sync failed", ['error' => $e->getMessage()]);
            $log->update(['status' => 'failed', 'error_message' => $e->getMessage(), 'completed_at' => now()]);
        } finally {
            $lock->release();
        }

        return $log->fresh();
    }

    // ─── Generic day-by-day streaming helpers ─────────────────────────

    /**
     * Streams all API rows for a single calendar day.
     * Paginates within the day until an incomplete page is returned.
     * Each page is processed immediately and freed — memory stays bounded at $pageSize rows.
     *
     * @param callable $processPage fn(array $rows): int — upserts rows, returns count
     */
    private function syncForDate(
        GscSetting $setting,
        string     $date,
        array      $dimensions,
        callable   $processPage,
        int        $pageSize,
    ): int {
        $startRow  = 0;
        $count     = 0;
        $pageCount = 0;

        do {
            $result    = $this->api->querySearchAnalytics($setting, [
                'startDate'  => $date,
                'endDate'    => $date,
                'dimensions' => $dimensions,
                'rowLimit'   => $pageSize,
                'startRow'   => $startRow,
            ]);

            $rows      = $result['rows'] ?? [];
            $pageCount = count($rows);

            if ($pageCount > 0) {
                $count += $processPage($rows);
            }

            unset($rows, $result);
            $startRow += $pageCount;

        } while ($pageCount === $pageSize);

        return $count;
    }

    /**
     * Day-by-day coordinator over a date range.
     * Each day is handled by syncForDate(); memory stays bounded at $pageSize rows.
     * When $useCheckpoint is true, saves the last processed date to cache after each day
     * so an interrupted import can resume from the last good day.
     *
     * @param callable $processPage fn(array $rows): int — passed through to syncForDate()
     */
    private function syncForDateRange(
        GscSetting $setting,
        string     $dateFrom,
        string     $dateTo,
        array      $dimensions,
        callable   $processPage,
        int        $pageSize = self::PQ_PAGE_SIZE,
        ?callable  $progress = null,
        bool       $useCheckpoint = false,
        string     $ckptKey = '',
    ): int {
        $current    = Carbon::parse($dateFrom);
        $end        = Carbon::parse($dateTo);
        $totalCount = 0;

        if ($useCheckpoint && $ckptKey) {
            $checkpoint = Cache::get($ckptKey);
            if ($checkpoint !== null) {
                $ckptDate = Carbon::parse($checkpoint);
                if ($ckptDate->gte($end)) {
                    return 0; // entire range already processed
                }
                if ($ckptDate->gte($current)) {
                    $current = $ckptDate->copy()->addDay();
                }
            }
        }

        while ($current->lte($end)) {
            $date     = $current->toDateString();
            $dayCount = $this->syncForDate($setting, $date, $dimensions, $processPage, $pageSize);
            $totalCount += $dayCount;

            if ($useCheckpoint && $ckptKey) {
                Cache::put($ckptKey, $date, self::PQ_CKPT_TTL);
            }

            if ($progress !== null) {
                $progress($date, $dayCount, $totalCount, memory_get_peak_usage(true));
            }

            $current->addDay();
        }

        if ($useCheckpoint && $ckptKey) {
            Cache::forget($ckptKey);
        }

        return $totalCount;
    }

    // ─── Per-dimension sync methods ────────────────────────────────────

    /**
     * Daily aggregate — small result set (≤ 486 rows for 16 months); fetchAllRows() is safe.
     */
    private function syncDaily(GscSetting $setting, string $dateFrom, string $dateTo): int
    {
        $rows = $this->fetchAllRows($setting, [
            'startDate'  => $dateFrom,
            'endDate'    => $dateTo,
            'dimensions' => ['date'],
            'rowLimit'   => self::ROW_LIMIT,
        ]);

        $count = 0;
        foreach ($rows as $row) {
            DB::table('gsc_daily_stats')->upsert([
                'gsc_setting_id' => $setting->id,
                'date'           => $row['keys'][0],
                'clicks'         => (int) $row['clicks'],
                'impressions'    => (int) $row['impressions'],
                'ctr'            => (float) $row['ctr'],
                'position'       => (float) $row['position'],
                'created_at'     => now(),
                'updated_at'     => now(),
            ], ['gsc_setting_id', 'date'], ['clicks', 'impressions', 'ctr', 'position', 'updated_at']);
            $count++;
        }
        return $count;
    }

    /**
     * Page stats — day-by-day to avoid the 25000-row API aggregate cap.
     * When $useCheckpoint=true (standalone recovery), saves a checkpoint after each day.
     */
    private function syncPages(
        GscSetting $setting,
        string     $dateFrom,
        string     $dateTo,
        int        $pageSize = self::PQ_PAGE_SIZE,
        ?callable  $progress = null,
        bool       $useCheckpoint = false,
    ): int {
        return $this->syncForDateRange(
            $setting, $dateFrom, $dateTo,
            ['date', 'page'],
            function (array $rows) use ($setting): int {
                $batch = [];
                foreach ($rows as $row) {
                    [$date, $page] = $row['keys'];
                    try {
                        $entity = $this->urlResolver->resolve($page);
                    } catch (\Throwable) {
                        $entity = ['entity_type' => null, 'entity_id' => null];
                    }
                    $batch[] = [
                        'gsc_setting_id' => $setting->id,
                        'date'           => $date,
                        'page'           => substr($page, 0, 700),
                        'clicks'         => (int) $row['clicks'],
                        'impressions'    => (int) $row['impressions'],
                        'ctr'            => (float) $row['ctr'],
                        'position'       => (float) $row['position'],
                        'entity_type'    => $entity['entity_type'],
                        'entity_id'      => $entity['entity_id'],
                        'created_at'     => now(),
                        'updated_at'     => now(),
                    ];
                }
                foreach (array_chunk($batch, self::PQ_UPSERT_SIZE) as $chunk) {
                    DB::table('gsc_page_stats')->upsert(
                        $chunk,
                        ['gsc_setting_id', 'date', 'page'],
                        ['clicks', 'impressions', 'ctr', 'position', 'entity_type', 'entity_id', 'updated_at'],
                    );
                }
                unset($batch);
                return count($rows);
            },
            $pageSize, $progress, $useCheckpoint,
            $useCheckpoint ? $this->psCheckpointKey($setting->id) : '',
        );
    }

    /**
     * Query stats — day-by-day to avoid the 25000-row API aggregate cap.
     * When $useCheckpoint=true (standalone recovery), saves a checkpoint after each day.
     */
    private function syncQueries(
        GscSetting $setting,
        string     $dateFrom,
        string     $dateTo,
        int        $pageSize = self::PQ_PAGE_SIZE,
        ?callable  $progress = null,
        bool       $useCheckpoint = false,
    ): int {
        return $this->syncForDateRange(
            $setting, $dateFrom, $dateTo,
            ['date', 'query'],
            function (array $rows) use ($setting): int {
                $batch = [];
                foreach ($rows as $row) {
                    [$date, $query] = $row['keys'];
                    $batch[] = [
                        'gsc_setting_id' => $setting->id,
                        'date'           => $date,
                        'query'          => substr($query, 0, 700),
                        'clicks'         => (int) $row['clicks'],
                        'impressions'    => (int) $row['impressions'],
                        'ctr'            => (float) $row['ctr'],
                        'position'       => (float) $row['position'],
                        'created_at'     => now(),
                        'updated_at'     => now(),
                    ];
                }
                foreach (array_chunk($batch, self::PQ_UPSERT_SIZE) as $chunk) {
                    DB::table('gsc_query_stats')->upsert(
                        $chunk,
                        ['gsc_setting_id', 'date', 'query'],
                        ['clicks', 'impressions', 'ctr', 'position', 'updated_at'],
                    );
                }
                unset($batch);
                return count($rows);
            },
            $pageSize, $progress, $useCheckpoint,
            $useCheckpoint ? $this->qsCheckpointKey($setting->id) : '',
        );
    }

    /**
     * Country breakdown — small result set (≤ date_count × ~200 countries); fetchAllRows() is safe.
     */
    private function syncCountries(GscSetting $setting, string $dateFrom, string $dateTo): int
    {
        $rows = $this->fetchAllRows($setting, [
            'startDate'  => $dateFrom,
            'endDate'    => $dateTo,
            'dimensions' => ['date', 'country'],
            'rowLimit'   => self::ROW_LIMIT,
        ]);

        $count = 0;
        foreach ($rows as $row) {
            [$date, $country] = $row['keys'];
            DB::table('gsc_country_stats')->upsert([
                'gsc_setting_id' => $setting->id,
                'date'           => $date,
                'country'        => $country,
                'clicks'         => (int) $row['clicks'],
                'impressions'    => (int) $row['impressions'],
                'ctr'            => (float) $row['ctr'],
                'position'       => (float) $row['position'],
                'created_at'     => now(),
                'updated_at'     => now(),
            ], ['gsc_setting_id', 'date', 'country'], ['clicks', 'impressions', 'ctr', 'position', 'updated_at']);
            $count++;
        }
        return $count;
    }

    /**
     * Device breakdown — tiny result set (≤ date_count × 3 devices); fetchAllRows() is safe.
     */
    private function syncDevices(GscSetting $setting, string $dateFrom, string $dateTo): int
    {
        $rows = $this->fetchAllRows($setting, [
            'startDate'  => $dateFrom,
            'endDate'    => $dateTo,
            'dimensions' => ['date', 'device'],
            'rowLimit'   => self::ROW_LIMIT,
        ]);

        $count = 0;
        foreach ($rows as $row) {
            [$date, $device] = $row['keys'];
            DB::table('gsc_device_stats')->upsert([
                'gsc_setting_id' => $setting->id,
                'date'           => $date,
                'device'         => strtolower($device),
                'clicks'         => (int) $row['clicks'],
                'impressions'    => (int) $row['impressions'],
                'ctr'            => (float) $row['ctr'],
                'position'       => (float) $row['position'],
                'created_at'     => now(),
                'updated_at'     => now(),
            ], ['gsc_setting_id', 'date', 'device'], ['clicks', 'impressions', 'ctr', 'position', 'updated_at']);
            $count++;
        }
        return $count;
    }

    /**
     * Page×query sync — always day-by-day to handle the cross-product cardinality.
     * When $useCheckpoint=true (standalone recovery), saves a checkpoint after each day.
     */
    private function syncPageQueries(
        GscSetting $setting,
        string     $dateFrom,
        string     $dateTo,
        int        $pageSize = self::PQ_PAGE_SIZE,
        ?callable  $progress = null,
        bool       $useCheckpoint = false,
    ): int {
        return $this->syncForDateRange(
            $setting, $dateFrom, $dateTo,
            ['date', 'page', 'query'],
            function (array $rows) use ($setting): int {
                $batch = [];
                foreach ($rows as $row) {
                    [$date, $page, $query] = $row['keys'];
                    $batch[] = [
                        'gsc_setting_id' => $setting->id,
                        'date'           => $date,
                        'page'           => substr($page, 0, 400),
                        'query'          => substr($query, 0, 200),
                        'clicks'         => (int)   $row['clicks'],
                        'impressions'    => (int)   $row['impressions'],
                        'ctr'            => (float) $row['ctr'],
                        'position'       => (float) $row['position'],
                        'created_at'     => now(),
                        'updated_at'     => now(),
                    ];
                }
                foreach (array_chunk($batch, self::PQ_UPSERT_SIZE) as $chunk) {
                    DB::table('gsc_page_query_stats')->upsert(
                        $chunk,
                        ['gsc_setting_id', 'date', 'page', 'query'],
                        ['clicks', 'impressions', 'ctr', 'position', 'updated_at'],
                    );
                }
                unset($batch);
                return count($rows);
            },
            $pageSize, $progress, $useCheckpoint,
            $useCheckpoint ? $this->pqCheckpointKey($setting->id) : '',
        );
    }

    // ─── Legacy paginator (small-cardinality dimensions only) ─────────

    /**
     * Paginates through all GSC API rows using startRow.
     * Safe only for dimensions whose aggregate fits within ROW_LIMIT (25000):
     *   ['date'] — max 486 rows (16 months), ['date','country'] — small, ['date','device'] — tiny.
     * NOT safe for ['date','page'] or ['date','query'] over 16 months — use syncForDateRange().
     */
    private function fetchAllRows(GscSetting $setting, array $payload): array
    {
        $allRows  = [];
        $startRow = 0;
        do {
            $result = $this->api->querySearchAnalytics($setting, [
                ...$payload,
                'startRow' => $startRow,
            ]);
            $rows      = $result['rows'] ?? [];
            $allRows   = array_merge($allRows, $rows);
            $startRow += count($rows);
        } while (count($rows) === self::ROW_LIMIT);

        return $allRows;
    }
}
