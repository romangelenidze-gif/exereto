<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class GenerateVapidKeysCommand extends Command
{
    protected $signature = 'push:vapid';

    protected $description = 'Генерирует бесплатные VAPID-ключи для браузерных Web Push уведомлений';

    public function handle(): int
    {
        if (!class_exists(\Minishlink\WebPush\VAPID::class)) {
            $this->error('Сначала установите пакет: composer require minishlink/web-push');
            return self::FAILURE;
        }

        $keys = \Minishlink\WebPush\VAPID::createVapidKeys();
        $this->info('Добавьте эти 3 строки в .env на сервере:');
        $this->line('VAPID_SUBJECT=mailto:support@exereto.com');
        $this->line('VAPID_PUBLIC_KEY=' . $keys['publicKey']);
        $this->line('VAPID_PRIVATE_KEY=' . $keys['privateKey']);

        return self::SUCCESS;
    }
}
