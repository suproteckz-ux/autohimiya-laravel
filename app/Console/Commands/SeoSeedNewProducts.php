<?php

namespace App\Console\Commands;

use App\Jobs\GenerateProductSeoJob;
use App\Models\AutopilotSetting;
use App\Models\SeoDraft;
use App\Models\SeoAiSetting;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Find active products with incomplete SEO and dispatch GenerateProductSeoJob
 * for each one. Fully integrated with the unified automation control:
 *
 *   Gate 1 — AutopilotSetting::is_enabled = false → abort (main switch).
 *   Gate 2 — No positive budget configured → abort (budget guard).
 *   Gate 3 — Daily cap (max_pages_per_day) via Cache counter → enforce across re-runs.
 *
 * Deduplication:
 *   Products with a pending/draft SEO generated < 24 h ago are excluded.
 *   GenerateProductSeoJob::uniqueId() deduplicates at the queue level.
 *   The job itself skips complete+published drafts.
 *
 * All dispatched jobs carry source='auto', so they:
 *   • Re-check is_enabled before calling the AI.
 *   • Use the unified publish policy (both auto_publish flags required).
 *   • Never retry on monthly or unconfigured budget exhaustion.
 */
class SeoSeedNewProducts extends Command
{
    protected $signature   = 'seo:seed-new-products
                              {--limit=50   : Max products to dispatch per run (further capped by daily limit)}
                              {--dry-run    : List products without dispatching or updating counters}';

    protected $description = 'Dispatch GenerateProductSeoJob for active products with incomplete SEO';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        // ── Gate 1: main switch ───────────────────────────────────────
        if (!$dryRun && !AutopilotSetting::isEnabled()) {
            $this->warn('seo:seed-new-products: skipped — AutopilotSetting::is_enabled = false.');
            Log::info('seo:seed-new-products: skipped — autopilot disabled');
            return self::SUCCESS;
        }

        // ── Gate 2: budget guard ──────────────────────────────────────
        if (!$dryRun) {
            $ap = AutopilotSetting::current();
            $ai = SeoAiSetting::current();
            $hasBudget = (float) ($ap->daily_budget_usd   ?? 0) > 0
                      || (float) ($ap->monthly_budget_usd ?? 0) > 0
                      || (float) $ai->daily_limit_usd      > 0
                      || (float) $ai->monthly_limit_usd    > 0;

            if (!$hasBudget) {
                $this->warn(
                    'seo:seed-new-products: skipped — no positive AI budget configured. '
                    . 'Set daily_budget_usd or monthly_budget_usd in SEO Autopilot Settings.'
                );
                Log::info('seo:seed-new-products: skipped — no budget configured for auto generation');
                return self::SUCCESS;
            }
        }

        // ── Gate 3: daily cap (persists across scheduler re-runs) ─────
        $ap         = AutopilotSetting::current();
        $maxPerDay  = max(1, (int) ($ap->max_pages_per_day ?? 50));
        $dailyKey   = 'seo:seed:dispatched:' . today()->format('Y-m-d');
        $seededToday = (int) Cache::get($dailyKey, 0);

        if (!$dryRun && $seededToday >= $maxPerDay) {
            $this->warn("seo:seed-new-products: daily limit reached ({$seededToday}/{$maxPerDay} dispatched today).");
            return self::SUCCESS;
        }

        $remaining = $maxPerDay - $seededToday;
        $requested = max(1, (int) $this->option('limit'));
        $limit     = $dryRun ? $requested : min($requested, $remaining);

        // ── Dedup: exclude products with a fresh pending/draft ────────
        $recentDraftIds = SeoDraft::where('entity_type', 'product')
            ->whereIn('status', ['draft', 'pending'])
            ->where('generated_at', '>=', now()->subHours(24))
            ->pluck('entity_id')
            ->map(fn ($id) => (int) $id)
            ->toArray();

        // Find active products with any incomplete SEO field (meta_title, meta_description, h1)
        $products = DB::table('products')
            ->where('is_active', true)
            ->where(function ($q) {
                $q->whereNull('meta_title')->orWhere('meta_title', '')
                  ->orWhereNull('meta_description')->orWhere('meta_description', '')
                  ->orWhereNull('h1')->orWhere('h1', '');
            })
            ->when(!empty($recentDraftIds), fn ($q) => $q->whereNotIn('id', $recentDraftIds))
            ->orderByDesc('in_stock')
            ->orderByDesc('id')
            ->limit($limit)
            ->pluck('id');

        if ($products->isEmpty()) {
            $this->info('No products with incomplete SEO found.');
            return self::SUCCESS;
        }

        $dispatched = 0;

        foreach ($products as $productId) {
            if ($dryRun) {
                $this->line("[dry-run] Would dispatch GenerateProductSeoJob for product #{$productId}");
                $dispatched++;
                continue;
            }

            GenerateProductSeoJob::dispatch((int) $productId, overwritePublished: false, source: 'auto');
            $dispatched++;
        }

        $verb = $dryRun ? 'would dispatch' : 'dispatched';
        $this->info("seo:seed-new-products: {$verb} {$dispatched} job(s) for products with incomplete SEO.");

        if (!$dryRun && $dispatched > 0) {
            $newTotal = $seededToday + $dispatched;
            Cache::put($dailyKey, $newTotal, now()->addDay()->startOfDay()->addHours(1));
            $this->info("Daily progress: {$newTotal}/{$maxPerDay} dispatched today.");
            Log::info("seo:seed-new-products: dispatched {$dispatched} job(s) [today total: {$newTotal}/{$maxPerDay}]");
        }

        return self::SUCCESS;
    }
}
