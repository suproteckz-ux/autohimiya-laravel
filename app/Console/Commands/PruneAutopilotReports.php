<?php

namespace App\Console\Commands;

use App\Models\AutopilotReport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class PruneAutopilotReports extends Command
{
    protected $signature = 'autopilot:prune-reports
                            {--dry-run : Show what would be deleted without deleting}
                            {--keep=4 : Number of latest ready reports to keep}';

    protected $description = 'Delete old autopilot ZIP files, keeping the N most recent (soft-delete: sets file_deleted_at, preserves DB record)';

    public function handle(): int
    {
        $keep   = max(1, (int) $this->option('keep'));
        $dryRun = (bool) $this->option('dry-run');

        $reports = AutopilotReport::where('status', 'ready')
            ->whereNull('file_deleted_at')
            ->whereNotNull('file_path')
            ->orderByDesc('generated_at')
            ->get();

        $this->info("Checked: {$reports->count()} ready report(s) with file on disk.");

        if ($reports->count() <= $keep) {
            $this->info("Nothing to prune (have {$reports->count()}, keeping {$keep}).");
            return self::SUCCESS;
        }

        $toDelete = $reports->slice($keep);
        $kept     = $reports->take($keep);
        $deleted  = 0;
        $freedKb  = 0;
        $errors   = [];

        foreach ($toDelete as $report) {
            $path = $report->file_path;

            // Safety: only delete paths inside the autopilot_reports/ folder
            if (!str_starts_with((string) $path, 'autopilot_reports/')) {
                $errors[] = "Skipped unsafe path: {$path} (report #{$report->id})";
                continue;
            }

            $sizeKb = 0;
            try {
                if (Storage::exists($path)) {
                    $sizeKb = round(Storage::size($path) / 1024, 1);
                    if (!$dryRun) {
                        Storage::delete($path);
                    }
                }
            } catch (\Throwable $e) {
                $errors[] = "Storage::delete failed for #{$report->id}: {$e->getMessage()}";
            }

            if (!$dryRun) {
                try {
                    $report->update(['file_deleted_at' => now()]);
                } catch (\Throwable $e) {
                    $errors[] = "DB update failed for #{$report->id}: {$e->getMessage()}";
                }
            }

            $verb = $dryRun ? 'Would delete' : 'Deleted';
            $this->line("{$verb}: {$path} ({$sizeKb} KB) — report #{$report->id}, generated {$report->generated_at}");
            $deleted++;
            $freedKb += $sizeKb;
        }

        $summary = [
            'dry_run'  => $dryRun,
            'checked'  => $reports->count(),
            'kept'     => $kept->count(),
            'deleted'  => $deleted,
            'freed_kb' => round($freedKb, 1),
            'errors'   => count($errors),
        ];

        if (!$dryRun) {
            Log::info('autopilot:prune-reports completed', $summary);
        }

        $verb = $dryRun ? 'Would free' : 'Freed';
        $this->info("{$verb}: {$freedKb} KB across {$deleted} file(s). Kept: {$kept->count()}.");

        foreach ($errors as $err) {
            $this->error($err);
        }

        return empty($errors) ? self::SUCCESS : self::FAILURE;
    }
}
