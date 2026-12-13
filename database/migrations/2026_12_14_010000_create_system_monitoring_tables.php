<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('system_task_runs')) {
            Schema::create('system_task_runs', function (Blueprint $table) {
                $table->id();
                $table->string('command', 100)->index();
                $table->string('status', 20)->default('running')->index(); // running | ok | failed
                $table->smallInteger('exit_code')->nullable();
                $table->unsignedInteger('duration_ms')->nullable();
                $table->json('meta')->nullable();
                $table->text('error_summary')->nullable();
                $table->timestamp('started_at')->index();
                $table->timestamp('finished_at')->nullable();
            });
        }

        if (!Schema::hasTable('system_slow_events')) {
            Schema::create('system_slow_events', function (Blueprint $table) {
                $table->id();
                $table->string('type', 20)->index(); // request | sql
                $table->string('signature', 255)->index();
                $table->unsignedInteger('duration_ms')->index();
                $table->text('context')->nullable();
                $table->timestamp('created_at')->index();
            });
        }

        if (!Schema::hasTable('system_health_snapshots')) {
            Schema::create('system_health_snapshots', function (Blueprint $table) {
                $table->id();
                $table->timestamp('captured_at')->index();
                $table->smallInteger('http_status')->nullable();
                $table->unsignedInteger('http_ms')->nullable();
                $table->string('cache_status', 32)->nullable();
                $table->float('load_1m')->nullable();
                $table->float('ram_used_pct')->nullable();
                $table->float('disk_used_pct')->nullable();
                $table->float('shm_used_pct')->nullable();
                $table->float('redis_mb')->nullable();
                $table->boolean('meili_ok')->default(true);
                $table->unsignedInteger('pending_jobs')->default(0);
                $table->unsignedInteger('failed_jobs')->default(0);
                $table->unsignedInteger('errors_15m')->default(0);
                $table->unsignedInteger('slow_events_15m')->default(0);
                $table->json('meta')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('system_health_snapshots');
        Schema::dropIfExists('system_slow_events');
        Schema::dropIfExists('system_task_runs');
    }
};