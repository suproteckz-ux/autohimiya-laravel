<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('seo_ai_settings')) {
            return;
        }
        Schema::create('seo_ai_settings', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 20)->default('mock');
            $table->text('api_key_encrypted')->nullable();
            $table->string('model', 100)->default('gpt-4o-mini');
            $table->integer('max_tokens')->default(1200);
            $table->integer('timeout_seconds')->default(45);
            $table->integer('retries')->default(2);
            $table->integer('concurrent_requests')->default(3);
            $table->decimal('daily_limit_usd', 8, 4)->default(0);
            $table->decimal('monthly_limit_usd', 8, 4)->default(0);
            $table->decimal('job_limit_usd', 8, 4)->default(0);
            $table->integer('batch_size')->default(25);
            $table->text('system_prompt_product')->nullable();
            $table->text('system_prompt_category')->nullable();
            $table->boolean('auto_publish_on_success')->default(false);
            $table->boolean('auto_publish_categories_on_success')->default(false);
            $table->string('connection_status', 50)->nullable();
            $table->string('connection_error', 500)->nullable();
            $table->timestamp('last_verified_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_ai_settings');
    }
};
