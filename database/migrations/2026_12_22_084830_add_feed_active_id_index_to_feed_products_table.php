<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('feed_products', function (Blueprint $table): void {
            $table->index(['feed', 'is_active', 'id'], 'idx_fp_feed_active_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('feed_products', function (Blueprint $table): void {
            $table->dropIndex('idx_fp_feed_active_id');
        });
    }
};
