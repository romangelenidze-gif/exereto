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
        Schema::create('catalog_model_names', function (Blueprint $table) {
            $table->char('pair_key', 64)->primary();
            $table->string('brand');
            $table->string('candidate');
            $table->string('decision', 24)->index();
            $table->text('example');
            $table->unsignedInteger('products');
            $table->unsignedInteger('distinct_titles');
            $table->unsignedInteger('feed_count');
            $table->string('classifier');
            $table->timestamp('checked_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('catalog_model_names');
    }
};
