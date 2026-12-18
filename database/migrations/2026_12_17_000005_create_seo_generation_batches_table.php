<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('seo_generation_batches')) {
            return;
        }
        Schema::create('seo_generation_batches', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20)->default('product');
            $table->string('status', 20)->default('pending');
            $table->unsignedInteger('total_items')->default(0);
            $table->unsignedInteger('pilot_limit')->nullable();
            $table->unsignedInteger('success_count')->default(0);
            $table->unsignedInteger('error_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->decimal('estimated_cost_usd', 8, 4)->nullable();
            $table->decimal('actual_cost_usd', 8, 4)->nullable();
            $table->string('filter_description', 500)->nullable();
            $table->string('started_by', 100)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_generation_batches');
    }
};
