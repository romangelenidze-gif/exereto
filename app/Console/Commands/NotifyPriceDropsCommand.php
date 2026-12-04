<?php

namespace App\Console\Commands;

use App\Services\PriceDropAlertService;
use Illuminate\Console\Command;

class NotifyPriceDropsCommand extends Command
{
    protected $signature = 'prices:notify-drops {--dry-run : Только посчитать снижения без отправки}';

    protected $description = 'Отправляет сводные уведомления о снижении цен (Brevo Email, Telegram, Web Push)';

    public function handle(PriceDropAlertService $service): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $stats = $service->dispatch($dryRun);

        $this->info(sprintf(
            '%s | Пользователей проверено: %d | Уведомлено: %d | Снижений: %d (Email: %d, Telegram: %d, Push: %d)',
            $dryRun ? '[DRY-RUN]' : 'Уведомления отправлены',
            $stats['users_checked'],
            $stats['users_notified'],
            $stats['drops_found'],
            $stats['emails_sent'],
            $stats['telegram_sent'],
            $stats['push_sent']
        ));

        return self::SUCCESS;
    }
}
