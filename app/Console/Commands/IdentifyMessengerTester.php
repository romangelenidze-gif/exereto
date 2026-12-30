<?php

namespace App\Console\Commands;

use App\Services\MessengerDiagnostics;
use App\Services\MessengerPairing;
use Illuminate\Console\Command;

class IdentifyMessengerTester extends Command
{
    protected $signature = 'messenger:pair {--result : Read the matched sender ID} {--status : Show recent test stages without identifiers}';

    protected $description = 'Определить PSID тестировщика Messenger без отправки ответов';

    public function handle(): int
    {
        $config = config('services.messenger');
        $page = (string) $config['page_id'];
        if ($this->option('status')) {
            if ($config['mode'] !== 'test') {
                $this->error('Requires MESSENGER_MODE=test');

                return self::FAILURE;
            }
            foreach (MessengerDiagnostics::report() as $stage => $value) {
                $this->line($stage.' '.$value);
            }

            return self::SUCCESS;
        }
        if ($config['mode'] !== 'test' || filled($config['test_sender'])) {
            $this->error('Нужны MESSENGER_MODE=test и пустой MESSENGER_TEST_PSID.');

            return self::FAILURE;
        }
        if (! preg_match('/^[1-9]\d{0,24}$/D', $page) || strlen((string) $config['secret']) < 32 || blank($config['token'])) {
            $this->error('Проверьте MESSENGER_PAGE_ID, MESSENGER_APP_SECRET и MESSENGER_PAGE_TOKEN.');

            return self::FAILURE;
        }
        if ($this->option('result')) {
            $sender = MessengerPairing::result($page);
            if ($sender === null) {
                $this->warn('Код ещё не получен или истекли 5 минут.');

                return self::FAILURE;
            }
            $this->line('MESSENGER_TEST_PSID='.$sender);
        } else {
            $this->info('Отправьте этот код странице из личного Messenger в течение 5 минут.');
            $this->line(MessengerPairing::start($page));
        }

        return self::SUCCESS;
    }
}
