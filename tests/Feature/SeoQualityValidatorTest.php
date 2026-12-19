<?php

namespace Tests\Feature;

use App\Services\Seo\SeoQualityValidator;
use Tests\TestCase;

/**
 * Regression tests for AX-SEO-06.
 *
 * Tests the SeoQualityValidator rules added to detect OpenAI Structured
 * Outputs silent truncation (finish_reason='stop' even when max_tokens exceeded
 * for Cyrillic content — string values can be cut mid-sentence).
 */
class SeoQualityValidatorTest extends TestCase
{
    private SeoQualityValidator $v;

    protected function setUp(): void
    {
        parent::setUp();
        $this->v = new SeoQualityValidator();
    }

    // ─── Incomplete sentence detection ───────────────────────────────

    public function test_description_ending_with_complete_sentence_passes(): void
    {
        $result = $this->v->validate([
            'meta_title'       => 'Liqui Moly Molygen 5W-40 4л — автохимия.kz',
            'meta_description' => 'Синтетическое масло 5W-40, допуск MB 229.5. Защита при -35°C. Купить в Алматы, доставка по Казахстану.',
            'h1'               => 'Liqui Moly Molygen 5W-40 4л',
        ]);

        $this->assertEmpty($result['errors'], 'Complete sentence description must not trigger blocking errors');
    }

    public function test_description_ending_mid_sentence_is_blocking_error(): void
    {
        $result = $this->v->validate([
            'meta_title'       => 'Очиститель двигателя — автохимия.kz',
            'meta_description' => 'Очистители и чернители для идеального',
            'h1'               => 'Очиститель двигателя',
        ]);

        $this->assertNotEmpty($result['errors']);
        $found = array_filter($result['errors'], fn ($e) => str_contains($e, 'незаконченным предложением'));
        $this->assertNotEmpty($found, 'Mid-sentence truncation must be a blocking error');
    }

    public function test_description_cut_after_period_mid_string_is_blocking_error(): void
    {
        // "брендов. Доставка" — real production defect: has period in middle but ends incomplete
        $result = $this->v->validate([
            'meta_title'       => 'Автохимия топовых брендов — автохимия.kz',
            'meta_description' => 'брендов. Доставка',
            'h1'               => 'Автохимия топовых брендов',
        ]);

        $found = array_filter($result['errors'], fn ($e) => str_contains($e, 'незаконченным предложением'));
        $this->assertNotEmpty($found, '"брендов. Доставка" pattern must be caught as incomplete sentence');
    }

    public function test_description_ending_with_exclamation_passes(): void
    {
        $result = $this->v->validate([
            'meta_title'       => 'Шиномонтажная паста — автохимия.kz',
            'meta_description' => 'Монтажная паста для шин и дисков. Защита резины, лёгкий монтаж. Заказывайте в Алматы!',
            'h1'               => 'Шиномонтажная паста',
        ]);

        $found = array_filter($result['errors'], fn ($e) => str_contains($e, 'незаконченным'));
        $this->assertEmpty($found, 'Description ending with ! must pass the sentence-terminator check');
    }

    public function test_description_ending_with_question_mark_passes(): void
    {
        $result = $this->v->validate([
            'meta_title'       => 'Антифриз G12 — автохимия.kz',
            'meta_description' => 'Антифриз G12 для системы охлаждения. Нужен надёжный антифриз в Алматы?',
            'h1'               => 'Антифриз G12',
        ]);

        $found = array_filter($result['errors'], fn ($e) => str_contains($e, 'незаконченным'));
        $this->assertEmpty($found, 'Description ending with ? must pass');
    }

    public function test_empty_description_is_blocking_error_for_empty_field_not_sentence(): void
    {
        $result = $this->v->validate([
            'meta_title'       => 'Масло моторное — автохимия.kz',
            'meta_description' => '',
            'h1'               => 'Масло моторное',
        ]);

        $found = array_filter($result['errors'], fn ($e) => str_contains($e, 'не заполнен'));
        $this->assertNotEmpty($found, 'Empty description must trigger the required-field error');

        // Should NOT also trigger the incomplete-sentence error (description is empty, not truncated)
        $truncated = array_filter($result['errors'], fn ($e) => str_contains($e, 'незаконченным'));
        $this->assertEmpty($truncated, 'Empty description must not trigger the incomplete-sentence error');
    }

