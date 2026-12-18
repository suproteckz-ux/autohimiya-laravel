<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('autopilot_baseline_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('autopilot_setting_id')->constrained('autopilot_settings')->cascadeOnDelete();
            $table->date('locked_at');
            $table->date('period_from')->nullable();
            $table->date('period_to')->nullable();
            $table->unsignedSmallInteger('period_days')->default(28);
            $table->unsignedInteger('clicks')->default(0);
            $table->unsignedInteger('impressions')->default(0);
            $table->decimal('ctr', 8, 6)->default(0);
            $table->decimal('avg_position', 8, 2)->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index('autopilot_setting_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('autopilot_baseline_history');
    }
};
