<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('feed_product_price_history', function (Blueprint $table): void {
            $table->id();
            $table->string('price_key', 191);
            $table->date('recorded_date');
            $table->decimal('price', 10, 2);
            $table->decimal('previous_price', 10, 2)->nullable();
            $table->string('min_feed', 32);
            $table->unsignedSmallInteger('offers_count')->default(1);

            $table->unique(['price_key', 'recorded_date'], 'uq_fpph_key_date');
            $table->index('recorded_date', 'idx_fpph_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feed_product_price_history');
    }
};
