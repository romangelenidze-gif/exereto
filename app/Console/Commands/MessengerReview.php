<?php

namespace App\Console\Commands;

use App\Services\MessengerReviewAccess;
use Illuminate\Console\Command;

class MessengerReview extends Command
{
    protected $signature = 'messenger:review {--revoke : Cancel the phrase and all review sessions}';

    protected $description = 'Создать временную фразу доступа к FAQ для Meta App Review';

    public function handle(): int
    {
        $page = (string) config('services.messenger.page_id');
        if ($this->option('revoke')) {
            MessengerReviewAccess::revoke($page);
            $this->info('Доступ для проверки отозван.');

            return self::SUCCESS;
        }
        if (config('services.messenger.mode') !== 'test' || ! preg_match('/^[1-9]\d{0,24}$/D', $page)
            || blank(config('services.messenger.test_sender'))) {
            $this->error('Нужны тестовый режим, страница и привязанный тестировщик.');

            return self::FAILURE;
        }
        $phrase = MessengerReviewAccess::issue($page);
        if ($phrase === null) {
            $this->error('Фраза уже действует. Для замены сначала выполните messenger:review --revoke.');

            return self::FAILURE;
        }
        $this->info('Фраза для Meta App Review на 14 дней. Доступ к FAQ на 1 час после ввода.');
        $this->line($phrase);

        return self::SUCCESS;
    }
}
