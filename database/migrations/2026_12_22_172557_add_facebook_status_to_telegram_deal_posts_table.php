<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_deal_posts', function (Blueprint $table): void {
            $table->string('facebook_status', 20)->default('ready');
        });
    }

    public function down(): void
    {
        Schema::table('telegram_deal_posts', function (Blueprint $table): void {
            $table->dropColumn('facebook_status');
        });
    }
};
