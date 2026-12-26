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
        Schema::table('feed_products', function (Blueprint $table): void {
            $table->char('color_family', 24)->nullable()->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('feed_products', function (Blueprint $table): void {
            $table->dropIndex(['color_family']);
            $table->dropColumn('color_family');
        });
    }
};
