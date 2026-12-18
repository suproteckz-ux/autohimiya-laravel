<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('seo_page_settings')) {
            return;
        }
        Schema::create('seo_page_settings', function (Blueprint $table) {
            $table->string('page_key', 100)->primary();
            $table->string('meta_title', 255)->nullable();
            $table->string('meta_description', 500)->nullable();
            $table->string('h1', 255)->nullable();
            $table->text('intro_text')->nullable();
            $table->string('draft_meta_title', 255)->nullable();
            $table->string('draft_meta_description', 500)->nullable();
            $table->string('draft_h1', 255)->nullable();
            $table->text('draft_intro_text')->nullable();
            $table->timestamps();
        });
        DB::table('seo_page_settings')->insert([
            ['page_key' => 'home',      'created_at' => now(), 'updated_at' => now()],
            ['page_key' => 'catalog',   'created_at' => now(), 'updated_at' => now()],
            ['page_key' => 'about',     'created_at' => now(), 'updated_at' => now()],
            ['page_key' => 'contacts',  'created_at' => now(), 'updated_at' => now()],
            ['page_key' => 'delivery',  'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_page_settings');
    }
};
