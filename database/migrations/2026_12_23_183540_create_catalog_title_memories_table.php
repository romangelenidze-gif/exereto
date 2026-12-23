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
        Schema::create('catalog_title_memories', function (Blueprint $table): void {
            $table->id();
            $table->string('feed', 64);
            $table->string('sku', 64);
            $table->string('locale', 8);
            $table->text('source');
            $table->text('title')->nullable();
            $table->string('status', 20);
            $table->json('reasons');
            $table->unsignedBigInteger('editor_id')->nullable();
            $table->char('current_key', 64)->nullable()->unique();
            $table->char('term_key', 64)->nullable()->index();
            $table->string('brand')->nullable();
            $table->text('term_translation')->nullable();
            $table->timestamps();
            $table->index(['feed', 'sku', 'locale']);
            $table->index(['status', 'locale']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('catalog_title_memories');
    }
};
