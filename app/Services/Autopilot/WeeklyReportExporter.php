<?php

namespace App\Services\Autopilot;

use App\Models\AutopilotReport;
use App\Models\AutopilotSetting;
use App\Models\GscSetting;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

/**
 * Generates a weekly ZIP report with 20 files:
 *
 * Historical CSVs (full accumulated data, no period filter):
 *   GSC_DAILY.csv, GSC_PAGES.csv, GSC_QUERIES.csv, GSC_QUERY_PAGE.csv,
 *   GSC_COUNTRIES.csv, GSC_DEVICES.csv, GSC_LOGS.csv,
 *   SEO_PRODUCTS.csv, SEO_CATEGORIES.csv, SEO_REVISIONS.csv (all history)
 *
 * Period-scoped CSVs (filtered to report period):
 *   SEO_BATCHES.csv, SEO_OPPORTUNITIES.csv, SEO_MONITORING.csv,
 *   AI_USAGE.csv, ERRORS.csv, SEO_PAGES.csv
 *
 * Meta files:
 *   SUMMARY.md, SETTINGS.json, ANALYSIS_PROMPT.md, MANIFEST.json
 */
class WeeklyReportExporter
{
    private Carbon $periodFrom;
    private Carbon $periodTo;
    private string $tmpDir;

    /** Row counts for each file (used by manifest). */
    private array $rowCounts = [];

    /** Data ranges for each historical file (used by manifest). */
    private array $dataRanges = [];

    public function generate(AutopilotReport $report): void
    {
        $this->periodFrom = Carbon::parse($report->period_from);
        $this->periodTo   = Carbon::parse($report->period_to);
        $this->tmpDir     = sys_get_temp_dir() . '/autopilot_report_' . $report->id . '_' . uniqid();

        if (!mkdir($this->tmpDir, 0755, true) && !is_dir($this->tmpDir)) {
            throw new \RuntimeException("Cannot create temp dir: {$this->tmpDir}");
        }

        try {
            $fileNames = $this->writeAllFiles();
            $zipPath   = $this->buildZip($fileNames, $report->id);
            $stored    = $this->storeZip($zipPath, $report->id);

            $bytes           = Storage::size($stored);
            $recommendations = $this->buildRecommendations();
            $report->markReady($stored, $bytes, $recommendations);
        } finally {
            $this->cleanup();
        }
    }

    // ─── Orchestration ─────────────────────────────────────────────────

    private function writeAllFiles(): array
    {
        $gscId = GscSetting::active()?->id;

        $fileNames = [
            'SUMMARY.md', 'ANALYSIS_PROMPT.md', 'SETTINGS.json',
            // Historical GSC (full accumulated data)
            'GSC_DAILY.csv', 'GSC_PAGES.csv', 'GSC_QUERIES.csv', 'GSC_QUERY_PAGE.csv',
            'GSC_COUNTRIES.csv', 'GSC_DEVICES.csv', 'GSC_LOGS.csv',
            // Historical SEO (full)
            'SEO_PRODUCTS.csv', 'SEO_CATEGORIES.csv', 'SEO_REVISIONS.csv', 'SEO_PAGES.csv',
            // Period-scoped
            'SEO_BATCHES.csv', 'SEO_OPPORTUNITIES.csv', 'SEO_MONITORING.csv',
            'AI_USAGE.csv', 'ERRORS.csv',
        ];

        // ── Meta (string) ──────────────────────────────────────────────
        $this->writeString('SUMMARY.md',         $this->buildSummary());
        $this->writeString('SETTINGS.json',      $this->exportSettings());
        $this->writeString('ANALYSIS_PROMPT.md', $this->exportAnalysisPrompt());

        // ── Historical GSC (full history, lazy streaming) ─────────────
        $this->exportGscDaily($gscId);
        $this->exportGscPages($gscId);
        $this->exportGscQueries($gscId);
        $this->exportGscQueryPage($gscId);

        // ── Historical GSC (full history, small — string) ─────────────
        $this->writeString('GSC_COUNTRIES.csv', $this->exportGscCountriesStr($gscId));
        $this->writeString('GSC_DEVICES.csv',   $this->exportGscDevicesStr($gscId));
        $this->writeString('GSC_LOGS.csv',      $this->exportGscLogsStr($gscId));

        // ── Historical SEO (full, lazy) ───────────────────────────────
        $this->exportSeoProducts();
        $this->exportSeoCategories();
        $this->exportSeoRevisions();
        $this->writeString('SEO_PAGES.csv', $this->exportSeoPagesStr());

        // ── Period-scoped ─────────────────────────────────────────────
        $this->exportSeoBatches();
        $this->exportSeoOpportunities();
        $this->exportSeoMonitoring();
        $this->writeString('AI_USAGE.csv', $this->exportAiUsageStr());
        $this->writeString('ERRORS.csv',   $this->exportErrorsStr());

        // ── Manifest (computed from files already on disk) ─────────────
        $this->writeString('MANIFEST.json', $this->buildManifest($fileNames));
        $fileNames[] = 'MANIFEST.json';

        return $fileNames;
    }

    // ─── File helpers ──────────────────────────────────────────────────

    private function writeString(string $filename, string $content): void
    {
        file_put_contents($this->tmpDir . '/' . $filename, $content);
        $this->rowCounts[$filename] = max(0, substr_count($content, "\n") - 1);
    }

