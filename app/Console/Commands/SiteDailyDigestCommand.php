<?php

namespace App\Console\Commands;

use App\Services\SystemMonitorService;
use Illuminate\Console\Command;

class SiteDailyDigestCommand extends Command
{
    protected $signature = 'site:daily-digest {--dry-run : Print digest without sending to Telegram} {--no-llm : Skip live LLM probe}';
    protected $description = 'Send compact morning operational digest to admin Telegram chat';

    public function handle(SystemMonitorService $monitor): int
    {
        $html = $monitor->buildDailyDigestHtml(!$this->option('no-llm'));

        if ($this->option('dry-run')) {
            $this->line(strip_tags($html));
            return self::SUCCESS;
        }

        $res = $monitor->sendTelegramRaw($html);
        if (!$res['ok']) {
            $this->error('Telegram digest failed: ' . ($res['error'] ?? 'unknown error'));
            return self::FAILURE;
        }

        $this->info('Morning digest sent to Telegram.');
        return self::SUCCESS;
    }
}