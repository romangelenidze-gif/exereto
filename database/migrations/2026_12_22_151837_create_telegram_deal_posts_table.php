<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_deal_posts', function (Blueprint $table): void {
            $table->id();
            $table->date('day');
            $table->unsignedTinyInteger('hour');
            $table->string('price_key', 191);
            $table->unsignedBigInteger('product_id');
            $table->json('card');
            $table->string('status', 20)->default('ready');
            $table->timestamps();
            $table->unique(['day', 'hour']);
            $table->unique(['day', 'price_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_deal_posts');
    }
};
