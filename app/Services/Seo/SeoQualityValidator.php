<?php

namespace App\Services\Seo;

/**
 * Validates SEO field quality for products and categories.
 *
 * Returns two lists:
 *   errors   — blocking: draft must NOT auto-publish until resolved.
 *   warnings — non-blocking: informational, human review recommended.
 *
 * Length counts use mb_strlen (Unicode characters, not bytes).
 */
class SeoQualityValidator
{
    // Template opener phrases that add no value and must be avoided
    private const TEMPLATE_OPENERS = [
        'откройте для себя', 'найдите идеальный', 'уникальное решение',
        'идеальный выбор для', 'оптимальное решение', 'широкий выбор',
        'превосходное качество', 'высокое качество', 'отличное качество',
        'лучший выбор',
    ];

    // Phrases that are factual claims requiring proof
    private const UNCONFIRMED_CLAIMS = [
        'абсолютно безопасный', 'гарантированный результат', 'лучший в казахстане',
        '№1 в казахстане', 'официальный дилер', 'официальный магазин',
        'авторизованный дистрибьютор', 'бесплатная доставка',
        'оригинальный товар', 'гарантированное наличие',
    ];

    // Pattern matching internal accounting codes like РТ-00000386, A-123456, SKU-7890
    // These are NOT manufacturer article numbers and should not appear in SEO
    private const INTERNAL_CODE_PATTERN = '/\b(?:[A-ZА-Я]{1,3}-\d{5,}|SKU-\d+|РТ-\d+)\b/u';

    /**
     * Validate a full SEO field set.
     *
     * @param  array{
     *   meta_title?: string|null,
     *   meta_description?: string|null,
     *   h1?: string|null,
     *   seo_text?: string|null,
     * } $fields
     * @param  string $entityType 'product' | 'category'
     * @return array{errors: string[], warnings: string[]}
     */
    public function validate(array $fields, string $entityType = 'product'): array
    {
        $errors   = [];
        $warnings = [];

        $title = trim($fields['meta_title'] ?? '');
        $desc  = trim($fields['meta_description'] ?? '');
        $h1    = trim($fields['h1'] ?? '');
        $text  = trim($fields['seo_text'] ?? '');

        // ── Blocking: required fields ──────────────────────────────
        if ($title === '') {
            $errors[] = 'Meta Title не заполнен.';
        }
        if ($desc === '') {
            $errors[] = 'Meta Description не заполнен.';
        }
        if ($h1 === '') {
            $errors[] = 'H1 не заполнен.';
        }

        // ── Blocking: Title too short (less than 15 chars is likely junk) ──
        if ($title !== '' && mb_strlen($title) < 15) {
            $errors[] = 'Meta Title слишком короткий (' . mb_strlen($title) . ' симв.). Минимум 15.';
        }

        // ── Blocking: description ends mid-sentence ───────────────────
        // Cyrillic text generated with max_tokens too low can be cut inside a JSON
        // string value while finish_reason stays 'stop' (valid JSON but incomplete
        // content). A correct Russian description always ends with a terminator.
        if ($desc !== '' && !preg_match('/[.!?»…"]$/u', $desc)) {
            $errors[] = 'Meta Description заканчивается незаконченным предложением. Текст должен заканчиваться точкой или другим знаком завершения.';
        }

        // ── Blocking: internal accounting codes ───────────────────
        foreach (['meta_title' => $title, 'h1' => $h1] as $fieldName => $value) {
            if ($value !== '' && preg_match(self::INTERNAL_CODE_PATTERN, $value)) {
                $errors[] = "В поле «{$fieldName}» обнаружен внутренний учётный код (вида РТ-00000386). Используйте только поисковые артикулы производителя.";
            }
        }

        // ── Warnings: length ──────────────────────────────────────
        if ($title !== '') {
            $len = mb_strlen($title);
            if ($len > 70) {
                $warnings[] = "Meta Title слишком длинный ({$len} симв.). Рекомендуется до 70.";
            } elseif ($len < 30) {
                $warnings[] = "Meta Title короткий ({$len} симв.). Рекомендуется 45–65.";
            }
        }
        if ($desc !== '') {
            $len = mb_strlen($desc);
            if ($len > 165) {
                $warnings[] = "Meta Description слишком длинный ({$len} симв.). Рекомендуется до 160.";
            } elseif ($len < 80) {
                $warnings[] = "Meta Description короткий ({$len} симв.). Рекомендуется 120–155.";
            }
        }
        if ($h1 !== '' && mb_strlen($h1) > 80) {
            $warnings[] = 'H1 слишком длинный (' . mb_strlen($h1) . ' симв.). Рекомендуется до 70.';
        }

        // ── Warnings: title duplicates h1 ─────────────────────────
        if ($title !== '' && $h1 !== '' && mb_strtolower($title) === mb_strtolower($h1)) {
            $warnings[] = 'Meta Title и H1 идентичны. Поисковики видят их как разные сигналы — сделайте их различными.';
        }

        // ── Warnings: template opener phrases ─────────────────────
        $allText = mb_strtolower($title . ' ' . $desc . ' ' . $h1 . ' ' . $text);
        foreach (self::TEMPLATE_OPENERS as $phrase) {
            if (str_contains($allText, $phrase)) {
                $warnings[] = "Шаблонная фраза «{$phrase}» не несёт SEO-ценности. Замените конкретным описанием.";
                break; // one warning per category is enough
            }
        }

        // ── Warnings: unconfirmed claims ──────────────────────────
        foreach (self::UNCONFIRMED_CLAIMS as $claim) {
            if (str_contains($allText, $claim)) {
                $warnings[] = "Неподтверждённое утверждение «{$claim}» может вводить в заблуждение. Удалите или подтвердите фактами.";
                break;
            }
        }

        // ── Warnings: keyword spam (same word >4 times across fields) ──
        $this->detectKeywordSpam($allText, $warnings);

        return ['errors' => $errors, 'warnings' => $warnings];
    }

    /**
     * Quick check: does this draft have blocking validation errors?
     */
    public function hasBlockingErrors(array $fields, string $entityType = 'product'): bool
    {
        return !empty($this->validate($fields, $entityType)['errors']);
    }

    private function detectKeywordSpam(string $text, array &$warnings): void
    {
        // Split into words, normalise, count frequencies
        preg_match_all('/[а-яёa-z]{4,}/iu', $text, $matches);
        if (empty($matches[0])) {
            return;
        }
        $counts = array_count_values(array_map('mb_strtolower', $matches[0]));
        arsort($counts);

        // Stop-words that are naturally repeated without being spam
        $stopWords = ['автохимии', 'автохимия', 'автомобиля', 'автомобиль', 'казахстан',
                      'алматы', 'товар', 'товара', 'купить', 'этого', 'этот', 'также',
                      'которые', 'более', 'этом', 'нашем', 'можно', 'применение'];

        foreach (array_slice($counts, 0, 10, true) as $word => $count) {
            if ($count > 4 && !in_array($word, $stopWords, true)) {
                $warnings[] = "Возможный переспам: слово «{$word}» встречается {$count} раз. Проверьте естественность текста.";
                break; // one warning per run
            }
        }
    }
}
