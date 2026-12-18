<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Add missing SEO module columns to seo_pages
        Schema::table('seo_pages', function (Blueprint $table) {
            if (!Schema::hasColumn('seo_pages', 'is_active')) {
                $table->boolean('is_active')->default(true)->after('status');
            }
            if (!Schema::hasColumn('seo_pages', 'faq')) {
                $table->json('faq')->nullable()->after('content');
            }
            if (!Schema::hasColumn('seo_pages', 'show_comparison')) {
                $table->boolean('show_comparison')->default(false)->after('faq');
            }
            if (!Schema::hasColumn('seo_pages', 'show_in_blog')) {
                $table->boolean('show_in_blog')->default(false)->after('show_comparison');
            }
        });

        // Sync is_active from status column for existing rows
        DB::table('seo_pages')->update([
            'is_active' => DB::raw("CASE WHEN status = 'active' THEN 1 ELSE 0 END"),
        ]);

        // Pivot: seo_pages ↔ products
        if (!Schema::hasTable('seo_page_product')) {
            Schema::create('seo_page_product', function (Blueprint $table) {
                $table->foreignId('seo_page_id')
                      ->constrained('seo_pages')
                      ->cascadeOnDelete();
                $table->foreignId('product_id')
                      ->constrained('products')
                      ->cascadeOnDelete();
                $table->primary(['seo_page_id', 'product_id']);
            });
        }

        // Pivot: seo_pages ↔ categories
        if (!Schema::hasTable('seo_page_category')) {
            Schema::create('seo_page_category', function (Blueprint $table) {
                $table->foreignId('seo_page_id')
                      ->constrained('seo_pages')
                      ->cascadeOnDelete();
                $table->foreignId('category_id')
                      ->constrained('categories')
                      ->cascadeOnDelete();
                $table->primary(['seo_page_id', 'category_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_page_category');
        Schema::dropIfExists('seo_page_product');

        Schema::table('seo_pages', function (Blueprint $table) {
            $cols = ['is_active', 'faq', 'show_comparison', 'show_in_blog'];
            foreach ($cols as $col) {
                if (Schema::hasColumn('seo_pages', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
