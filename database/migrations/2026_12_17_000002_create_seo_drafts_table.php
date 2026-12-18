<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seo_drafts', function (Blueprint $table) {
            $table->id();
            $table->string('entity_type', 20);
            $table->string('entity_id', 255);
            $table->string('meta_title', 255)->nullable();
            $table->string('meta_description', 500)->nullable();
            $table->string('h1', 255)->nullable();
            $table->text('seo_text')->nullable();
            $table->string('status', 20)->default('draft');
            $table->boolean('ai_generated')->default(true);
            $table->string('source', 20)->nullable();
            $table->string('ai_model', 100)->nullable();
            $table->json('ai_warnings')->nullable();
            $table->json('ai_missing_info')->nullable();
            $table->boolean('has_blocking_warnings')->default(false);
            $table->timestamp('generated_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->string('approved_by', 100)->nullable();
            $table->timestamps();
            $table->unique(['entity_type', 'entity_id']);
            $table->index(['status', 'entity_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_drafts');
    }
};
