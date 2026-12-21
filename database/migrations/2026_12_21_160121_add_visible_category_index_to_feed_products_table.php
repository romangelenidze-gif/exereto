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
                ['is_active', 'in_stock', 'cascade_hidden', 'category_id'],
                'idx_fp_visible_category'
            );
        });
    }

    public function down(): void
    {
        Schema::table('feed_products', function (Blueprint $table): void {
            $table->dropIndex('idx_fp_visible_category');
        });
    }
};
