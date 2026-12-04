<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

class SetTelegramWebhookCommand extends Command
{
    protected $signature = 'telegram:set-webhook';

    protected $description = 'Регистрирует webhook Telegram-бота для Exereto';

    public function handle(): int
    {
        $token = (string) config('services.telegram.bot_token');
        $secret = (string) config('services.telegram.webhook_secret');
        $appUrl = rtrim((string) config('app.url', 'https://exereto.com'), '/');

        if ($token === '' || $secret === '') {
            $this->error('Задайте TELEGRAM_BOT_TOKEN и TELEGRAM_WEBHOOK_SECRET в .env');
            return self::FAILURE;
        }

        $webhookUrl = "{$appUrl}/api/telegram/webhook/{$secret}";
        $res = Http::timeout(15)->post("https://api.telegram.org/bot{$token}/setWebhook", [
            'url' => $webhookUrl,
            'allowed_updates' => ['message'],
        ]);

        if ($res->successful() && ($res->json('ok') === true)) {
            $this->info("Webhook зарегистрирован: {$webhookUrl}");
            return self::SUCCESS;
        }

        $this->error('Ошибка Telegram API: ' . $res->body());
        return self::FAILURE;
    }
}