    // ─── Title length thresholds ──────────────────────────────────────

    public function test_title_at_exactly_70_chars_has_no_length_warning(): void
    {
        // Exactly 70 chars — validator warns on > 70, so this is at the boundary: no warning
        $title  = str_repeat('а', 70);
        $result = $this->v->validate([
            'meta_title'       => $title,
            'meta_description' => 'Полное описание товара с доставкой по Казахстану. Заказать можно в интернет-магазине.',
            'h1'               => 'Масло моторное',
        ]);

        $titleErrors = array_filter($result['errors'], fn ($e) => str_contains($e, 'Title'));
        $this->assertEmpty($titleErrors, '70-char title must not be a blocking error');

        $lengthWarnings = array_filter($result['warnings'], fn ($e) => str_contains($e, 'длинный') && str_contains($e, 'Title'));
        $this->assertEmpty($lengthWarnings, 'Exactly 70-char title must not trigger a too-long warning (threshold is > 70)');
    }

    public function test_title_at_71_chars_is_warning_not_error(): void
    {
        $title  = str_repeat('а', 71); // exceeds 70
        $result = $this->v->validate([
            'meta_title'       => $title,
            'meta_description' => 'Полное описание товара с доставкой по Казахстану. Заказать можно в интернет-магазине.',
            'h1'               => 'Масло моторное',
        ]);

        $titleErrors = array_filter($result['errors'], fn ($e) => str_contains($e, 'Title'));
        $this->assertEmpty($titleErrors, 'Over-length title must be a WARNING only — smart truncation handles it in normalise()');

        $titleWarnings = array_filter($result['warnings'], fn ($e) => str_contains($e, 'Title') && str_contains($e, '71'));
        $this->assertNotEmpty($titleWarnings, '71-char title must trigger a length warning');
    }

    // ─── Cyrillic multi-byte length correctness ───────────────────────

    public function test_cyrillic_description_length_uses_mb_strlen(): void
    {
        // 125 Cyrillic chars — fits in 120–165 range, should pass
        $desc   = str_repeat('а', 120) . 'хорошо.';
        $result = $this->v->validate([
            'meta_title'       => 'Масло синтетическое 5W-40 Liqui Moly — автохимия.kz',
            'meta_description' => $desc,
            'h1'               => 'Масло синтетическое 5W-40',
        ]);

        $descErrors = array_filter($result['errors'], fn ($e) => str_contains($e, 'Description'));
        $this->assertEmpty($descErrors, '127-char Cyrillic description must not produce blocking errors');

        $descWarnings = array_filter($result['warnings'], fn ($e) => str_contains($e, 'Description') && str_contains($e, 'коротк'));
        $this->assertEmpty($descWarnings, '127-char description must not trigger the too-short warning');
    }

    // ─── Regression: previously published products are not affected ──

    public function test_complete_product_seo_set_produces_no_errors(): void
    {
        $result = $this->v->validate([
            'meta_title'       => 'Shell Helix Ultra 5W-40 4л — автохимия.kz',
            'meta_description' => 'Полностью синтетическое масло Shell Helix Ultra 5W-40 4л. Допуск VW 502.00/505.00. Купить в Алматы, доставка по Казахстану.',
            'h1'               => 'Shell Helix Ultra 5W-40 4л',
            'seo_text'         => 'Масло для современных бензиновых и дизельных двигателей высокой производительности.',
        ], 'product');

        $this->assertEmpty($result['errors'], 'Valid product SEO must have zero blocking errors');
    }

    public function test_complete_category_seo_set_produces_no_errors(): void
    {
        $result = $this->v->validate([
            'meta_title'       => 'Моторные масла в Алматы — автохимия.kz',
            'meta_description' => 'Моторные масла Shell, Liqui Moly, Castrol. Синтетика, полусинтетика. Купить в Алматы, доставка по Казахстану.',
            'h1'               => 'Моторные масла',
            'seo_text'         => 'Широкий ассортимент моторных масел ведущих брендов.',
        ], 'category');

        $this->assertEmpty($result['errors'], 'Valid category SEO must have zero blocking errors');
    }
}
