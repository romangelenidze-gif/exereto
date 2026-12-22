<?php

namespace App\Console\Commands;

use App\Services\DealPublisher;
use App\Services\TelegramDealPost;
use Illuminate\Console\Command;

class PublishTelegramDealCommand extends Command
{
    protected $signature = 'deals:publish';

    protected $description = 'Отправить подготовленную скидку в Telegram в назначенную минуту по Тбилиси';

    public function handle(DealPublisher $publisher, TelegramDealPost $post): int
    {
        return $publisher->publish($post) ? self::SUCCESS : self::FAILURE;
    }
}
