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
        Schema::table('catalog_title_memories', function (Blueprint $table): void {
            $table->char('approval_key', 64)->nullable()->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('catalog_title_memories', function (Blueprint $table): void {
            $table->dropIndex(['approval_key']);
            $table->dropColumn('approval_key');
        });
    }
};