    private function writeLazyCsv(string $filename, array $headers, iterable $rows, string $scope = 'full_history'): void
    {
        $path    = $this->tmpDir . '/' . $filename;
        $fh      = fopen($path, 'w');
        fputs($fh, "\xEF\xBB\xBF"); // UTF-8 BOM for Excel
        fputcsv($fh, $headers, ';');

        $count   = 0;
        $minDate = null;
        $maxDate = null;

        foreach ($rows as $row) {
            $arr = is_array($row) ? array_values($row) : array_values((array) $row);

            // Sanitize: prevent formula injection in spreadsheets
            $arr = array_map(function ($v) {
                $s = (string) $v;
                return (strlen($s) > 0 && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true))
                    ? "'" . $s
                    : $s;
            }, $arr);

            fputcsv($fh, $arr, ';');
            $count++;

            // Track date range if the row has a 'date' field
            if (is_object($row) && isset($row->date)) {
                $d = $row->date;
                if ($minDate === null || $d < $minDate) $minDate = $d;
                if ($maxDate === null || $d > $maxDate) $maxDate = $d;
            }
        }

        fclose($fh);
        $this->rowCounts[$filename]  = $count;
        $this->dataRanges[$filename] = [
            'scope'    => $scope,
            'min_date' => $minDate,
            'max_date' => $maxDate,
        ];
    }

    // ─── Summary ──────────────────────────────────────────────────────

    private function buildSummary(): string
    {
        $from = $this->periodFrom->format('d.m.Y');
        $to   = $this->periodTo->format('d.m.Y');
        $gen  = now()->format('d.m.Y H:i');

        $stats      = $this->weeklyOptimizationStats();
        $gscStats   = $this->weeklyGscStats();
        $aiStats    = $this->weeklyAiStats();
        $monitoring = $this->weeklyMonitoringStats();
        $gscCoverage = $this->gscCoverageStats();

        $lines = [
            "# Еженедельный отчёт SEO Автопилота",
            "",
            "**Период:** {$from} — {$to}",
            "**Сформирован:** {$gen} UTC",
            "",
            "## Оптимизации за период",
            "- Всего: {$stats['total']}",
            "- Опубликовано: {$stats['published']}",
            "- Отклонено: {$stats['rejected']}",
            "- AI пропустил (уже оптимально): {$stats['skipped_by_ai']}",
            "",
            "## AI расходы за период",
            "- Автопилот: \${$aiStats['autopilot_cost']}",
            "- Общие AI: \${$aiStats['total_cost']}",
            "- Запросов автопилота: {$aiStats['requests']}",
            "",
            "## GSC (сайт за период)",
            "- Клики: {$gscStats['clicks']}",
            "- Показы: {$gscStats['impressions']}",
            "- CTR: {$gscStats['ctr']}%",
            "- Ср. позиция: {$gscStats['position']}",
            "",
            "## Накопленные данные GSC",
            "- daily_stats: {$gscCoverage['daily_rows']} строк ({$gscCoverage['daily_range']})",
            "- page_stats: {$gscCoverage['page_rows']} строк, {$gscCoverage['page_urls']} уникальных URL",
            "- query_stats: {$gscCoverage['query_rows']} строк, {$gscCoverage['query_terms']} запросов",
            "- page_query_stats: {$gscCoverage['pq_rows']} строк",
            "- Сопоставление URL (entity): {$gscCoverage['entity_mapping_pct']}% (всё время), {$gscCoverage['recent_mapping_pct']}% (последние 28 дней)",
            "  - product: {$gscCoverage['mapped_product']} URL",
            "  - category: {$gscCoverage['mapped_category']} URL",
            "  - page: {$gscCoverage['mapped_page']} URL",
            "  - null (несопоставлено): {$gscCoverage['mapped_null']} URL ({$gscCoverage['null_rows']} строк)",
            "",
            "## Мониторинг эффективности",
            "- Всего на контроле: {$monitoring['total']}",
            "- Положительная динамика: {$monitoring['positive']}",
            "- Нейтральная: {$monitoring['neutral']}",
            "- Отрицательная: {$monitoring['negative']}",
            "- Нет данных: {$monitoring['insufficient']}",
            "",
        ];

        $recs = (new EffectivenessMonitor())->buildScalingRecommendations();
        $lines[] = "## Рекомендации по масштабированию";
        foreach ($recs as $r) {
            $lines[] = "- {$r}";
        }

        return implode("\n", $lines);
    }

    private function exportSettings(): string
    {
        try {
            $s = AutopilotSetting::current()->toArray();
            unset($s['system_prompt_autopilot']);
        } catch (\Throwable) {
            $s = [];
        }
        return json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }

    private function exportAnalysisPrompt(): string
    {
        $domain  = config('app.url', 'https://автохимия.kz');
        $from    = $this->periodFrom->format('d.m.Y');
        $to      = $this->periodTo->format('d.m.Y');
        $gen     = now()->format('d.m.Y H:i');

        $customPrompt = '';
        try {
            $s = AutopilotSetting::current();
            if ($s->system_prompt_autopilot) {
                $customPrompt = "\n\n---\n**Кастомный системный промпт автопилота:**\n\n" . $s->system_prompt_autopilot;
            }
        } catch (\Throwable) {}

        return <<<PROMPT
# Задание для независимого анализа SEO Автопилота

**Домен:** {$domain}
**Период отчёта:** {$from} — {$to}
**Сформировано:** {$gen} UTC
**Версия алгоритма:** autopilot-1.0

Это ZIP-архив содержит полную выгрузку данных SEO-автопилота сайта. Проведите независимый анализ
по следующим разделам. Для каждого вывода разделяйте **факты** (подтверждённые числами из файлов)
и **гипотезы** (требующие дополнительной проверки).

---

## 1. Качество входных данных GSC

Файлы: GSC_DAILY.csv, GSC_PAGES.csv, GSC_QUERIES.csv, GSC_QUERY_PAGE.csv, GSC_COUNTRIES.csv, GSC_DEVICES.csv

- Проверьте полноту временного ряда: есть ли пробелы в GSC_DAILY?
- Сравните суммарные клики/показы GSC_DAILY vs GSC_PAGES vs GSC_QUERIES. Объясните расхождения.
- Оцените охват entity_mapping (колонка "Тип" в GSC_PAGES): какой % URL сопоставлен с товарами и категориями?
- Если GSC_QUERY_PAGE.csv пуст — зафиксируйте как ограничение (Сценарий C "Запросы" недоступен).

## 2. Анализ динамики SEO

Файлы: GSC_DAILY.csv, SEO_REVISIONS.csv, SEO_BATCHES.csv

- Есть ли корреляция между датами публикации SEO (SEO_REVISIONS) и изменением кликов/позиций (GSC_DAILY)?
- Как менялась средняя позиция и CTR за доступный период?
- Выделите страницы с наибольшим ростом/спадом по кликам (GSC_PAGES).

## 3. Эффективность изменений автопилота

Файлы: SEO_MONITORING.csv, SEO_OPPORTUNITIES.csv

- Для страниц с заполненными cp14/cp28 — какова доля положительной динамики?
- Есть ли паттерны в отклонённых возможностях (колонка skip_reason/rejection_reason)?
- Оцените качество алгоритма выбора приоритетов (priority_score vs фактический результат).

## 4. Анализ перспективных запросов и страниц

Файлы: GSC_QUERIES.csv, GSC_PAGES.csv, GSC_QUERY_PAGE.csv

- Выделите топ-20 запросов с высокими показами и низким CTR (< 2%) — потенциал роста.
- Выделите страницы на позициях 4–20 с достаточным числом показов (> 50) — Сценарий B.

## 5. Анализ ошибок алгоритма

Файлы: ERRORS.csv, SEO_OPPORTUNITIES.csv (колонка skip_reason)

- Какие типы ошибок встречаются чаще всего?
- Есть ли системные проблемы (бюджет, данные, конфликты версий)?

## 6. Оценка расходов AI

Файлы: AI_USAGE.csv, SETTINGS.json

- Средняя стоимость оптимизации.
- Соотношение primary/quality модели.
- Динамика расходов по неделям (если история > 1 месяца).

## 7. Рекомендации по следующему периоду

- Оптимальное число страниц для оптимизации в сутки (max_pages_per_day).
- Корректировка порогов показов под реальный трафик сайта.
- Приоритетные сценарии для данного сайта (A/B/C/D).
- Нужно ли восстановить page+query данные (GSC_QUERY_PAGE.csv)?

---

**Формат ответа:** структурируйте по разделам 1–7. Для каждого числового вывода указывайте
источник (имя файла и колонка). Гипотезы помечайте "⚠ Гипотеза:" и указывайте, что нужно
проверить для подтверждения.{$customPrompt}
PROMPT;
    }

    // ─── Historical GSC exports (full data, no period filter) ──────────

    private function exportGscDaily(?int $gscId): void
    {
        $rows = $gscId ? DB::table('gsc_daily_stats')
            ->where('gsc_setting_id', $gscId)
            ->orderBy('date')
            ->select(['date', 'clicks', 'impressions', 'ctr', 'position'])
            ->lazy() : [];

        $this->writeLazyCsv('GSC_DAILY.csv', ['Дата', 'Клики', 'Показы', 'CTR', 'Позиция'], $rows, 'full_history');
    }

    private function exportGscPages(?int $gscId): void
    {
        $rows = $gscId ? DB::table('gsc_page_stats')
            ->where('gsc_setting_id', $gscId)
            ->select(['date', 'page', 'entity_type', 'entity_id', 'clicks', 'impressions', 'ctr', 'position'])
            ->orderBy('date', 'desc')
            ->orderByDesc('impressions')
            ->lazy() : [];

        $this->writeLazyCsv('GSC_PAGES.csv',
            ['Дата', 'URL', 'Тип', 'ID сущности', 'Клики', 'Показы', 'CTR%', 'Позиция'],
            $rows, 'full_history');
    }

    private function exportGscQueries(?int $gscId): void
    {
        $rows = $gscId ? DB::table('gsc_query_stats')
            ->where('gsc_setting_id', $gscId)
            ->select(['date', 'query', 'clicks', 'impressions', 'ctr', 'position'])
            ->orderBy('date', 'desc')
            ->orderByDesc('impressions')
            ->lazy() : [];

        $this->writeLazyCsv('GSC_QUERIES.csv',
            ['Дата', 'Запрос', 'Клики', 'Показы', 'CTR%', 'Позиция'],
            $rows, 'full_history');
    }

    private function exportGscQueryPage(?int $gscId): void
    {
        $rows = $gscId ? DB::table('gsc_page_query_stats')
            ->where('gsc_setting_id', $gscId)
            ->select(['date', 'page', 'query', 'clicks', 'impressions', 'ctr', 'position'])
            ->orderBy('date', 'desc')
            ->orderByDesc('impressions')
            ->lazy() : [];

        $this->writeLazyCsv('GSC_QUERY_PAGE.csv',
            ['Дата', 'URL страницы', 'Запрос', 'Клики', 'Показы', 'CTR%', 'Позиция'],
            $rows, 'full_history');
    }

    private function exportGscCountriesStr(?int $gscId): string
    {
        $rows = $gscId ? DB::table('gsc_country_stats')
            ->where('gsc_setting_id', $gscId)
            ->groupBy('country')
            ->selectRaw('country, SUM(clicks) as clicks, SUM(impressions) as impressions')
            ->orderByDesc('clicks')
            ->get()
            ->toArray() : [];

        return $this->toCsv(['Страна', 'Клики', 'Показы'], $rows, 'GSC_COUNTRIES.csv');
    }

    private function exportGscDevicesStr(?int $gscId): string
    {
        $rows = $gscId ? DB::table('gsc_device_stats')
            ->where('gsc_setting_id', $gscId)
            ->groupBy('device')
            ->selectRaw('device, SUM(clicks) as clicks, SUM(impressions) as impressions')
            ->orderByDesc('clicks')
            ->get()
            ->toArray() : [];

        return $this->toCsv(['Устройство', 'Клики', 'Показы'], $rows, 'GSC_DEVICES.csv');
    }

    private function exportGscLogsStr(?int $gscId): string
    {
        $rows = $gscId ? DB::table('gsc_sync_logs')
            ->where('gsc_setting_id', $gscId)
            ->orderByDesc('created_at')
            ->limit(200)
            ->get(['type', 'status', 'date_from', 'date_to', 'rows_imported', 'started_at', 'completed_at', 'error_message'])
            ->toArray() : [];

        return $this->toCsv(['Тип', 'Статус', 'От', 'До', 'Строк', 'Начало', 'Конец', 'Ошибка'], $rows, 'GSC_LOGS.csv');
    }

    // ─── Historical SEO exports (full, lazy) ───────────────────────────

    // Adapted for Autohimiki: queries products + brands + seo_drafts directly
    private function exportSeoProducts(): void
    {
        try {
            $excluded = AutopilotSetting::current()->excluded_entity_keys ?? [];
            $excludedIds = array_filter(array_map(function ($k) {
                if (str_starts_with($k, 'product:')) return substr($k, 8);
                return null;
            }, $excluded));
        } catch (\Throwable) {
            $excludedIds = [];
        }
        $excludedSet = array_flip($excludedIds);

        $rows = DB::table('products as p')
            ->leftJoin('brands as b', 'b.id', '=', 'p.brand_id')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->leftJoin('seo_drafts as sd', function ($j) {
                $j->on('sd.entity_id', '=', DB::raw('CAST(p.id AS CHAR)'))
                  ->where('sd.entity_type', '=', 'product');
            })
            ->whereNotNull('p.meta_title')
            ->orWhereNotNull('sd.id')
            ->select(
                'p.id', 'p.name', 'b.name as brand', 'p.slug', 'c.name as category_name',
                'p.meta_title', 'p.meta_description', 'p.h1',
                'sd.status as draft_status', 'sd.has_blocking_warnings',
                'p.updated_at'
            )
            ->orderByDesc('p.updated_at')
            ->lazy();

        $headers = [
            'ID', 'Название', 'Бренд', 'Slug', 'Публичный URL', 'Категория',
            'SEO Title (live)', 'Meta Description (live)', 'H1 (live)',
            'Статус черновика', 'Блокирующие предупреждения', 'Запрет автооптимизации', 'Обновлено',
        ];

        $path = $this->tmpDir . '/SEO_PRODUCTS.csv';
        $fh   = fopen($path, 'w');
        fputs($fh, "\xEF\xBB\xBF");
        fputcsv($fh, $headers, ';');
        $count = 0;

        foreach ($rows as $row) {
            $url      = '/product/' . ($row->slug ?? $row->id);
            $excl     = isset($excludedSet[(string) $row->id]) ? 'да' : 'нет';
            $arr = [
                $row->id,
                $row->name,
                $row->brand ?? '',
                $row->slug ?? '',
                $url,
                $row->category_name ?? '',
                $row->meta_title ?? '',
                $row->meta_description ?? '',
                $row->h1 ?? '',
                $row->draft_status ?? 'нет черновика',
                ($row->has_blocking_warnings ?? false) ? 'да' : 'нет',
                $excl,
                $row->updated_at ?? '',
            ];
            $arr = array_map(fn ($v) => (strlen((string)$v) > 0 && in_array(((string)$v)[0], ['=','+','-','@'], true)) ? "'" . $v : $v, $arr);
            fputcsv($fh, $arr, ';');
            $count++;
        }

        fclose($fh);
        $this->rowCounts['SEO_PRODUCTS.csv'] = $count;
        $this->dataRanges['SEO_PRODUCTS.csv'] = ['scope' => 'full_history', 'min_date' => null, 'max_date' => null];
    }

    // Adapted for Autohimiki: queries categories table with recursive count via products.category_id
    private function exportSeoCategories(): void
    {
        $recursiveCounts = $this->buildRecursiveProductCounts();

        $rows = DB::table('categories as c')
            ->leftJoin('categories as p', 'p.id', '=', 'c.parent_id')
            ->whereNotNull('c.meta_title')
            ->selectRaw('
                c.id, c.name, c.slug,
                c.parent_id,
                p.name as parent_name,
                p.slug as parent_slug,
                c.meta_title, c.meta_description, c.h1, c.seo_text_top,
                c.updated_at,
                (SELECT COUNT(*) FROM products WHERE category_id = c.id) as product_count_direct
            ')
            ->orderByDesc('c.updated_at')
            ->lazy();

        $headers = [
            'ID', 'Название', 'Slug', 'Публичный URL',
            'ID родителя', 'Название родителя',
            'SEO Title (live)', 'Meta Description (live)', 'H1 (live)', 'SEO текст (топ)',
            'Товаров (прямых)', 'Товаров (всего с дочерними)', 'Обновлено',
        ];

        $path = $this->tmpDir . '/SEO_CATEGORIES.csv';
        $fh   = fopen($path, 'w');
        fputs($fh, "\xEF\xBB\xBF");
        fputcsv($fh, $headers, ';');
        $count = 0;

        foreach ($rows as $row) {
            $url = '/category/' . $row->slug;
            $directCount    = (int) ($row->product_count_direct ?? 0);
            $recursiveCount = $recursiveCounts[$row->id] ?? $directCount;
            $arr = [
                $row->id,
                $row->name,
                $row->slug ?? '',
                $url,
                $row->parent_id ?? '',
                $row->parent_name ?? '',
                $row->meta_title ?? '',
                $row->meta_description ?? '',
                $row->h1 ?? '',
                mb_substr($row->seo_text_top ?? '', 0, 500),
                $directCount,
                $recursiveCount,
                $row->updated_at ?? '',
            ];
            $arr = array_map(fn ($v) => (strlen((string)$v) > 0 && in_array(((string)$v)[0], ['=','+','-','@'], true)) ? "'" . $v : $v, $arr);
            fputcsv($fh, $arr, ';');
            $count++;
        }

        fclose($fh);
        $this->rowCounts['SEO_CATEGORIES.csv'] = $count;
        $this->dataRanges['SEO_CATEGORIES.csv'] = ['scope' => 'full_history', 'min_date' => null, 'max_date' => null];
    }

    /**
     * Build a map of category_id → recursive product count (all descendants).
     * Uses a WITH RECURSIVE CTE for correctness on deep trees.
     * Autohimiki: products are linked via products.category_id FK directly.
     *
     * @return array<int|string, int>
     */
    private function buildRecursiveProductCounts(): array
    {
        try {
            $rows = DB::select("
                WITH RECURSIVE subtree AS (
                    SELECT id AS root_id, id AS node_id
                    FROM categories
                    UNION ALL
                    SELECT s.root_id, c.id
                    FROM categories c
                    INNER JOIN subtree s ON s.node_id = c.parent_id
                )
                SELECT s.root_id AS category_id, COUNT(p.id) AS total_products
                FROM subtree s
                INNER JOIN products p ON p.category_id = s.node_id
                GROUP BY s.root_id
            ");

            $map = [];
            foreach ($rows as $r) {
                $map[$r->category_id] = (int) $r->total_products;
            }
            return $map;
        } catch (\Throwable $e) {
            Log::warning('WeeklyReportExporter: recursive category count failed', ['e' => $e->getMessage()]);
            return [];
        }
    }

    private function exportSeoRevisions(): void
    {
        $rows = DB::table('seo_revisions')
            ->select(['entity_type', 'entity_id', 'field', 'old_value', 'new_value', 'changed_by', 'source', 'ai_model', 'status', 'created_at'])
            ->orderByDesc('created_at')
            ->lazy();

        $this->writeLazyCsv('SEO_REVISIONS.csv',
            ['Тип', 'ID', 'Поле', 'Старое значение', 'Новое значение', 'Изменил', 'Источник', 'AI модель', 'Статус', 'Дата'],
            $rows, 'full_history');
    }

    private function exportSeoPagesStr(): string
    {
        try {
            $rows = DB::table('seo_page_settings')
                ->get(['page_key', 'meta_title', 'meta_description', 'h1', 'updated_at'])
                ->toArray();
        } catch (\Throwable) {
            $rows = [];
        }

        return $this->toCsv(['Страница', 'SEO Title', 'Meta Description', 'H1', 'Обновлено'], $rows, 'SEO_PAGES.csv');
    }

    // ─── Period-scoped exports ─────────────────────────────────────────

    private function exportSeoBatches(): void
    {
        $rows = DB::table('seo_generation_batches')
            ->select(['id', 'filter_description', 'type', 'status', 'total_items', 'success_count', 'error_count', 'actual_cost_usd', 'created_at'])
            ->whereBetween('created_at', [$this->periodFrom, $this->periodTo->copy()->endOfDay()])
            ->orderByDesc('created_at')
            ->lazy();

        $this->writeLazyCsv('SEO_BATCHES.csv',
            ['ID', 'Описание', 'Тип', 'Статус', 'Всего', 'Успех', 'Ошибок', 'Стоимость', 'Дата'],
            $rows, 'period');
    }

    private function exportSeoOpportunities(): void
    {
        $rows = DB::table('autopilot_opportunities')
            ->select(['id', 'run_id', 'entity_type', 'entity_id', 'scenario', 'priority_score', 'status', 'skip_reason', 'impressions_28d', 'clicks_28d', 'avg_position_28d', 'avg_ctr_28d', 'identified_at'])
            ->orderByDesc('identified_at')
            ->lazy();

        $this->writeLazyCsv('SEO_OPPORTUNITIES.csv',
            ['ID', 'ID запуска', 'Тип', 'ID сущности', 'Сценарий', 'Приоритет', 'Статус', 'Причина пропуска', 'Показы 28д', 'Клики 28д', 'Позиция', 'CTR', 'Дата'],
            $rows, 'full_history');
    }

    private function exportSeoMonitoring(): void
    {
        $rows = DB::table('autopilot_monitoring as am')
            ->leftJoin('autopilot_optimizations as ao', 'ao.id', '=', 'am.optimization_id')
            ->select(
                'am.id', 'am.entity_type', 'am.entity_id', 'am.status',
                'am.baseline_clicks', 'am.baseline_impressions', 'am.baseline_position',
                'am.cp7_clicks', 'am.cp14_clicks', 'am.cp28_clicks', 'am.cp56_clicks',
                'ao.published_at', 'am.status_updated_at', 'am.created_at'
            )
            ->orderByDesc('am.created_at')
            ->lazy();

        $this->writeLazyCsv('SEO_MONITORING.csv',
            ['ID', 'Тип', 'ID сущности', 'Статус', 'Базовые клики', 'Базовые показы', 'Базовая позиция', 'cp7 клики', 'cp14 клики', 'cp28 клики', 'cp56 клики', 'Опубликовано', 'Обновлено', 'Создано'],
            $rows, 'full_history');
    }

    private function exportAiUsageStr(): string
    {
        $rows = DB::table('ai_usage_logs')
            ->whereBetween('created_at', [$this->periodFrom, $this->periodTo->copy()->endOfDay()])
            ->where('status', 'success')
            ->orderByDesc('created_at')
            ->get(['entity_type', 'entity_id', 'model', 'input_tokens', 'output_tokens', 'cost_usd', 'prompt_version', 'duration_ms', 'created_at'])
            ->toArray();

        return $this->toCsv(['Тип сущности', 'ID', 'Модель', 'Вход. токены', 'Исх. токены', 'Стоимость', 'Версия промпта', 'Длительность ms', 'Дата'], $rows, 'AI_USAGE.csv', 'period');
    }

    private function exportErrorsStr(): string
    {
        $periodEnd = $this->periodTo->copy()->endOfDay();

        $runs = DB::table('autopilot_runs')
            ->where('status', 'failed')
            ->orderByDesc('created_at')
            ->get(['type', 'error_message', 'created_at'])
            ->toArray();

        $opts = DB::table('autopilot_optimizations')
            ->where('status', 'rejected')
            ->orderByDesc('created_at')
            ->get(['entity_type', 'entity_id', 'rejection_reason', 'created_at'])
            ->toArray();

        $mapped = array_merge(
            array_map(function ($r) use ($periodEnd) {
                $inPeriod = Carbon::parse($r->created_at)->between($this->periodFrom, $periodEnd);
                return (object)[
                    'period'  => $inPeriod ? 'текущий' : 'исторический',
                    'source'  => 'цикл:' . ($r->type ?? ''),
                    'entity'  => '',
                    'message' => $r->error_message,
                    'date'    => $r->created_at,
                ];
            }, $runs),
            array_map(function ($o) use ($periodEnd) {
                $inPeriod = Carbon::parse($o->created_at)->between($this->periodFrom, $periodEnd);
                return (object)[
                    'period'  => $inPeriod ? 'текущий' : 'исторический',
                    'source'  => 'оптимизация',
                    'entity'  => "{$o->entity_type}:{$o->entity_id}",
                    'message' => $o->rejection_reason,
                    'date'    => $o->created_at,
                ];
            }, $opts)
        );

        return $this->toCsv(['Период', 'Источник', 'Сущность', 'Сообщение', 'Дата'], $mapped, 'ERRORS.csv');
    }

    // ─── Manifest ─────────────────────────────────────────────────────

    private function buildManifest(array $fileNames): string
    {
        $domain  = config('app.url', '');

        $columnMap = [
            'GSC_DAILY.csv'        => 'Дата;Клики;Показы;CTR;Позиция',
            'GSC_PAGES.csv'        => 'Дата;URL;Тип;ID сущности;Клики;Показы;CTR%;Позиция',
            'GSC_QUERIES.csv'      => 'Дата;Запрос;Клики;Показы;CTR%;Позиция',
            'GSC_QUERY_PAGE.csv'   => 'Дата;URL страницы;Запрос;Клики;Показы;CTR%;Позиция',
            'GSC_COUNTRIES.csv'    => 'Страна;Клики;Показы',
            'GSC_DEVICES.csv'      => 'Устройство;Клики;Показы',
            'GSC_LOGS.csv'         => 'Тип;Статус;От;До;Строк;Начало;Конец;Ошибка',
            'SEO_PRODUCTS.csv'     => 'ID;Название;Бренд;Slug;Публичный URL;Категория;SEO Title (live);Meta Description (live);H1 (live);Статус черновика;Блокирующие предупреждения;Запрет автооптимизации;Обновлено',
            'SEO_CATEGORIES.csv'   => 'ID;Название;Slug;Публичный URL;ID родителя;Название родителя;SEO Title (live);Meta Description (live);H1 (live);SEO текст (топ);Товаров (прямых);Товаров (всего с дочерними);Обновлено',
            'SEO_REVISIONS.csv'    => 'Тип;ID;Поле;Старое значение;Новое значение;Изменил;Источник;AI модель;Статус;Дата',
            'SEO_PAGES.csv'        => 'Страница;SEO Title;Meta Description;H1;Обновлено',
            'SEO_BATCHES.csv'      => 'ID;Описание;Тип;Статус;Всего;Успех;Ошибок;Стоимость;Дата',
            'SEO_OPPORTUNITIES.csv'=> 'ID;ID запуска;Тип;ID сущности;Сценарий;Приоритет;Статус;Причина пропуска;Показы 28д;Клики 28д;Позиция;CTR;Дата',
            'SEO_MONITORING.csv'   => 'ID;Тип;ID сущности;Статус;Базовые клики;Базовые показы;Базовая позиция;cp7 клики;cp14 клики;cp28 клики;cp56 клики;Опубликовано;Обновлено;Создано',
            'AI_USAGE.csv'         => 'Тип сущности;ID;Модель;Вход. токены;Исх. токены;Стоимость;Версия промпта;Длительность ms;Дата',
            'ERRORS.csv'           => 'Период;Источник;Сущность;Сообщение;Дата',
        ];

        $notes = [];
        if (($this->rowCounts['GSC_QUERY_PAGE.csv'] ?? 0) === 0) {
            $notes['GSC_QUERY_PAGE.csv'] = 'Пусто: данные page×query не были импортированы. Запустите: php artisan gsc:sync-missing-dimensions --dim=page_query';
        }

        $entries = [];
        foreach ($fileNames as $name) {
            $path = $this->tmpDir . '/' . $name;
            if (!file_exists($path)) continue;

            $rows      = $this->rowCounts[$name] ?? 0;
            $range     = $this->dataRanges[$name] ?? ['scope' => 'unknown', 'min_date' => null, 'max_date' => null];
            $isHistory = ($range['scope'] === 'full_history');

            $entries[$name] = [
                'size'        => filesize($path),
                'sha256'      => hash_file('sha256', $path),
                'rows'        => $rows,
                'scope'       => $range['scope'] ?? 'unknown',
                'date_range'  => $isHistory ? ['min' => $range['min_date'], 'max' => $range['max_date']] : null,
                'complete'    => $rows > 0 || !$isHistory,
                'columns'     => $columnMap[$name] ?? null,
                'notes'       => $notes[$name] ?? null,
            ];
        }

        return json_encode([
            'format_version' => '2.0',
            'generated_at'   => now()->toIso8601String(),
            'domain'         => $domain,
            'period_from'    => $this->periodFrom->toDateString(),
            'period_to'      => $this->periodTo->toDateString(),
            'files'          => $entries,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }

    // ─── ZIP + storage ─────────────────────────────────────────────────

    private function buildZip(array $fileNames, int $reportId): string
    {
        $zipPath = $this->tmpDir . "/autopilot_report_{$reportId}.zip";
        $zip     = new ZipArchive();

        if ($zip->open($zipPath, ZipArchive::CREATE) !== true) {
            throw new \RuntimeException("Cannot create ZIP: {$zipPath}");
        }

        foreach ($fileNames as $name) {
            $path = $this->tmpDir . '/' . $name;
            if (file_exists($path)) {
                $zip->addFile($path, $name);
            }
        }

        $zip->close();
        return $zipPath;
    }

    private function storeZip(string $zipPath, int $reportId): string
    {
        $storagePath = "autopilot_reports/report_{$reportId}_" . $this->periodFrom->format('Y-m-d') . '.zip';
        Storage::put($storagePath, file_get_contents($zipPath));
        return $storagePath;
    }

    private function cleanup(): void
    {
        try {
            if (is_dir($this->tmpDir)) {
                array_map('unlink', glob($this->tmpDir . '/*') ?: []);
                rmdir($this->tmpDir);
            }
        } catch (\Throwable) {}
    }

    // ─── Stats helpers ─────────────────────────────────────────────────

    private function weeklyOptimizationStats(): array
    {
        $opts = DB::table('autopilot_optimizations')
            ->whereBetween('created_at', [$this->periodFrom, $this->periodTo->copy()->endOfDay()])
            ->selectRaw('status, COUNT(*) as cnt')
            ->groupBy('status')
            ->pluck('cnt', 'status')
            ->toArray();

        $aiSkipped = DB::table('autopilot_optimizations')
            ->whereBetween('created_at', [$this->periodFrom, $this->periodTo->copy()->endOfDay()])
            ->where('status', 'rejected')
            ->where('rejection_reason', 'like', 'AI счёл%')
            ->count();

        return [
            'total'         => array_sum($opts),
            'published'     => $opts['published'] ?? 0,
            'rejected'      => $opts['rejected'] ?? 0,
            'skipped_by_ai' => $aiSkipped,
        ];
    }

    private function weeklyGscStats(): array
    {
        $gscId = GscSetting::where('is_active', true)->value('id');
        if (!$gscId) return ['clicks' => 0, 'impressions' => 0, 'ctr' => '0.00', 'position' => '0.00'];

        try {
            $row = DB::table('gsc_daily_stats')
                ->where('gsc_setting_id', $gscId)
                ->whereBetween('date', [$this->periodFrom->toDateString(), $this->periodTo->toDateString()])
                ->selectRaw('SUM(clicks) as clicks, SUM(impressions) as impressions,
                    SUM(clicks)/NULLIF(SUM(impressions),0)*100 as ctr,
                    SUM(impressions*position)/NULLIF(SUM(impressions),0) as position')
                ->first();

            return [
                'clicks'      => (int)   ($row?->clicks ?? 0),
                'impressions' => (int)   ($row?->impressions ?? 0),
                'ctr'         => number_format((float) ($row?->ctr ?? 0), 2),
                'position'    => number_format((float) ($row?->position ?? 0), 2),
            ];
        } catch (\Throwable) {
            return ['clicks' => 0, 'impressions' => 0, 'ctr' => '0.00', 'position' => '0.00'];
        }
    }

    private function weeklyAiStats(): array
    {
        $autopilotCost = DB::table('ai_usage_logs')
            ->where('entity_type', 'like', 'autopilot-%')
            ->where('status', 'success')
            ->whereBetween('created_at', [$this->periodFrom, $this->periodTo->copy()->endOfDay()])
            ->sum('cost_usd');

        $totalCost = DB::table('ai_usage_logs')
            ->where('status', 'success')
            ->whereBetween('created_at', [$this->periodFrom, $this->periodTo->copy()->endOfDay()])
            ->sum('cost_usd');

        $requests = DB::table('ai_usage_logs')
            ->where('entity_type', 'like', 'autopilot-%')
            ->where('status', 'success')
            ->whereBetween('created_at', [$this->periodFrom, $this->periodTo->copy()->endOfDay()])
            ->count();

        return [
            'autopilot_cost' => number_format((float) $autopilotCost, 4),
            'total_cost'     => number_format((float) $totalCost, 4),
            'requests'       => $requests,
        ];
    }

    private function weeklyMonitoringStats(): array
    {
        $counts = DB::table('autopilot_monitoring')
            ->selectRaw('status, COUNT(*) as cnt')
            ->groupBy('status')
            ->pluck('cnt', 'status')
            ->toArray();

        return [
            'total'        => array_sum($counts),
            'positive'     => $counts['positive'] ?? 0,
            'neutral'      => $counts['neutral'] ?? 0,
            'negative'     => $counts['negative'] ?? 0,
            'insufficient' => $counts['insufficient_data'] ?? 0,
        ];
    }

    private function gscCoverageStats(): array
    {
        $gscId = GscSetting::active()?->id;
        $defaults = [
            'daily_rows' => 0, 'daily_range' => 'нет данных',
            'page_rows' => 0, 'page_urls' => 0,
            'query_rows' => 0, 'query_terms' => 0,
            'pq_rows' => 0,
            'entity_mapping_pct' => 0,
            'mapped_product' => 0, 'mapped_category' => 0,
            'mapped_page' => 0, 'mapped_null' => 0, 'null_rows' => 0,
            'recent_mapping_pct' => 0,
        ];

        if (!$gscId) return $defaults;

        try {
            $daily = DB::table('gsc_daily_stats')
                ->where('gsc_setting_id', $gscId)
                ->selectRaw('COUNT(*) as cnt, MIN(date) as min_d, MAX(date) as max_d')
                ->first();

            $pages = DB::table('gsc_page_stats')
                ->where('gsc_setting_id', $gscId)
                ->selectRaw('COUNT(*) as cnt')
                ->first();

            $pageUrls = DB::table('gsc_page_stats')
                ->where('gsc_setting_id', $gscId)
                ->distinct('page')
                ->count('page');

            $queries = DB::table('gsc_query_stats')
                ->where('gsc_setting_id', $gscId)
                ->selectRaw('COUNT(*) as cnt')
                ->first();

            $queryTerms = DB::table('gsc_query_stats')
                ->where('gsc_setting_id', $gscId)
                ->distinct('query')
                ->count('query');

            $pq = DB::table('gsc_page_query_stats')
                ->where('gsc_setting_id', $gscId)
                ->count();

            $mapping = DB::table('gsc_page_stats')
                ->where('gsc_setting_id', $gscId)
                ->selectRaw('entity_type, COUNT(DISTINCT page) as cnt')
                ->groupBy('entity_type')
                ->pluck('cnt', 'entity_type')
                ->toArray();

            $mappedProduct  = (int) ($mapping['product'] ?? 0);
            $mappedCategory = (int) ($mapping['category'] ?? 0);
            $mappedPage     = (int) ($mapping['page'] ?? 0);
            $mappedNull     = (int) ($mapping[''] ?? 0) + (int) ($mapping[null] ?? 0);

            $nullRowCount = (int) DB::table('gsc_page_stats')
                ->where('gsc_setting_id', $gscId)
                ->whereNull('entity_type')
                ->count();

            $totalUrls = $pageUrls ?: 1;
            $pct = round(($mappedProduct + $mappedCategory) / $totalUrls * 100, 1);

            $recentFrom    = Carbon::now()->subDays(28)->toDateString();
            $recentMapping = DB::table('gsc_page_stats')
                ->where('gsc_setting_id', $gscId)
                ->where('date', '>=', $recentFrom)
                ->selectRaw('entity_type, COUNT(DISTINCT page) as cnt')
                ->groupBy('entity_type')
                ->pluck('cnt', 'entity_type')
                ->toArray();
            $recentTotal  = (int) DB::table('gsc_page_stats')
                ->where('gsc_setting_id', $gscId)
                ->where('date', '>=', $recentFrom)
                ->distinct('page')
                ->count('page');
            $recentMapped = (int) ($recentMapping['product'] ?? 0) + (int) ($recentMapping['category'] ?? 0);
            $recentPct    = $recentTotal > 0 ? round($recentMapped / $recentTotal * 100, 1) : 0.0;

            $range = ($daily?->min_d && $daily?->max_d)
                ? "{$daily->min_d} — {$daily->max_d}"
                : 'нет данных';

            return [
                'daily_rows'           => (int) ($daily?->cnt ?? 0),
                'daily_range'          => $range,
                'page_rows'            => (int) ($pages?->cnt ?? 0),
                'page_urls'            => $pageUrls,
                'query_rows'           => (int) ($queries?->cnt ?? 0),
                'query_terms'          => $queryTerms,
                'pq_rows'              => $pq,
                'entity_mapping_pct'   => $pct,
                'mapped_product'       => $mappedProduct,
                'mapped_category'      => $mappedCategory,
                'mapped_page'          => $mappedPage,
                'mapped_null'          => $mappedNull,
                'null_rows'            => $nullRowCount,
                'recent_mapping_pct'   => $recentPct,
            ];
        } catch (\Throwable $e) {
            Log::warning('WeeklyReportExporter: gscCoverageStats failed', ['e' => $e->getMessage()]);
            return $defaults;
        }
    }

    private function buildRecommendations(): array
    {
        return (new EffectivenessMonitor())->buildScalingRecommendations();
    }

    // ─── CSV helper (small datasets) ──────────────────────────────────

    private function toCsv(array $headers, array $rows, string $filename = '', string $scope = 'full_history'): string
    {
        $handle = fopen('php://temp', 'r+');
        fprintf($handle, "\xEF\xBB\xBF");
        fputcsv($handle, $headers, ';');

        foreach ($rows as $row) {
            $arr = is_array($row) ? array_values($row) : array_values((array) $row);
            $arr = array_map(fn ($v) => (strlen((string)$v) > 0 && in_array(((string)$v)[0], ['=','+','-','@'], true)) ? "'" . $v : $v, $arr);
            fputcsv($handle, $arr, ';');
        }

        rewind($handle);
        $content = stream_get_contents($handle);
        fclose($handle);

        if ($filename) {
            $this->rowCounts[$filename]  = count($rows);
            $this->dataRanges[$filename] = ['scope' => $scope, 'min_date' => null, 'max_date' => null];
        }

        return $content;
    }
}
