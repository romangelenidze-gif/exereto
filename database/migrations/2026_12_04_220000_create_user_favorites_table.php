<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_favorites', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('price_key', 191);
            $table->string('feed', 32);
            $table->string('sku', 120);
            $table->decimal('saved_price', 10, 2)->nullable();
            $table->boolean('notify_price_drop')->default(false);
            $table->decimal('last_notified_price', 10, 2)->nullable();
            $table->timestamp('last_notified_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'price_key'], 'uq_uf_user_price_key');
            $table->index(['price_key', 'notify_price_drop'], 'idx_uf_key_notify');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_favorites');
    }
};
