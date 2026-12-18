<?php

namespace App\Services\Autopilot;

class SeoChangeValidator
{
    // Phrases that must never appear in SEO content
    private const FORBIDDEN_PHRASES = [
        'лучшая цена', 'самая низкая цена', 'официальный дилер',
        'официальный магазин', 'авторизованный дистрибьютор',
        'гарантированное наличие', 'всегда в наличии',
        'бесплатная доставка', 'оригинальный товар', 'оригинал',
        '№1 в казахстане', 'лучший в казахстане',
        'заказывайте прямо сейчас', 'не пропустите шанс', 'успейте купить',
        'высокое качество', 'отличное качество',
    ];

    /**
     * Validate a proposed SEO change.
     *
     * @return array{is_valid: bool, errors: string[], warnings: string[]}
     */
    public function validate(array $proposed, string $entityType, string $entityId): array
    {
        $errors   = [];
        $warnings = [];

        // action field check
        $action = $proposed['action'] ?? 'optimize';
        if ($action === 'skip') {
            return ['is_valid' => true, 'errors' => [], 'warnings' => []];
        }

        $title    = trim($proposed['seo_title']          ?? '');
        $meta     = trim($proposed['meta_description']   ?? '');
        $h1       = trim($proposed['h1']                 ?? '');
        $edDesc   = trim($proposed['editorial_description'] ?? '');

        // Required field presence
        if (empty($title))  $errors[] = 'seo_title пуст.';
        if (empty($meta))   $errors[] = 'meta_description пуст.';
        if (empty($h1))     $errors[] = 'h1 пуст.';

        if (!empty($errors)) {
            return ['is_valid' => false, 'errors' => $errors, 'warnings' => $warnings];
        }

        // Length checks
        $titleLen = mb_strlen($title);
        if ($titleLen < 20 || $titleLen > 100) {
            if ($titleLen < 20) $errors[] = "seo_title слишком короткий ({$titleLen} симв., мин. 20).";
            if ($titleLen > 100) $warnings[] = "seo_title длинный ({$titleLen} симв., рек. ≤ 70).";
        }

        $metaLen = mb_strlen($meta);
        if ($metaLen < 50)  $warnings[] = "meta_description короткий ({$metaLen} симв., рек. 120–160).";
        if ($metaLen > 320) $errors[]   = "meta_description слишком длинный ({$metaLen} симв., макс. 320).";

        $h1Len = mb_strlen($h1);
        if ($h1Len < 5)   $errors[]   = "h1 слишком короткий ({$h1Len} симв.).";
        if ($h1Len > 150) $warnings[] = "h1 длинный ({$h1Len} симв., рек. ≤ 80).";

        // Forbidden phrases (case-insensitive)
        $allText = mb_strtolower($title . ' ' . $meta . ' ' . $h1 . ' ' . $edDesc);
        foreach (self::FORBIDDEN_PHRASES as $phrase) {
            if (str_contains($allText, $phrase)) {
                $errors[] = "Запрещённая фраза: «{$phrase}».";
            }
        }

        // Keyword stuffing — same keyword >4 times in combined text
        $words = preg_split('/\s+/u', $allText, -1, PREG_SPLIT_NO_EMPTY);
        if ($words) {
            $counts = array_count_values($words);
            arsort($counts);
            $top = array_slice($counts, 0, 1, true);
            foreach ($top as $word => $count) {
                if (mb_strlen($word) >= 5 && $count > 4) {
                    $warnings[] = "Возможный keyword stuffing: «{$word}» встречается {$count} раз.";
                }
            }
        }

        // HTML injection check
        foreach (['seo_title', 'meta_description', 'h1'] as $field) {
            if (isset($proposed[$field]) && preg_match('/<[a-zA-Z]/', $proposed[$field])) {
                $errors[] = "HTML-тег в поле {$field}: «" . mb_substr($proposed[$field], 0, 60) . "».";
            }
        }

        // Brand consistency check for автохимия.kz
        if (!empty($title) && !str_contains(mb_strtolower($title), 'автохимия')) {
            $warnings[] = 'seo_title не содержит «автохимия» — рекомендуется для brand consistency.';
        }

        $isValid = empty($errors);

        return ['is_valid' => $isValid, 'errors' => $errors, 'warnings' => $warnings];
    }
}
