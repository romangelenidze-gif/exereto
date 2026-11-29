<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('feed_products', function (Blueprint $table) {
            $table->string('offer_group_key', 64)->nullable()->after('model_code')->index();
            $table->unsignedSmallInteger('offers_count')->default(1)->after('variants_count');
            $table->decimal('offer_min_price', 10, 2)->nullable()->after('group_min_price');
            $table->json('group_sizes')->nullable()->after('sizes');
        });
    }

    public function down(): void
    {
        Schema::table('feed_products', function (Blueprint $table) {
            $table->dropIndex(['offer_group_key']);
            $table->dropColumn(['offer_group_key', 'offers_count', 'offer_min_price', 'group_sizes']);
        });
    }
};