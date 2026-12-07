<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('user_alert_preferences') && !Schema::hasColumn('user_alert_preferences', 'min_drop_percent')) {
            Schema::table('user_alert_preferences', function (Blueprint $table): void {
                $table->unsignedTinyInteger('min_drop_percent')->nullable()->after('preferred_locale');
            });
        }

        if (!Schema::hasTable('user_category_alerts')) {
            Schema::create('user_category_alerts', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->string('category_slug', 120);
                $table->string('category_name', 180)->nullable();
                $table->unsignedTinyInteger('min_drop_percent')->default(20);
                $table->decimal('max_price_eur', 10, 2)->nullable();
                $table->boolean('in_stock_only')->default(true);
                $table->timestamp('last_notified_at')->nullable();
                $table->json('last_notified_keys')->nullable();
                $table->timestamps();

                $table->unique(['user_id', 'category_slug'], 'uq_uca_user_cat');
                $table->index(['category_slug', 'min_drop_percent'], 'idx_uca_cat_pct');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_category_alerts');

        if (Schema::hasTable('user_alert_preferences') && Schema::hasColumn('user_alert_preferences', 'min_drop_percent')) {
            Schema::table('user_alert_preferences', function (Blueprint $table): void {
                $table->dropColumn('min_drop_percent');
            });
        }
    }
};