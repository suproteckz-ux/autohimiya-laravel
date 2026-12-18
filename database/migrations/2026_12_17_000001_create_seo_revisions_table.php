<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seo_revisions', function (Blueprint $table) {
            $table->id();
            $table->string('entity_type', 50);
            $table->string('entity_id', 255);
            $table->string('field', 100);
            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();
            $table->string('changed_by', 100)->nullable();
            $table->string('source', 50)->default('manual');
            $table->string('ai_model', 100)->nullable();
            $table->string('status', 50)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['entity_type', 'entity_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_revisions');
    }
};
