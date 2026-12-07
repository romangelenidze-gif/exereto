<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('showcase_trend_rules')) {
            Schema::table('showcase_trend_rules', function (Blueprint $table) {
                if (!Schema::hasColumn('showcase_trend_rules', 'alt_tokens')) {
                    $table->json('alt_tokens')->nullable()->after('exclude_tokens');
                }
                if (!Schema::hasColumn('showcase_trend_rules', 'alt_color')) {
                    $table->string('alt_color', 32)->nullable()->after('alt_tokens');
                }
                if (!Schema::hasColumn('showcase_trend_rules', 'alt_matched_count')) {
                    $table->unsignedInteger('alt_matched_count')->default(0)->after('matched_count');
                }
            });
        }

        if (Schema::hasTable('feed_products') && !Schema::hasColumn('feed_products', 'catalog_score')) {
            Schema::table('feed_products', function (Blueprint $table) {
                $table->unsignedInteger('catalog_score')->default(100000)->after('priority_score');
                $table->index('catalog_score', 'idx_fp_catalog_score');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('feed_products') && Schema::hasColumn('feed_products', 'catalog_score')) {
            Schema::table('feed_products', function (Blueprint $table) {
                $table->dropIndex('idx_fp_catalog_score');
                $table->dropColumn('catalog_score');
            });
        }

        if (Schema::hasTable('showcase_trend_rules')) {
            Schema::table('showcase_trend_rules', function (Blueprint $table) {
                $cols = [];
                foreach (['alt_tokens', 'alt_color', 'alt_matched_count'] as $col) {
                    if (Schema::hasColumn('showcase_trend_rules', $col)) {
                        $cols[] = $col;
                    }
                }
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};