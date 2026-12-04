<?php

namespace App\Console\Commands;

use App\Services\PriceHistoryService;
use Illuminate\Console\Command;

class SnapshotPriceHistoryCommand extends Command
{
    protected $signature = 'prices:snapshot {--date= : Дата снимка YYYY-MM-DD (по умолчанию сегодня)}';

    protected $description = 'Сохраняет изменения цен по всем видимым товарам в feed_product_price_history';

    public function handle(PriceHistoryService $service): int
    {
        $date = $this->option('date') ? (string) $this->option('date') : null;
        $stats = $service->snapshot($date);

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
