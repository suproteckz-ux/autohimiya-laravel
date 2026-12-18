<?php

namespace App\Console\Commands;

use App\Models\GscSetting;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Safe read-only diagnostics for all GSC analytics tables.
 * Never modifies data; safe to run on production.
 *
 * Usage:
 *   php artisan gsc:diagnose
 *   php artisan gsc:diagnose --setting-id=2
 */
class GscDiagnose extends Command
{
    protected $signature = 'gsc:diagnose
                            {--setting-id= : ID of the gsc_settings row (defaults to active)}';

    protected $description = 'Read-only diagnostics for all GSC analytics dimensions';

    private array $dimensions = [
        'daily'       => ['table' => 'gsc_daily_stats',      'unique_key' => ['gsc_setting_id', 'date']],
        'page'        => ['table' => 'gsc_page_stats',        'unique_key' => ['gsc_setting_id', 'date', 'page']],
        'query'       => ['table' => 'gsc_query_stats',       'unique_key' => ['gsc_setting_id', 'date', 'query']],
        'page_query'  => ['table' => 'gsc_page_query_stats',  'unique_key' => ['gsc_setting_id', 'date', 'page', 'query']],
        'country'     => ['table' => 'gsc_country_stats',     'unique_key' => ['gsc_setting_id', 'date', 'country']],
        'device'      => ['table' => 'gsc_device_stats',      'unique_key' => ['gsc_setting_id', 'date', 'device']],
    ];

    public function handle(): int
    {
        $settingId = $this->option('setting-id');

        $setting = $settingId
            ? GscSetting::find($settingId)
            : GscSetting::active();

        if (!$setting) {
            $this->error('No active GSC setting found.');
            return self::FAILURE;
        }

        $this->info("GSC Setting: #{$setting->id} — {$setting->site_url}");
        $this->info("last_sync_at: " . ($setting->last_sync_at?->format('d.m.Y H:i:s') ?? 'NEVER'));
        $this->line('');

        // Sync log summary
        $this->line('── Sync log summary ──');
        $logs = DB::table('gsc_sync_logs')
            ->where('gsc_setting_id', $setting->id)
            ->orderByDesc('id')
            ->limit(10)
            ->get(['id', 'type', 'status', 'rows_imported', 'date_from', 'date_to', 'started_at', 'completed_at', 'error_message']);

        foreach ($logs as $log) {
            $duration = $log->started_at && $log->completed_at
                ? round((strtotime($log->completed_at) - strtotime($log->started_at)) / 60, 1) . ' min'
                : '—';
            $this->line(sprintf(
                "  #%d  %-12s  %-12s  rows=%-6d  %s → %s  (%s)%s",
                $log->id, $log->type, $log->status,
                $log->rows_imported ?? 0,
                $log->date_from ?? '—', $log->date_to ?? '—',
                $duration,
                $log->error_message ? '  ERR: ' . mb_substr($log->error_message, 0, 60) : ''
            ));
        }
        $this->line('');

        // Per-dimension stats
        $this->line('── Per-dimension row counts ──');
        $this->table(
            ['Dimension', 'Total rows', 'MIN date', 'MAX date', 'Unique dates', 'Last 28 days', 'Duplicates', 'Status'],
            $this->collectDimensionStats($setting->id)
        );

        return self::SUCCESS;
    }

    private function collectDimensionStats(int $settingId): array
    {
        $rows = [];
        $cutoff28 = now()->subDays(28)->toDateString();

        foreach ($this->dimensions as $name => $cfg) {
            $table = $cfg['table'];

            if (!DB::getSchemaBuilder()->hasTable($table)) {
                $rows[] = [$name, 'TABLE MISSING', '—', '—', '—', '—', '—', 'ERROR'];
                continue;
            }

            try {
                $total = DB::table($table)->where('gsc_setting_id', $settingId)->count();
                $minDate = DB::table($table)->where('gsc_setting_id', $settingId)->min('date');
                $maxDate = DB::table($table)->where('gsc_setting_id', $settingId)->max('date');
                $uniqueDates = DB::table($table)
                    ->where('gsc_setting_id', $settingId)
                    ->distinct()->count('date');
                $last28 = DB::table($table)
                    ->where('gsc_setting_id', $settingId)
                    ->where('date', '>=', $cutoff28)
                    ->count();

                // Duplicate count: total - unique key combinations.
                // DB::scalar with subquery avoids the Laravel ->count() bug where
                // ->selectRaw()->groupBy()->count() returns the aggregate from the
                // first group (1) instead of the number of groups.
                $uniqueKey  = $cfg['unique_key'];
                $keyCols    = implode(', ', array_map(fn ($c) => "`{$c}`", $uniqueKey));
                $uniqueCombos = (int) DB::scalar(
                    "SELECT COUNT(*) FROM (SELECT DISTINCT {$keyCols} FROM `{$table}` WHERE gsc_setting_id = ?) sub",
                    [$settingId]
                );
                $duplicates = max(0, $total - $uniqueCombos);

                $status = $this->assessStatus($name, $total, $uniqueDates, $last28);

                $rows[] = [
                    $name,
                    number_format($total),
                    $minDate ?? '—',
                    $maxDate ?? '—',
                    number_format($uniqueDates),
                    number_format($last28),
                    $duplicates > 0 ? "⚠ {$duplicates}" : '0',
                    $status,
                ];
            } catch (\Throwable $e) {
                $rows[] = [$name, 'ERROR', '—', '—', '—', '—', '—', $e->getMessage()];
            }
        }

        return $rows;
    }

    private function assessStatus(string $dim, int $total, int $uniqueDates, int $last28): string
    {
        if ($total === 0) return '✗ EMPTY — needs import';

        if ($dim === 'daily' && $uniqueDates < 30) return '⚠ FEW DATES (' . $uniqueDates . ')';
        if ($dim === 'page'  && $total < 100)       return '⚠ FEW ROWS';
        if ($dim === 'query' && $total < 10)         return '⚠ FEW ROWS (privacy filter?)';

        if ($last28 === 0) return '⚠ NO RECENT DATA (last 28 days)';

        return '✓ OK';
    }
}
