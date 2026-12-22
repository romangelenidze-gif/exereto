<?php

namespace App\Console\Commands;

use App\Services\TelegramDealPost;
use App\Services\TelegramDealSelection;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

class PreviewTelegramDealsCommand extends Command
{
    protected $signature = 'deals:preview {--limit=3 : От 1 до 10 публикаций} {--test-private : Отправить один пример в личный чат администратора}';

    protected $description = 'Предпросмотр грузинских скидок за сегодня и личный тест';

    public function handle(TelegramDealSelection $selection, TelegramDealPost $post): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10]]);
        if ($limit === false) {
            $this->error('Укажите --limit от 1 до 10.');

            return self::INVALID;
        }

        $started = hrtime(true);
        $private = (bool) $this->option('test-private');
        $today = today();
        $this->info(($private ? 'Личный тест · ' : 'Предпросмотр без отправки · ').config('services.telegram_deals.channel').' · '.$today->toDateString());
        $selectionResult = $selection->candidates();
        $brands = [];
        foreach ($selectionResult['cards'] as $card) {
            $brand = $card['brand'] ?: mb_strtolower($card['title']);
            if (isset($brands[$brand])) {
                continue;
            }
            $brands[$brand] = true;
            $caption = $post->caption($card, $card['title']);
            $this->newLine();
            foreach (explode("\n", html_entity_decode(strip_tags($caption))) as $line) {
                $this->line($line, null, OutputInterface::OUTPUT_RAW);
            }
            $this->line('👉 '.$card['url'], null, OutputInterface::OUTPUT_RAW);
            if ($private) {
                if (! $post->sendPrivateTest($caption, $card['photo'], $card['url'])) {
                    $this->error('Отправка не подтверждена. Проверьте личный чат, токен бота и доступность фото.');

                    return self::FAILURE;
                }
                $this->info('Отправлено только в личный чат администратора.');
                break;
            }
            if (count($brands) >= $limit) {
                break;
            }
        }
        if ($brands === []) {
            $this->warn('В выборке нет подходящих скидок.');
        }

        $this->info(sprintf('Кандидатов: %d | Время: %.2f с | Пик PHP: %.1f МБ', $selectionResult['count'], (hrtime(true) - $started) / 1e9, memory_get_peak_usage(true) / 1048576));

        return self::SUCCESS;
    }
}
