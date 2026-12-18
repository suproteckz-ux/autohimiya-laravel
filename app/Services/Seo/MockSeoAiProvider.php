<?php

namespace App\Services\Seo;

// Used when SEO_AI_PROVIDER=mock or provider=mock in seo_ai_settings.
// Produces deterministic output so the full generation pipeline can be exercised
// without real API calls or cost. Does NOT use unconfirmed marketing claims.
class MockSeoAiProvider implements SeoAiProvider
{
    public function generateCategorySeo(array $categoryData, ?\Closure $cancelCheck = null, ?string $rejectionReason = null): array
    {
        $name  = $categoryData['name'] ?? 'Категория';
        $count = $categoryData['product_count'] ?? 0;

        return [
            'seo_title'             => mb_substr("Купить {$name} в Алматы — автохимия.kz", 0, 70),
            'meta_description'      => mb_substr("Широкий выбор {$name} в интернет-магазине автохимия.kz в Алматы. Доставка по Казахстану.", 0, 160),
            'h1'                    => $name,
            'editorial_description' => "[MOCK] Категория «{$name}». Замените на реальный контент после подключения OpenAI.",
            'primary_keyword'       => mb_strtolower("купить {$name} алматы"),
            'secondary_keywords'    => [mb_strtolower("{$name} цена"), mb_strtolower("{$name} казахстан")],
            'search_intent'         => 'commercial',
            'warnings'              => ['Mock-провайдер: контент не предназначен для публикации.'],
            'missing_information'   => [],
        ];
    }

    public function generateProductSeo(array $productData, ?\Closure $cancelCheck = null, ?string $rejectionReason = null): array
    {
        $name     = $productData['name'] ?? 'Товар';
        $brand    = ($productData['brand'] ?? null) && ($productData['brand'] !== 'No brand')
                        ? $productData['brand'] : null;
        $category = $productData['category'] ?? '';
        $id       = $productData['id'] ?? '';

        $brandPrefix = $brand ? $brand . ' ' : '';

        $sku      = $productData['sku'] ?? null;
        $inStock  = $productData['in_stock'] ?? null;

        $descParts = [$brandPrefix . $name];
        if ($sku) {
            $descParts[] = 'Арт.: ' . $sku;
        }
        if ($category) {
            $descParts[] = 'Категория: ' . $category;
        }
        $descParts[] = 'ID: ' . $id;

        return [
            'seo_title'             => mb_substr($brandPrefix . $name . ' — автохимия.kz', 0, 70),
            'meta_description'      => mb_substr(implode('. ', $descParts) . '. Заказать в интернет-магазине автохимия.kz в Алматы.', 0, 160),
            'h1'                    => $brandPrefix . $name,
            'editorial_description' => '[MOCK] Описание сформировано mock-провайдером. '
                                     . 'ID: ' . $id . '. '
                                     . ($brand ? 'Производитель: ' . $brand . '. ' : '')
                                     . ($category ? 'Категория: ' . $category . '. ' : '')
                                     . 'Замените на реальный контент после подключения OpenAI.',
            'primary_keyword'       => mb_strtolower($brandPrefix . $name),
            'secondary_keywords'    => array_values(array_filter([
                $category ? 'купить ' . mb_strtolower($name) : null,
            ])),
            'search_intent'         => 'commercial',
            'warnings'              => ['Mock-провайдер: контент не предназначен для публикации.'],
            'missing_information'   => [],
        ];
    }
}
