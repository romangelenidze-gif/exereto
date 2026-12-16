<?php

namespace App\Console\Commands;

use App\Services\PriceHistoryService;
use Illuminate\Console\Command;
use InvalidArgumentException;

class SnapshotPriceHistoryCommand extends Command
{
    protected $signature = 'prices:snapshot {--date= : Дата снимка текущих цен YYYY-MM-DD, от последней записи до сегодня}';

    protected $description = 'Сохраняет изменения цен по всем видимым товарам в feed_product_price_history';

    public function handle(PriceHistoryService $service): int
    {
        try {
            $stats = $service->snapshot($this->option('date'));
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::INVALID;
        }

        $this->info(sprintf(
            'Снимок цен завершён за %.2f сек | Проверено: %d | Записано: %d (новых: %d, снижений: %d, ростов: %d)',
            $stats['elapsed_sec'],
            $stats['scanned'],
            $stats['recorded'],
            $stats['initial'],
            $stats['drops'],
            $stats['increases']
        ));

        return self::SUCCESS;
    }
}
