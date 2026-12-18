<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ai_usage_logs')) {
            return;
        }
        Schema::create('ai_usage_logs', function (Blueprint $table) {
            $table->id();
            $table->string('entity_type', 50)->nullable();
            $table->string('entity_id', 255)->nullable();
            $table->string('provider', 20)->default('openai');
            $table->string('model', 100)->nullable();
            $table->integer('input_tokens')->default(0);
            $table->integer('output_tokens')->default(0);
            $table->decimal('cost_usd', 10, 6)->default(0);
            $table->integer('duration_ms')->default(0);
            $table->string('status', 30)->default('success');
            $table->text('error_message')->nullable();
            $table->string('prompt_version', 50)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['entity_type', 'entity_id']);
            $table->index(['created_at', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_usage_logs');
    }
};
