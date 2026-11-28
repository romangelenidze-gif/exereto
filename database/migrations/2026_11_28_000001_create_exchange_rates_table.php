<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->id();$table->string('pair', 16)->unique(); // например, EUR_GEL
            $table->decimal('rate', 12, 6);
            $table->string('source', 32)->default('nbg');$table->date('rate_date')->nullable();
            $table->timestamp('fetched_at')->nullable();$table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_rates');
    }
};