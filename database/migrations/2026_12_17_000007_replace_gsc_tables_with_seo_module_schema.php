<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Replaces the placeholder gsc_pages / gsc_queries / gsc_sync_logs tables
 * (stub schema from June 2026) with the full SEO-module GSC schema.
 *
 * New tables: gsc_settings, gsc_daily_stats, gsc_page_stats, gsc_query_stats,
 *             gsc_page_query_stats, gsc_country_stats, gsc_device_stats, gsc_sync_logs
 */
return new class extends Migration
{
    public function up(): void
    {
        // Drop old placeholder tables (cascading FKs are handled by order)
        Schema::dropIfExists('gsc_queries');
        Schema::dropIfExists('gsc_pages');
        Schema::dropIfExists('gsc_sync_logs');

        // ── gsc_settings ─────────────────────────────────────────────
        if (!Schema::hasTable('gsc_settings')) {
            Schema::create('gsc_settings', function (Blueprint $table) {
                $table->id();
                $table->string('site_url', 500)->unique();
                $table->string('service_account_email', 255)->nullable();
                $table->text('encrypted_key_json')->nullable();
                $table->boolean('is_active')->default(false);
                $table->timestamp('last_sync_at')->nullable();
                $table->timestamps();
            });
        }

        // ── gsc_daily_stats ───────────────────────────────────────────
        if (!Schema::hasTable('gsc_daily_stats')) {
            Schema::create('gsc_daily_stats', function (Blueprint $table) {
                $table->id();
                $table->foreignId('gsc_setting_id')->constrained('gsc_settings')->cascadeOnDelete();
                $table->date('date');
                $table->unsignedInteger('clicks')->default(0);
                $table->unsignedInteger('impressions')->default(0);
                $table->decimal('ctr', 8, 6)->default(0);
                $table->decimal('position', 8, 2)->default(0);
                $table->timestamps();
                $table->unique(['gsc_setting_id', 'date']);
            });
        }

        // ── gsc_page_stats ────────────────────────────────────────────
        if (!Schema::hasTable('gsc_page_stats')) {
            Schema::create('gsc_page_stats', function (Blueprint $table) {
                $table->id();
                $table->foreignId('gsc_setting_id')->constrained('gsc_settings')->cascadeOnDelete();
                $table->date('date');
                $table->string('page', 700);
                $table->unsignedInteger('clicks')->default(0);
                $table->unsignedInteger('impressions')->default(0);
                $table->decimal('ctr', 8, 6)->default(0);
                $table->decimal('position', 8, 2)->default(0);
                $table->string('entity_type', 50)->nullable();
                $table->string('entity_id', 255)->nullable();
                $table->timestamps();
                $table->index(['gsc_setting_id', 'date']);
                $table->index(['entity_type', 'entity_id']);
                $table->unique(['gsc_setting_id', 'date', 'page'], 'gsc_page_stats_uniq');
            });
        }

        // ── gsc_query_stats ───────────────────────────────────────────
        if (!Schema::hasTable('gsc_query_stats')) {
            Schema::create('gsc_query_stats', function (Blueprint $table) {
                $table->id();
                $table->foreignId('gsc_setting_id')->constrained('gsc_settings')->cascadeOnDelete();
                $table->date('date');
                $table->string('query', 700);
                $table->unsignedInteger('clicks')->default(0);
                $table->unsignedInteger('impressions')->default(0);
                $table->decimal('ctr', 8, 6)->default(0);
                $table->decimal('position', 8, 2)->default(0);
                $table->timestamps();
                $table->index(['gsc_setting_id', 'date']);
                $table->unique(['gsc_setting_id', 'date', 'query'], 'gsc_query_stats_uniq');
            });
        }

        // ── gsc_page_query_stats ──────────────────────────────────────
        if (!Schema::hasTable('gsc_page_query_stats')) {
            Schema::create('gsc_page_query_stats', function (Blueprint $table) {
                $table->id();
                $table->foreignId('gsc_setting_id')->constrained('gsc_settings')->cascadeOnDelete();
                $table->date('date');
                $table->string('page', 400);
                $table->string('query', 200);
                $table->unsignedInteger('clicks')->default(0);
                $table->unsignedInteger('impressions')->default(0);
                $table->decimal('ctr', 8, 6)->default(0);
                $table->decimal('position', 8, 2)->default(0);
                $table->timestamps();
                $table->index(['gsc_setting_id', 'date']);
                $table->unique(['gsc_setting_id', 'date', 'page', 'query'], 'gsc_pq_stats_uniq');
            });
        }

        // ── gsc_country_stats ─────────────────────────────────────────
        if (!Schema::hasTable('gsc_country_stats')) {
            Schema::create('gsc_country_stats', function (Blueprint $table) {
                $table->id();
                $table->foreignId('gsc_setting_id')->constrained('gsc_settings')->cascadeOnDelete();
                $table->date('date');
                $table->string('country', 10);
                $table->unsignedInteger('clicks')->default(0);
                $table->unsignedInteger('impressions')->default(0);
                $table->decimal('ctr', 8, 6)->default(0);
                $table->decimal('position', 8, 2)->default(0);
                $table->timestamps();
                $table->unique(['gsc_setting_id', 'date', 'country']);
            });
        }

        // ── gsc_device_stats ──────────────────────────────────────────
        if (!Schema::hasTable('gsc_device_stats')) {
            Schema::create('gsc_device_stats', function (Blueprint $table) {
                $table->id();
                $table->foreignId('gsc_setting_id')->constrained('gsc_settings')->cascadeOnDelete();
                $table->date('date');
                $table->string('device', 50);
                $table->unsignedInteger('clicks')->default(0);
                $table->unsignedInteger('impressions')->default(0);
                $table->decimal('ctr', 8, 6)->default(0);
                $table->decimal('position', 8, 2)->default(0);
                $table->timestamps();
                $table->unique(['gsc_setting_id', 'date', 'device']);
            });
        }

        // ── gsc_sync_logs (new schema) ────────────────────────────────
        if (!Schema::hasTable('gsc_sync_logs')) {
            Schema::create('gsc_sync_logs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('gsc_setting_id')->constrained('gsc_settings')->cascadeOnDelete();
                $table->string('type', 20)->default('incremental');
                $table->string('status', 20)->default('running');
                $table->date('date_from')->nullable();
                $table->date('date_to')->nullable();
                $table->unsignedInteger('rows_imported')->default(0);
                $table->text('error_message')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();
                $table->index(['gsc_setting_id', 'status']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('gsc_sync_logs');
        Schema::dropIfExists('gsc_device_stats');
        Schema::dropIfExists('gsc_country_stats');
        Schema::dropIfExists('gsc_page_query_stats');
        Schema::dropIfExists('gsc_query_stats');
        Schema::dropIfExists('gsc_page_stats');
        Schema::dropIfExists('gsc_daily_stats');
        Schema::dropIfExists('gsc_settings');

        // Restore old placeholder tables
        Schema::create('gsc_pages', function (Blueprint $table) {
            $table->id();
            $table->string('url')->unique();
            $table->date('date')->nullable()->index();
            $table->unsignedInteger('clicks')->default(0);
            $table->unsignedInteger('impressions')->default(0);
            $table->decimal('ctr', 8, 4)->default(0);
            $table->decimal('position', 8, 2)->nullable();
            $table->json('payload_json')->nullable();
            $table->timestamps();
        });
        Schema::create('gsc_queries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gsc_page_id')->nullable()->constrained('gsc_pages')->cascadeOnDelete();
            $table->string('query')->index();
            $table->date('date')->nullable()->index();
            $table->unsignedInteger('clicks')->default(0);
            $table->unsignedInteger('impressions')->default(0);
            $table->decimal('ctr', 8, 4)->default(0);
            $table->decimal('position', 8, 2)->nullable();
            $table->json('payload_json')->nullable();
            $table->timestamps();
        });
        Schema::create('gsc_sync_logs', function (Blueprint $table) {
            $table->id();
            $table->string('status')->default('pending')->index();
            $table->unsignedInteger('days')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->unsignedInteger('pages_count')->default(0);
            $table->unsignedInteger('queries_count')->default(0);
            $table->text('message')->nullable();
            $table->json('payload_json')->nullable();
            $table->timestamps();
        });
    }
};
