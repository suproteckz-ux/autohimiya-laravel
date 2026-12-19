<?php

namespace App\Services\Seo;

use App\Exceptions\BudgetLimitException;
use App\Models\AiUsageLog;
use App\Models\AutopilotSetting;
use App\Models\GscSetting;
use App\Models\SeoDraft;
use App\Models\SeoAiSetting;
use App\Models\SeoGenerationBatch;
use App\Models\SeoPageSetting;
use App\Models\SeoRevision;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SeoGenerationService
{
    public function __construct(
        private SeoAiProvider      $ai,
        private SeoQualityValidator $validator = new SeoQualityValidator(),
    ) {}

    /**
     * Generate and persist SEO draft for a single product by products.id.
     * Does NOT auto-publish — sets status='draft'.
     *
     * @throws \RuntimeException if generation fails
     */
    /**
     * @param string $source 'manual' | 'auto' | 'autopilot'
     *   'manual'   — triggered by admin UI / batch tool; respects only SeoAiSetting limits.
     *   'auto'     — triggered by seo:seed-new-products scheduler; requires positive budget,
     *                respects AutopilotSetting::is_enabled, uses unified publish policy.
     *   'autopilot'— triggered by autopilot cycle; same guards as 'auto'.
     */
    public function generateForProduct(
        int $productId,
        bool $overwritePublished = false,
        ?\Closure $cancelCheck = null,
        ?string $rejectionReason = null,
        string $source = 'manual',
    ): SeoDraft {
        $lock = Cache::lock('seo-product-' . $productId, 60);
        if (!$lock->get()) {
            throw new \RuntimeException("Генерация SEO для товара #{$productId} уже выполняется. Повторите позже.");
        }
        try {
            return $this->doGenerateForProduct($productId, $overwritePublished, $cancelCheck, $rejectionReason, $source);
        } finally {
            $lock->release();
        }
    }

    private function doGenerateForProduct(
        int $productId,
        bool $overwritePublished,
        ?\Closure $cancelCheck = null,
        ?string $rejectionReason = null,
        string $source = 'manual',
    ): SeoDraft {
        $this->checkCostLimits($source);

        $product = DB::table('products as p')
            ->leftJoin('brands as b', 'b.id', '=', 'p.brand_id')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->where('p.id', $productId)
            ->select(
                'p.id', 'p.name', 'p.slug', 'p.sku', 'p.description',
                'p.in_stock', 'p.quantity',
                'p.meta_title', 'p.meta_description', 'p.h1', 'p.seo_text',
                'p.brand_id',
                'b.name as brand',
                'c.name as category',
            )
            ->first();

        if (!$product) {
            throw new \RuntimeException("Товар не найден: #{$productId}");
        }

        // Separate query — avoids JSON_ARRAYAGG correlated subquery with ORDER BY/LIMIT
        // which is incompatible with MySQL ONLY_FULL_GROUP_BY (error 1140).
        $attributes = DB::table('product_attributes')
            ->where('product_id', $productId)
            ->orderBy('sort_order')
            ->limit(15)
            ->get(['name', 'value'])
            ->map(fn ($row) => ['name' => $row->name, 'value' => $row->value])
            ->toArray();

        $existing = SeoDraft::forEntity('product', (string) $productId)->orderByDesc('created_at')->first();

        if ($existing && $existing->status === 'published' && !$existing->ai_generated && !$overwritePublished) {
            throw new \RuntimeException("Товар #{$productId} имеет опубликованное SEO; передайте overwritePublished=true для перегенерации.");
        }

        // Parent category path for richer AI context
        $categoryPath = null;
        if ($product->category) {
            $parentCategory = DB::table('categories as c')
                ->join('categories as p', 'p.id', '=', 'c.parent_id')
                ->join('products as pr', 'pr.category_id', '=', 'c.id')
                ->where('pr.id', $productId)
                ->select('p.name as parent_name')
                ->first();
            $categoryPath = $parentCategory
                ? $parentCategory->parent_name . ' / ' . $product->category
                : $product->category;
        }

        // Brand extraction fallback: try to identify brand from name/description when brand_id is null
        $brand = $product->brand;
        if (!$brand && empty($product->brand_id)) {
            $brand = $this->extractBrandFromText($product->name, $product->description);
        }

        // Build existing SEO for context (don't overwrite, just pass as reference)
        $existingSeo = null;
        if ($product->meta_title || $product->meta_description || $product->h1) {
            $existingSeo = array_filter([
                'seo_title'        => $product->meta_title,
                'meta_description' => $product->meta_description,
                'h1'               => $product->h1,
            ]);
        }

        // Load GSC data for this product page (last 28 days)
        $gscData = $this->loadGscDataForProduct($productId);

        $productData = [
            'name'          => $product->name,
            'id'            => $product->id,
            'sku'           => $product->sku,
            'brand'         => $brand,
            'brand_source'  => $product->brand ? 'structured' : ($brand ? 'extracted' : null),
            'category'      => $product->category ?? '',
            'category_path' => $categoryPath ?? '',
            'description'   => $product->description,
            'existing_seo'  => $existingSeo,
            'attributes'    => $attributes,
            'in_stock'      => (bool) $product->in_stock,
            'quantity'      => (int) ($product->quantity ?? 0),
            'gsc_stats'     => $gscData['stats'] ?? null,
            'gsc_queries'   => $gscData['queries'] ?? [],
        ];

        $result = $this->ai->generateProductSeo($productData, $cancelCheck, $rejectionReason);

        $warnings    = (array) ($result['warnings'] ?? []);
        $missingInfo = (array) ($result['missing_information'] ?? []);

        // Run quality validation on the generated fields
        $validation  = $this->validator->validate([
            'meta_title'       => $result['seo_title'],
            'meta_description' => $result['meta_description'],
            'h1'               => $result['h1'],
            'seo_text'         => $result['editorial_description'] ?? null,
        ], 'product');

        // One automatic retry when the validator found blocking errors and this is
        // not already a retry (rejectionReason != null means we are the retry).
        if (!empty($validation['errors']) && is_null($rejectionReason)) {
            Log::info("SEO: auto-retry product #{$productId}, errors: " . implode('; ', $validation['errors']));
            $result      = $this->ai->generateProductSeo($productData, $cancelCheck, $this->buildRetryHint($validation['errors']));
            $warnings    = (array) ($result['warnings'] ?? []);
            $missingInfo = (array) ($result['missing_information'] ?? []);
            $validation  = $this->validator->validate([
                'meta_title'       => $result['seo_title'],
                'meta_description' => $result['meta_description'],
                'h1'               => $result['h1'],
                'seo_text'         => $result['editorial_description'] ?? null,
            ], 'product');
        }

        $warnings    = array_merge($warnings, $validation['warnings'], $validation['errors']);
        $hasBlocking = !empty($validation['errors']) || $this->classifyBlockingWarning($warnings);

        $draft = SeoDraft::updateOrCreate(
            ['entity_type' => 'product', 'entity_id' => (string) $productId],
            [
                'meta_title'            => $result['seo_title'],
                'meta_description'      => $result['meta_description'],
                'h1'                    => $result['h1'],
                'seo_text'              => $result['editorial_description'] ?? null,
                'status'                => 'draft',
                'ai_generated'          => true,
                'source'                => $source,
                'ai_model'              => $this->resolvedModel(),
                'generated_at'          => now(),
                'ai_warnings'           => !empty($warnings) ? $warnings : null,
                'ai_missing_info'       => !empty($missingInfo) ? $missingInfo : null,
                'has_blocking_warnings' => $hasBlocking,
            ]
        );

        // Record revision for each changed SEO field
        foreach (['meta_title', 'meta_description', 'h1'] as $field) {
            SeoRevision::record(
                entityType: 'product',
                entityId:   (string) $productId,
                field:      $field,
                oldValue:   $product->$field ?? null,
                newValue:   $draft->$field,
                source:     'ai',
                aiModel:    $this->resolvedModel(),
                status:     'draft',
            );
        }

        if ($hasBlocking) {
            Log::warning("SEO generation: blocking warnings for product #{$productId}", $warnings);
        } elseif (!empty($warnings)) {
            Log::info("SEO generation warnings for product #{$productId}", $warnings);
        }

        // Auto-publish when enabled in settings and no blocking warnings.
        // For 'auto'/'autopilot' sources, both AutopilotSetting::auto_publish AND
        // SeoAiSetting::auto_publish_on_success must be true (more restrictive wins).
        if (!$hasBlocking && $this->autoPublishEnabled($source)) {
            try {
                $this->publishProductDraft($productId, 'auto');
            } catch (\Throwable $e) {
                Log::warning("Auto-publish failed for product #{$productId}", ['error' => $e->getMessage()]);
            }
        }

        return $draft->fresh();
    }

    /**
     * Generate and persist SEO draft for a category by categories.id.
     *
     * @throws \RuntimeException if category not found or generation fails
     */
    public function generateForCategory(int $categoryId, bool $overwritePublished = false, ?\Closure $cancelCheck = null): SeoDraft
    {
        $this->checkCostLimits();

        $category = DB::table('categories as c')
            ->leftJoin('categories as p', 'p.id', '=', 'c.parent_id')
            ->where('c.id', $categoryId)
            ->select('c.id', 'c.name', 'c.slug', 'p.name as parent_name',
                     'c.meta_title', 'c.meta_description', 'c.h1')
            ->first();

        if (!$category) {
            throw new \RuntimeException("Категория не найдена: #{$categoryId}");
        }

        $productCount = DB::table('products')->where('category_id', $categoryId)->count();

        // Representative product names: mix of in-stock and variety for richer AI context
        $sampleProducts = DB::table('products')
            ->where('category_id', $categoryId)
            ->whereNull('deleted_at')
            ->where('price', '>', 0)
            ->orderByDesc('in_stock')
            ->orderBy('price', 'asc')
            ->limit(12)
            ->pluck('name')
            ->toArray();

        // Top structured brands
        $topBrands = DB::table('products as p')
            ->join('brands as b', 'b.id', '=', 'p.brand_id')
            ->where('p.category_id', $categoryId)
            ->whereNull('p.deleted_at')
            ->whereNotNull('b.name')
            ->where('b.name', '!=', '')
            ->where('b.name', '!=', 'No brand')
            ->groupBy('b.id', 'b.name')
            ->orderByRaw('COUNT(*) DESC')
            ->limit(8)
            ->pluck('b.name')
            ->toArray();

        // Also try to extract brand signals from product names when structured brands are sparse
        if (count($topBrands) < 3) {
            $extractedBrands = $this->extractBrandsFromCategoryProducts($categoryId);
            $topBrands = array_values(array_unique(array_merge($topBrands, $extractedBrands)));
        }

        // Price range for products in this category
        $priceStats = DB::table('products')
            ->where('category_id', $categoryId)
            ->where('price', '>', 0)
            ->selectRaw('MIN(price) as min_price, MAX(price) as max_price')
            ->first();

        // Direct subcategory names
        $subcategories = DB::table('categories')
            ->where('parent_id', $categoryId)
            ->orderBy('name')
            ->limit(10)
            ->pluck('name')
            ->toArray();

        $path = $category->parent_name
            ? $category->parent_name . ' / ' . $category->name
            : $category->name;

        $categoryData = [
            'id'              => $categoryId,
            'name'            => $category->name,
            'path'            => $path,
            'product_count'   => $productCount,
            'sample_products' => array_slice($sampleProducts, 0, 10),
            'top_brands'      => array_slice($topBrands, 0, 8),
            'price_min_kzt'   => $priceStats?->min_price ? (int) $priceStats->min_price : null,
            'price_max_kzt'   => $priceStats?->max_price ? (int) $priceStats->max_price : null,
            'subcategories'   => $subcategories,
        ];

        $result = $this->ai->generateCategorySeo($categoryData, $cancelCheck);

        $warnings    = (array) ($result['warnings'] ?? []);
        $missingInfo = (array) ($result['missing_information'] ?? []);

        $validation  = $this->validator->validate([
            'meta_title'       => $result['seo_title'],
            'meta_description' => $result['meta_description'],
            'h1'               => $result['h1'],
            'seo_text'         => $result['editorial_description'] ?? null,
        ], 'category');

        // One automatic retry when validator found blocking errors
        if (!empty($validation['errors'])) {
            Log::info("SEO: auto-retry category #{$categoryId}, errors: " . implode('; ', $validation['errors']));
            $result      = $this->ai->generateCategorySeo($categoryData, $cancelCheck, $this->buildRetryHint($validation['errors']));
            $warnings    = (array) ($result['warnings'] ?? []);
            $missingInfo = (array) ($result['missing_information'] ?? []);
            $validation  = $this->validator->validate([
                'meta_title'       => $result['seo_title'],
                'meta_description' => $result['meta_description'],
                'h1'               => $result['h1'],
                'seo_text'         => $result['editorial_description'] ?? null,
            ], 'category');
        }

        $warnings    = array_merge($warnings, $validation['warnings'], $validation['errors']);
        $hasBlocking = !empty($validation['errors']) || $this->classifyBlockingWarning($warnings);

        $draft = SeoDraft::updateOrCreate(
            ['entity_type' => 'category', 'entity_id' => (string) $categoryId],
            [
                'meta_title'            => $result['seo_title'],
                'meta_description'      => $result['meta_description'],
                'h1'                    => $result['h1'],
                'seo_text'              => $result['editorial_description'] ?? null,
                'status'                => 'draft',
                'ai_generated'          => true,
                'ai_model'              => $this->resolvedModel(),
                'generated_at'          => now(),
                'ai_warnings'           => !empty($warnings) ? $warnings : null,
                'ai_missing_info'       => !empty($missingInfo) ? $missingInfo : null,
                'has_blocking_warnings' => $hasBlocking,
            ]
        );

        if ($hasBlocking) {
            Log::warning("SEO category generation: blocking warnings for category #{$categoryId}", $warnings);
        } elseif (!empty($warnings)) {
            Log::info("SEO category generation warnings for category #{$categoryId}", $warnings);
        }

        // Auto-publish when enabled and no blocking warnings
        if (!$hasBlocking && $this->autoPublishCategoriesEnabled()) {
            try {
                $this->publishCategoryDraft($categoryId);
            } catch (\Throwable $e) {
                Log::warning("Auto-publish category failed for #{$categoryId}", ['error' => $e->getMessage()]);
            }
        }

        return $draft->fresh();
    }

    /**
     * Generate and persist SEO for a static page.
     * Pages have no draft/publish workflow — writes directly to seo_page_settings.
     *
     * @throws \RuntimeException if page not found or generation fails
     */
    public function generateForPage(string $pageKey): array
    {
        $this->checkCostLimits();

        $page = SeoPageSetting::find($pageKey);
        if (!$page) {
            throw new \RuntimeException("Страница не найдена: {$pageKey}");
        }

        $pageNames = [
            'home'     => 'Главная страница интернет-магазина автохимия.kz',
            'catalog'  => 'Каталог автохимии и автотоваров автохимия.kz',
            'about'    => 'О компании автохимия.kz (Алматы, Казахстан)',
            'contacts' => 'Контакты автохимия.kz (Алматы, Казахстан)',
            'delivery' => 'Доставка и оплата автохимия.kz',
        ];

        // For home/catalog: pass top categories so the AI describes real assortment
        $topCategories = [];
        if (in_array($pageKey, ['home', 'catalog'])) {
            $topCategories = DB::table('categories')
                ->whereNull('parent_id')
                ->orderBy('name')
                ->limit(10)
                ->pluck('name')
                ->toArray();
        }

        $pageData = [
            'id'              => 'page-' . $pageKey,
            'name'            => $pageNames[$pageKey] ?? $pageKey,
            'path'            => $pageNames[$pageKey] ?? $pageKey,
            'product_count'   => null,
            'sample_products' => $topCategories,
        ];

        $result = $this->ai->generateCategorySeo($pageData);

        $page->update([
            'draft_meta_title'       => $result['seo_title'],
            'draft_meta_description' => $result['meta_description'],
            'draft_h1'               => $result['h1'],
            'draft_intro_text'       => $result['editorial_description'] ?? null,
        ]);

        if (!empty($result['warnings'])) {
            Log::info("SEO page generation warnings for page {$pageKey}", $result['warnings']);
        }

        return $result;
    }

    /**
     * Publish AI draft SEO to products table (live fields).
     * This is the only path that makes AI-generated product SEO public.
     */
    public function publishProductDraft(int $productId, ?string $approvedBy = null): SeoDraft
    {
        $draft = SeoDraft::forEntity('product', (string) $productId)->orderByDesc('created_at')->first();

        if (!$draft || !$draft->isComplete()) {
            throw new \RuntimeException("Нет полного AI-черновика для товара #{$productId}");
        }

        $current = DB::table('products')
            ->where('id', $productId)
            ->select('meta_title', 'meta_description', 'h1', 'seo_text')
            ->first();

        DB::transaction(function () use ($draft, $productId, $approvedBy, $current) {
            DB::table('products')->where('id', $productId)->update([
                'meta_title'       => $draft->meta_title,
                'meta_description' => $draft->meta_description,
                'h1'               => $draft->h1,
                'seo_text'         => $draft->seo_text ?: $current?->seo_text,
                'updated_at'       => now(),
            ]);

            $draft->update([
                'status'      => 'published',
                'approved_by' => $approvedBy ?? auth()->user()?->email,
                'approved_at' => now(),
            ]);

            // Record each field value at publication time
            $fieldMap = [
                'meta_title'       => 'meta_title',
                'meta_description' => 'meta_description',
                'h1'               => 'h1',
            ];
            foreach ($fieldMap as $draftField => $dbField) {
                SeoRevision::record(
                    entityType: 'product',
                    entityId:   (string) $productId,
                    field:      $draftField,
                    oldValue:   $current?->$dbField,
                    newValue:   $draft->$draftField,
                    source:     'publish',
                    changedBy:  $approvedBy ?? auth()->user()?->email,
                    status:     'published',
                );
            }
        });

        Cache::forget('sitemap.products');
        Cache::forget('sitemap.index');

        return $draft->fresh();
    }

    /**
     * Publish AI draft SEO to categories table (live fields).
     */
    public function publishCategoryDraft(int $categoryId, ?string $approvedBy = null): SeoDraft
    {
        $draft = SeoDraft::forEntity('category', (string) $categoryId)->orderByDesc('created_at')->first();

        if (!$draft || !$draft->isComplete()) {
            throw new \RuntimeException("Нет полного AI-черновика для категории #{$categoryId}");
        }

        $current = DB::table('categories')
            ->where('id', $categoryId)
            ->select('meta_title', 'meta_description', 'h1', 'seo_text_top')
            ->first();

        DB::transaction(function () use ($draft, $categoryId, $approvedBy, $current) {
            DB::table('categories')->where('id', $categoryId)->update([
                'meta_title'       => $draft->meta_title,
                'meta_description' => $draft->meta_description,
                'h1'               => $draft->h1,
                'seo_text_top'     => $draft->seo_text ?: $current?->seo_text_top,
                'updated_at'       => now(),
            ]);

            $draft->update([
                'status'      => 'published',
                'approved_by' => $approvedBy ?? auth()->user()?->email,
                'approved_at' => now(),
            ]);

            $fieldMap = [
                'meta_title'       => 'meta_title',
                'meta_description' => 'meta_description',
                'h1'               => 'h1',
            ];
            foreach ($fieldMap as $draftField => $dbField) {
                SeoRevision::record(
                    entityType: 'category',
                    entityId:   (string) $categoryId,
                    field:      $draftField,
                    oldValue:   $current?->$dbField,
                    newValue:   $draft->$draftField,
                    source:     'publish',
                    changedBy:  $approvedBy ?? auth()->user()?->email,
                    status:     'published',
                );
            }
        });

        Cache::forget('sitemap.categories');
        Cache::forget('sitemap.index');

        return $draft->fresh();
    }

    /**
     * Publish AI draft for a static page.
     */
    public function publishPageDraft(string $pageKey): void
    {
        $page = SeoPageSetting::find($pageKey);
        if (!$page || empty($page->draft_meta_title)) {
            throw new \RuntimeException("Нет AI-черновика для страницы {$pageKey}");
        }

        $page->update([
            'meta_title'             => $page->draft_meta_title,
            'meta_description'       => $page->draft_meta_description,
            'h1'                     => $page->draft_h1,
            'intro_text'             => $page->draft_intro_text,
            'draft_meta_title'       => null,
            'draft_meta_description' => null,
            'draft_h1'               => null,
            'draft_intro_text'       => null,
        ]);
    }

    /**
     * Generate SEO for a batch of product IDs.
     * Returns ['success' => [...], 'failed' => [id => error_message, ...]]
     */
    public function generateBatch(array $productIds, bool $overwritePublished = false): array
    {
        $success = [];
        $failed  = [];

        foreach ($productIds as $productId) {
            try {
                $this->checkCostLimits();
            } catch (\RuntimeException $e) {
                // Cost limit reached — stop batch
                foreach (array_slice($productIds, array_search($productId, $productIds)) as $remaining) {
                    $failed[$remaining] = $e->getMessage();
                }
                break;
            }

            try {
                $success[] = $productId;
                $this->generateForProduct((int) $productId, $overwritePublished);
            } catch (\Throwable $e) {
                array_pop($success);
                $failed[$productId] = $e->getMessage();
                Log::warning("SEO batch: failed for product #{$productId}", ['error' => $e->getMessage()]);
            }
        }

        return ['success' => $success, 'failed' => $failed];
    }

    // ─────────────────────────────────────────────────────────────────
    // Private helpers
    // ─────────────────────────────────────────────────────────────────

    /**
     * Build a rejection hint for the AI retry, listing the specific validator errors.
     * Injected as $rejectionReason into the prompt builder so it appears in the prompt.
     */
    private function buildRetryHint(array $validationErrors): string
    {
        $errorList = implode('; ', $validationErrors);
        return "Предыдущая генерация содержала следующие ошибки: {$errorList}. "
             . "Обязательно исправь все ошибки в этом ответе. "
             . "Если meta_description оборвался незаконченным предложением — "
             . "напиши полное законченное предложение до 155 символов, заканчивающееся точкой. "
             . "Если seo_title слишком длинный — сократи до 63 символов, сохранив бренд и ключевые слова.";
    }

    private function classifyBlockingWarning(array $warnings): bool
    {
        $patterns = [
            'противоречие', 'противоречит', 'не совпадает', 'несоответствие',
            'конфликт', 'ошибка в данных', 'неверные данные',
        ];
        foreach ($warnings as $warning) {
            $lower = mb_strtolower((string) $warning);
            foreach ($patterns as $pattern) {
                if (str_contains($lower, $pattern)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Unified publish policy.
     * 'manual' — SeoAiSetting::auto_publish_on_success only (unchanged behaviour).
     * 'auto'/'autopilot' — BOTH AutopilotSetting::auto_publish AND
     *                       SeoAiSetting::auto_publish_on_success must be true.
     */
    private function autoPublishEnabled(string $source = 'manual'): bool
    {
        try {
            $aiPublish = (bool) SeoAiSetting::current()->auto_publish_on_success;
            if ($source === 'auto' || $source === 'autopilot') {
                $apPublish = (bool) AutopilotSetting::where('id', 1)->value('auto_publish');
                return $apPublish && $aiPublish;
            }
            return $aiPublish;
        } catch (\Throwable) {
            return false;
        }
    }

    private function autoPublishCategoriesEnabled(): bool
    {
        try {
            return (bool) SeoAiSetting::current()->auto_publish_categories_on_success;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param string $source 'manual' | 'auto' | 'autopilot'
     *
     * For 'auto'/'autopilot' sources:
     *   • Requires at least one positive budget configured (AutopilotSetting or SeoAiSetting).
     *   • Also enforces AutopilotSetting::daily_budget_usd / monthly_budget_usd.
     *
     * For 'manual': only SeoAiSetting limits apply (zero = unlimited, unchanged behaviour).
     */
    private function checkCostLimits(string $source = 'manual'): void
    {
        $lock     = Cache::lock('seo-budget-check', 10);
        $acquired = $lock->get();

        try {
            $s = SeoAiSetting::current();

            if ($source === 'auto' || $source === 'autopilot') {
                $ap        = AutopilotSetting::current();
                $apDaily   = (float) ($ap->daily_budget_usd   ?? 0);
                $apMonthly = (float) ($ap->monthly_budget_usd ?? 0);
                $aiDaily   = (float) $s->daily_limit_usd;
                $aiMonthly = (float) $s->monthly_limit_usd;

                // Auto generation is blocked unless at least one positive budget is configured.
                if ($apDaily <= 0 && $apMonthly <= 0 && $aiDaily <= 0 && $aiMonthly <= 0) {
                    throw new BudgetLimitException(
                        'Автоматическая SEO-генерация заблокирована: не задан положительный бюджет. '
                        . 'Задайте daily_budget_usd или monthly_budget_usd в настройках автопилота.',
                        'unconfigured'
                    );
                }

                // Check AutopilotSetting-level budgets
                if ($apDaily > 0) {
                    $todayCost = AiUsageLog::todayCostUsd();
                    if ($todayCost >= $apDaily) {
                        throw new BudgetLimitException(
                            "Дневной бюджет автопилота \${$apDaily} исчерпан (потрачено \$" . number_format($todayCost, 4) . ').',
                            'daily'
                        );
                    }
                }
                if ($apMonthly > 0) {
                    $monthCost = AiUsageLog::monthCostUsd();
                    if ($monthCost >= $apMonthly) {
                        throw new BudgetLimitException(
                            "Месячный бюджет автопилота \${$apMonthly} исчерпан.",
                            'monthly'
                        );
                    }
                }
            }

            // SeoAiSetting limits apply to all sources (zero = unlimited for manual)
            if ((float) $s->daily_limit_usd > 0) {
                $todayCost = AiUsageLog::todayCostUsd();
                if ($todayCost >= (float) $s->daily_limit_usd) {
                    throw new BudgetLimitException(
                        "Дневной лимит расходов \${$s->daily_limit_usd} достигнут (потрачено \$" . number_format($todayCost, 4) . ').',
                        'daily'
                    );
                }
            }

            if ((float) $s->monthly_limit_usd > 0) {
                $monthCost = AiUsageLog::monthCostUsd();
                if ($monthCost >= (float) $s->monthly_limit_usd) {
                    throw new BudgetLimitException(
                        "Месячный лимит расходов \${$s->monthly_limit_usd} достигнут.",
                        'monthly'
                    );
                }
            }
        } catch (BudgetLimitException $e) {
            throw $e;
        } catch (\Throwable) {
            // If limit check fails (table doesn't exist yet), allow generation
        } finally {
            if ($acquired) {
                $lock->release();
            }
        }
    }

    private function resolvedModel(): string
    {
        try {
            return SeoAiSetting::current()->model;
        } catch (\Throwable) {
            return config('seo.ai.model', 'gpt-4o-mini');
        }
    }

    /**
     * Load GSC stats and top queries for a product page from gsc_page_stats /
     * gsc_page_query_stats. Returns empty arrays when GSC is not configured or
     * the product has no GSC data yet — generation must proceed without it.
     *
     * @return array{stats: array|null, queries: array}
     */
    private function loadGscDataForProduct(int $productId): array
    {
        try {
            $gscId = GscSetting::where('is_active', true)->value('id');
            if (!$gscId) {
                return ['stats' => null, 'queries' => []];
            }

            $since = Carbon::today()->subDays(28)->toDateString();

            // Aggregate page-level stats for the last 28 days
            $stats = DB::table('gsc_page_stats')
                ->where('gsc_setting_id', $gscId)
                ->where('entity_type', 'product')
                ->where('entity_id', (string) $productId)
                ->where('date', '>=', $since)
                ->selectRaw(
                    'SUM(clicks) as clicks, SUM(impressions) as impressions,
                     SUM(clicks)/NULLIF(SUM(impressions),0)*100 as ctr,
                     SUM(impressions*position)/NULLIF(SUM(impressions),0) as position'
                )
                ->first();

            // No GSC data for this product yet
            if ($stats === null || $stats->impressions === null) {
                return ['stats' => null, 'queries' => []];
            }

            // Get the canonical page URL to query the page×query table
            $pageUrl = DB::table('gsc_page_stats')
                ->where('gsc_setting_id', $gscId)
                ->where('entity_type', 'product')
                ->where('entity_id', (string) $productId)
                ->value('page');

            $queries = [];
            if ($pageUrl) {
                $rows = DB::table('gsc_page_query_stats')
                    ->where('gsc_setting_id', $gscId)
                    ->where('page', $pageUrl)
                    ->where('date', '>=', $since)
                    ->groupBy('query')
                    ->selectRaw(
                        'query, SUM(clicks) as clicks, SUM(impressions) as impressions,
                         SUM(clicks)/NULLIF(SUM(impressions),0)*100 as ctr,
                         SUM(impressions*position)/NULLIF(SUM(impressions),0) as position'
                    )
                    ->orderByDesc('impressions')
                    ->limit(10)
                    ->get();

                foreach ($rows as $row) {
                    $queries[] = [
                        'query'       => $row->query,
                        'clicks'      => (int)   $row->clicks,
                        'impressions' => (int)   $row->impressions,
                        'ctr'         => round((float) $row->ctr, 1),
                        'position'    => round((float) $row->position, 1),
                    ];
                }
            }

            return [
                'stats' => [
                    'clicks'      => (int)   $stats->clicks,
                    'impressions' => (int)   $stats->impressions,
                    'ctr'         => round((float) $stats->ctr, 1),
                    'position'    => round((float) $stats->position, 1),
                ],
                'queries' => $queries,
            ];
        } catch (\Throwable $e) {
            Log::info('SeoGenerationService: GSC data load skipped', ['product_id' => $productId, 'error' => $e->getMessage()]);
            return ['stats' => null, 'queries' => []];
        }
    }

    /**
     * Extract brand signals from product names in a category when structured brand_id is sparse.
     * Uses the same brand dictionary as extractBrandFromText.
     */
    private function extractBrandsFromCategoryProducts(int $categoryId): array
    {
        try {
            $brands = Cache::remember('seo:brand-names', 3600, fn () =>
                DB::table('brands')
                    ->whereNotNull('name')
                    ->where('name', '!=', '')
                    ->where('name', '!=', 'No brand')
                    ->where(DB::raw('CHAR_LENGTH(name)'), '>=', 3)
                    ->pluck('name')
                    ->toArray()
            );

            $names = DB::table('products')
                ->where('category_id', $categoryId)
                ->whereNull('deleted_at')
                ->limit(50)
                ->pluck('name')
                ->toArray();

            $found = [];
            foreach ($brands as $brand) {
                $escaped = preg_quote(mb_strtolower($brand), '/');
                $pattern = '/(?<![a-zа-яёa-z0-9])' . $escaped . '(?![a-zа-яё0-9])/ui';
                foreach ($names as $name) {
                    if (preg_match($pattern, mb_strtolower($name))) {
                        $found[] = $brand;
                        break;
                    }
                }
            }
            return array_unique($found);
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Try to identify a brand from product name / description when no structured brand_id exists.
     * Only returns a brand when the match is unambiguous (exactly one brand matched, length >= 3).
     * Returns null if no confident match — never invents a brand.
     */
    private function extractBrandFromText(?string $name, ?string $description): ?string
    {
        if (!$name) {
            return null;
        }

        try {
            $brands = Cache::remember('seo:brand-names', 3600, fn () =>
                DB::table('brands')
                    ->whereNotNull('name')
                    ->where('name', '!=', '')
                    ->where('name', '!=', 'No brand')
                    ->where(DB::raw('CHAR_LENGTH(name)'), '>=', 3)
                    ->pluck('name')
                    ->toArray()
            );

            $haystack = mb_strtolower($name . ' ' . ($description ?? ''));
            $matched  = [];

            foreach ($brands as $brand) {
                $escaped = preg_quote(mb_strtolower($brand), '/');
                if (preg_match('/(?<![a-zа-яёa-z0-9])' . $escaped . '(?![a-zа-яё0-9])/ui', $haystack)) {
                    $matched[] = $brand;
                }
            }

            // Only trust an unambiguous single match
            return count($matched) === 1 ? $matched[0] : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
