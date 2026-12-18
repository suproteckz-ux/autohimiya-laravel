<?php

namespace App\Console\Commands;

use App\Jobs\SyncGscDimensionJob;
use App\Models\GscSetting;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Enqueue per-dimension GSC recovery jobs without waiting for them to finish.
 * Completes in < 2 seconds and is safe to run via Plesk HTTP.
 * The actual import runs in background via queue worker (SyncGscDimensionJob).
 *
 * Detection rules:
 *   MISSING  — table has 0 rows
 *   PARTIAL  — max(date) < today - 2 days (expected) - 7 days (tolerance) = today - 9 days
 *   OK       — max(date) >= today - 9 days (up to date)
 *
 * Usage:
 *   php artisan gsc:enqueue-recovery                       # auto-detect empty/partial dims
 *   php artisan gsc:enqueue-recovery --dim=page_query      # one specific dim
 *   php artisan gsc:enqueue-recovery --months=3            # limit history depth
 *   php artisan gsc:enqueue-recovery --reset-ckpt          # start from scratch
 *   php artisan gsc:enqueue-recovery --dry-run             # show plan, do not dispatch
 */
class GscEnqueueRecovery extends Command
{
    protected $signature = 'gsc:enqueue-recovery
                            {--setting-id=  : ID of gsc_settings row (default: active)}
                            {--dim=         : One of: daily, page, query, page_query, country, device}
                            {--months=16    : History depth in months (1–16)}
                            {--reset-ckpt   : Ignore existing checkpoint, start from beginning}
                            {--dry-run      : Show what would be queued without dispatching}';

    protected $description = 'Dispatch per-dimension GSC recovery jobs to the queue (returns immediately)';

    // Dimensions handled by queue jobs (all 6 GSC dimensions).
    // daily / country / device: fast batch, no checkpoint — full re-sync each time.
    // page / query / page_query: day-by-day with checkpoint — resumable.
    private array $tables = [
        'daily'      => 'gsc_daily_stats',
        'page'       => 'gsc_page_stats',
        'query'      => 'gsc_query_stats',
        'page_query' => 'gsc_page_query_stats',
        'country'    => 'gsc_country_stats',
        'device'     => 'gsc_device_stats',
    ];

    public function handle(): int
    {
        $settingId = $this->option('setting-id');
        $dimFilter = $this->option('dim');
        $months    = max(1, min(16, (int) $this->option('months')));
        $resetCkpt = (bool) $this->option('reset-ckpt');
        $dryRun    = (bool) $this->option('dry-run');
        $resume    = !$resetCkpt;

        $setting = $settingId ? GscSetting::find($settingId) : GscSetting::active();
        if (!$setting) {
            $this->error('GSC setting не найден.');
            return self::FAILURE;
        }

        $this->info("GSC Setting: #{$setting->id} — {$setting->site_url}");

        // Stale threshold: today - 2 (GSC delay) - 7 (tolerance) = today - 9 days
        $expectedUpTo     = Carbon::today()->subDays(2)->toDateString();
        $staleThreshold   = Carbon::today()->subDays(9)->toDateString();
        $this->line("Expected up to: {$expectedUpTo} | Stale if max(date) < {$staleThreshold}");
        $this->line('');

        // Validate --dim option
        if ($dimFilter && !array_key_exists($dimFilter, $this->tables)) {
            $this->error("Unknown dim '{$dimFilter}'. Valid: " . implode(', ', array_keys($this->tables)));
            return self::FAILURE;
        }

        // Analyze each dimension
        $this->line('Analyzing dimensions:');
        $targets = [];

        foreach ($this->tables as $dim => $table) {
            if ($dimFilter && $dim !== $dimFilter) {
                continue;
            }

            [$count, $maxDate, $reason] = $this->analyzeTable($table, $setting->id, $staleThreshold);
            $this->printDimStatus($dim, $count, $maxDate, $reason);

            if ($reason !== 'ok') {
                $targets[$dim] = $reason;
            }
        }

        $this->line('');

        if (empty($targets)) {
            $this->info('No incomplete dimensions found. Use --dim to force a specific one.');
            return self::SUCCESS;
        }

        $dimList = implode(', ', array_keys($targets));
        $this->line(count($targets) . ' dim(s) to process: ' . $dimList);

        if ($dryRun) {
            $this->warn('DRY RUN — no jobs dispatched.');
            return self::SUCCESS;
        }

        $this->line('');
        foreach ($targets as $dim => $reason) {
            SyncGscDimensionJob::dispatch($setting->id, $dim, $months, $resume);
            $this->info("  Queued: gsc-dim-{$setting->id}-{$dim} ({$reason})");
        }

        $this->line('');
        $this->info('Done. Jobs are in the queue — the worker will process them.');
        $this->line('Monitor progress: php artisan gsc:diagnose');

        return self::SUCCESS;
    }

    /**
     * Returns [rowCount, maxDate|null, reason].
     * reason: 'ok' | 'empty' | 'partial (last: DATE, NNN days behind)'
     */
    private function analyzeTable(string $table, int $settingId, string $staleThreshold): array
    {
        try {
            $count = DB::table($table)->where('gsc_setting_id', $settingId)->count();
        } catch (\Throwable) {
            return [0, null, 'table missing'];
        }

        if ($count === 0) {
            return [0, null, 'empty'];
        }

        $maxDate = DB::table($table)->where('gsc_setting_id', $settingId)->max('date');

        if ($maxDate && $maxDate < $staleThreshold) {
            $daysBehind = Carbon::parse($maxDate)->diffInDays(Carbon::today()->subDays(2));
            return [(int) $count, $maxDate, "partial (last: {$maxDate}, {$daysBehind}d behind)"];
        }

        return [(int) $count, $maxDate, 'ok'];
    }

    private function printDimStatus(string $dim, int $count, ?string $maxDate, string $reason): void
    {
        $countStr = $count > 0 ? number_format($count) . ' rows' : '0 rows';
        $dateStr  = $maxDate ? ", last {$maxDate}" : '';

        if ($reason === 'ok') {
            $this->line(sprintf('  %-12s: %s%s  →  <info>skip (up to date)</info>', $dim, $countStr, $dateStr));
        } else {
            $this->line(sprintf('  %-12s: %s%s  →  <comment>ENQUEUE (%s)</comment>', $dim, $countStr, $dateStr, $reason));
        }
    }
}
