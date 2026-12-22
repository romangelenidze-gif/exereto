<?php

namespace App\Console\Commands;

use App\Services\FacebookDealPost;
use Illuminate\Console\Command;

class CheckFacebookDealsCommand extends Command
{
    protected $signature = 'deals:facebook-check';

    protected $description = 'Проверить соответствие токена странице Facebook без публикации';

    public function handle(FacebookDealPost $facebook): int
    {
        $error = $facebook->check();
        if ($error !== '') {
            $this->error($error);

            return self::FAILURE;
        }
        $this->info('Page ID подтверждён: '.config('services.facebook_deals.page_id'));
        $this->info(config('services.facebook_deals.enabled') === true ? 'Автопубликация включена' : 'Автопубликация выключена');

        return self::SUCCESS;
    }
}
