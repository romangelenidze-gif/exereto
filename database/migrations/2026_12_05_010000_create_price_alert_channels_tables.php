<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_alert_preferences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('email_enabled')->default(true);
            $table->boolean('telegram_enabled')->default(false);
            $table->boolean('push_enabled')->default(false);
            $table->string('telegram_chat_id', 64)->nullable()->index();
            $table->string('telegram_username', 100)->nullable();
            $table->string('telegram_link_token', 64)->nullable()->unique();
            $table->timestamp('telegram_link_expires_at')->nullable();
            $table->string('unsubscribe_token', 64)->unique();
            $table->string('preferred_locale', 5)->default('ru');
            $table->timestamps();
        });

        Schema::create('user_push_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('endpoint_hash', 64);
            $table->text('endpoint');
            $table->string('public_key', 255);
            $table->string('auth_token', 255);
            $table->string('content_encoding', 32)->default('aes128gcm');
            $table->string('user_agent', 255)->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'endpoint_hash'], 'uq_ups_user_endpoint');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_push_subscriptions');
        Schema::dropIfExists('user_alert_preferences');
    }
};
