<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (!Schema::hasColumn('products', 'seo_text')) {
                $table->text('seo_text')->nullable()->after('h1');
            }
            if (!Schema::hasColumn('products', 'in_stock')) {
                $table->boolean('in_stock')->default(false)->after('quantity');
            }
            if (!Schema::hasColumn('products', 'is_active')) {
                // SEO module uses is_active to filter visible products
                $table->boolean('is_active')->default(false)->after('product_status');
            }
        });

        // Backfill in_stock from availability / quantity
        DB::table('products')->update([
            'in_stock' => DB::raw('CASE WHEN (availability = 1 OR quantity > 0) THEN 1 ELSE 0 END'),
        ]);

        // Backfill is_active from product_status (visible statuses)
        DB::table('products')->update([
            'is_active' => DB::raw("CASE WHEN product_status IN ('active_synced', 'active_manual', 'needs_review') THEN 1 ELSE 0 END"),
        ]);
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            foreach (['seo_text', 'in_stock', 'is_active'] as $col) {
                if (Schema::hasColumn('products', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
