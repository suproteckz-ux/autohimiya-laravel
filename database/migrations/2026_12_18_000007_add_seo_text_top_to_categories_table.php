<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('categories', 'seo_text_top')) {
            Schema::table('categories', function (Blueprint $table) {
                $table->longText('seo_text_top')->nullable()->after('seo_description');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('categories', 'seo_text_top')) {
            Schema::table('categories', function (Blueprint $table) {
                $table->dropColumn('seo_text_top');
            });
        }
    }
};
