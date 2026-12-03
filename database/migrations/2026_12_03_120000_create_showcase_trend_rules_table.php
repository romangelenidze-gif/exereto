<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('showcase_trend_rules', function (Blueprint $table) {
            $table->id();
            $table->string('brand', 100)->index();
            $table->string('model', 160);
            $table->json('must_tokens');
            $table->json('any_tokens')->nullable();
            $table->json('exclude_tokens')->nullable();
            $table->string('category_l1', 40)->nullable()->index();
            $table->unsignedTinyInteger('rank')->default(10);
            $table->string('season_note', 180)->nullable();
            $table->string('source', 16)->default('llm')->index(); // llm | manual
            $table->unsignedInteger('matched_count')->default(0);
            $table->boolean('is_active')->default(true)->index();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('showcase_trend_rules');
    }
};
