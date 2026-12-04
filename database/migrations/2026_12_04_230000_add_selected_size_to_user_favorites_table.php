<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_favorites', function (Blueprint $table): void {
            $table->string('selected_size', 40)->nullable()->after('sku');
        });
    }

    public function down(): void
    {
        Schema::table('user_favorites', function (Blueprint $table): void {
            $table->dropColumn('selected_size');
        });
    }
};
