<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('autopilot_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('is_enabled')->default(false);
            $table->string('run_time', 5)->default('03:00');
            $table->unsignedInteger('analysis_period_days')->default(28);
            $table->unsignedInteger('extended_period_days')->default(90);
            $table->unsignedInteger('min_impressions_low_ctr')->default(100);
            $table->unsignedInteger('min_impressions_position')->default(50);
            $table->decimal('ctr_low_threshold', 5, 4)->default(0.0200);
            $table->decimal('position_growth_min', 5, 2)->default(4.00);
            $table->decimal('position_growth_max', 5, 2)->default(20.00);
            $table->unsignedInteger('decline_check_weeks')->default(3);
            $table->unsignedInteger('max_pages_per_day')->default(5);
            $table->unsignedInteger('min_days_between_changes')->default(28);
            $table->boolean('protect_successful_pages')->default(true);
            $table->boolean('optimize_products')->default(true);
            $table->boolean('optimize_categories')->default(true);
            $table->boolean('auto_publish')->default(true);
            $table->string('ai_model', 100)->nullable();
            $table->string('ai_model_quality', 100)->nullable();
            $table->boolean('ai_quality_model_enabled')->default(false);
            $table->unsignedInteger('ai_max_tokens')->default(1200);
            $table->unsignedInteger('ai_timeout_seconds')->default(45);
            $table->unsignedTinyInteger('ai_retries')->default(2);
            $table->decimal('daily_budget_usd', 8, 4)->nullable();
            $table->decimal('monthly_budget_usd', 8, 4)->nullable();
            $table->decimal('max_cost_per_optimization', 8, 4)->default(0.0500);
            $table->boolean('weekly_report_enabled')->default(true);
            $table->string('weekly_report_day', 10)->default('sunday');
            $table->string('weekly_report_time', 5)->default('03:00');
            $table->text('system_prompt_autopilot')->nullable();
            $table->json('excluded_entity_keys')->nullable();
            $table->date('baseline_date')->nullable();
            $table->json('baseline_stats')->nullable();
            $table->timestamps();
        });

        Schema::create('autopilot_runs', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20)->default('cycle');
            $table->string('status', 20)->default('queued');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedInteger('pages_analyzed')->default(0);
            $table->unsignedInteger('opportunities_found')->default(0);
            $table->unsignedInteger('pages_optimized')->default(0);
            $table->unsignedInteger('pages_published')->default(0);
            $table->decimal('ai_cost_usd', 8, 6)->default(0);
            $table->text('error_message')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('autopilot_opportunities', function (Blueprint $table) {
            $table->id();
            $table->string('entity_type', 20);
            $table->string('entity_id', 255);
            $table->string('scenario', 30);
            $table->decimal('priority_score', 6, 2)->default(0);
            $table->text('priority_reason')->nullable();
            $table->string('page_url', 700)->nullable();
            $table->unsignedInteger('impressions_28d')->default(0);
            $table->unsignedInteger('clicks_28d')->default(0);
            $table->decimal('avg_position_28d', 8, 2)->default(0);
            $table->decimal('avg_ctr_28d', 8, 6)->default(0);
            $table->json('top_queries')->nullable();
            $table->date('data_period_from')->nullable();
            $table->date('data_period_to')->nullable();
            $table->string('status', 20)->default('pending');
            $table->string('skip_reason', 500)->nullable();
            $table->timestamp('identified_at')->useCurrent();
            $table->timestamp('expires_at')->nullable();
            $table->foreignId('gsc_setting_id')->nullable()->constrained('gsc_settings')->nullOnDelete();
            $table->foreignId('run_id')->nullable()->constrained('autopilot_runs')->nullOnDelete();
            $table->timestamps();
            $table->index(['entity_type', 'entity_id']);
            $table->index(['status', 'priority_score']);
        });

        Schema::create('autopilot_optimizations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('opportunity_id')->nullable()->constrained('autopilot_opportunities')->nullOnDelete();
            $table->string('entity_type', 20);
            $table->string('entity_id', 255);
            $table->string('scenario', 30);
            $table->json('merged_scenarios')->nullable();
            $table->string('ai_model', 100);
            $table->string('ai_model_role', 20)->default('primary');
            $table->string('ai_prompt_version', 30)->default('autopilot-1.0');
            $table->unsignedInteger('ai_input_tokens')->default(0);
            $table->unsignedInteger('ai_output_tokens')->default(0);
            $table->decimal('ai_cost_usd', 8, 6)->default(0);
            $table->string('status', 20)->default('pending');
            $table->json('proposed_changes');
            $table->json('previous_seo');
            $table->json('published_seo')->nullable();
            $table->json('validation_warnings')->nullable();
            $table->json('validation_errors')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->text('optimization_reason')->nullable();
            $table->json('gsc_queries_used')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('rolled_back_at')->nullable();
            $table->foreignId('run_id')->nullable()->constrained('autopilot_runs')->nullOnDelete();
            $table->timestamps();
            $table->index(['entity_type', 'entity_id']);
            $table->index('status');
        });

        Schema::create('autopilot_monitoring', function (Blueprint $table) {
            $table->id();
            $table->foreignId('optimization_id')->constrained('autopilot_optimizations')->cascadeOnDelete();
            $table->string('entity_type', 20);
            $table->string('entity_id', 255);
            $table->string('page_url', 700)->nullable();
            $table->foreignId('gsc_setting_id')->nullable()->constrained('gsc_settings')->nullOnDelete();
            $table->date('baseline_period_from');
            $table->date('baseline_period_to');
            $table->unsignedInteger('baseline_clicks')->default(0);
            $table->unsignedInteger('baseline_impressions')->default(0);
            $table->decimal('baseline_ctr', 8, 6)->default(0);
            $table->decimal('baseline_position', 8, 2)->default(0);
            $table->unsignedInteger('cp7_clicks')->nullable();
            $table->unsignedInteger('cp7_impressions')->nullable();
            $table->decimal('cp7_ctr', 8, 6)->nullable();
            $table->decimal('cp7_position', 8, 2)->nullable();
            $table->timestamp('cp7_checked_at')->nullable();
            $table->unsignedInteger('cp14_clicks')->nullable();
            $table->unsignedInteger('cp14_impressions')->nullable();
            $table->decimal('cp14_ctr', 8, 6)->nullable();
            $table->decimal('cp14_position', 8, 2)->nullable();
            $table->timestamp('cp14_checked_at')->nullable();
            $table->unsignedInteger('cp28_clicks')->nullable();
            $table->unsignedInteger('cp28_impressions')->nullable();
            $table->decimal('cp28_ctr', 8, 6)->nullable();
            $table->decimal('cp28_position', 8, 2)->nullable();
            $table->timestamp('cp28_checked_at')->nullable();
            $table->unsignedInteger('cp56_clicks')->nullable();
            $table->unsignedInteger('cp56_impressions')->nullable();
            $table->decimal('cp56_ctr', 8, 6)->nullable();
            $table->decimal('cp56_position', 8, 2)->nullable();
            $table->timestamp('cp56_checked_at')->nullable();
            $table->string('status', 30)->default('monitoring');
            $table->timestamp('status_updated_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['entity_type', 'entity_id']);
            $table->index('status');
        });

        Schema::create('autopilot_reports', function (Blueprint $table) {
            $table->id();
            $table->date('period_from');
            $table->date('period_to');
            $table->string('file_path', 500)->nullable();
            $table->unsignedBigInteger('file_size')->nullable();
            $table->string('status', 20)->default('generating');
            $table->timestamp('generated_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('file_deleted_at')->nullable();
            $table->unsignedInteger('download_count')->default(0);
            $table->text('error_message')->nullable();
            $table->json('scaling_recommendations')->nullable();
            $table->foreignId('run_id')->nullable()->constrained('autopilot_runs')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('autopilot_reports');
        Schema::dropIfExists('autopilot_monitoring');
        Schema::dropIfExists('autopilot_optimizations');
        Schema::dropIfExists('autopilot_opportunities');
        Schema::dropIfExists('autopilot_runs');
        Schema::dropIfExists('autopilot_settings');
    }
};
