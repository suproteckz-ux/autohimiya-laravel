<?php

namespace App\Services\Seo;

interface SeoAiProvider
{
    /**
     * Generate SEO content for a single product.
     *
     * @param array         $productData  Keys: name, id, brand, category, category_path,
     *   description, attributes, existing_seo
     * @param \Closure|null $cancelCheck  Optional closure — called before each API attempt.
     *   If it returns true, throws BatchCancelledException.
     * @return array{seo_title:string, meta_description:string, h1:string,
     *   editorial_description:string, primary_keyword:string, secondary_keywords:string[],
     *   search_intent:string, warnings:string[], missing_information:string[]}
     */
    public function generateProductSeo(array $productData, ?\Closure $cancelCheck = null, ?string $rejectionReason = null): array;

    /**
     * Generate SEO content for a category page.
     *
     * @param array         $categoryData  Keys: name, path, product_count, sample_products,
     *   top_brands, price_min_kzt, price_max_kzt, subcategories
     * @param \Closure|null $cancelCheck   Optional closure — called before each API attempt.
     * @param string|null   $rejectionReason  Reason the previous attempt was rejected; passed for retry context.
     * @return array{seo_title:string, meta_description:string, h1:string,
     *   editorial_description:string, primary_keyword:string, secondary_keywords:string[],
     *   search_intent:string, warnings:string[], missing_information:string[]}
     */
    public function generateCategorySeo(array $categoryData, ?\Closure $cancelCheck = null, ?string $rejectionReason = null): array;
}
