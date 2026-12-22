<?php

namespace App\Console\Commands;

use App\Services\DealPublisher;
use App\Services\FacebookDealPost;
use Illuminate\Console\Command;

class PublishFacebookDealCommand extends Command
{
    protected $signature = 'deals:facebook-publish';

    protected $description = 'Отправить подготовленную скидку в Facebook в назначенную минуту по Тбилиси';

    public function handle(DealPublisher $publisher, FacebookDealPost $post): int
    {
        return $publisher->publish($post) ? self::SUCCESS : self::FAILURE;
    }
}
