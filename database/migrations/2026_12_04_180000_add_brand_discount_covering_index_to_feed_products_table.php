<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('feed_products', function (Blueprint $table): void {
            $table->index(
                ['is_active', 'in_stock', 'brand', 'discount_percent'],
                'idx_fp_active_stock_brand_disc'
            );
        });
    }

    public function down(): void
    {
        Schema::table('feed_products', function (Blueprint $table): void {
            $table->dropIndex('idx_fp_active_stock_brand_disc');
        });
    }
};
