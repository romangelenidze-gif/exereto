<?php

namespace App\Console\Commands;

use App\Services\Monitoring\InfrastructureMetrics;
use App\Services\SystemMonitorService;
use Illuminate\Console\Command;

class SiteMonitorCommand extends Command
{
    protected $signature = 'site:monitor {--no-alerts : Capture snapshot without sending Telegram alerts}';

    protected $description = 'Capture site/VPS health snapshot and dispatch critical Telegram alerts on anomalies';

    public function handle(SystemMonitorService $monitor, InfrastructureMetrics $infrastructure): int
    {
        $alerts = ! $this->option('no-alerts');
        $http = $infrastructure->homepage(true);
        $homepageAlert = $alerts ? $monitor->evaluateHomepage($http) : null;
        if ($homepageAlert !== null) {
            $this->warn('Alerts sent: '.$homepageAlert);
        }

        $m = $monitor->captureSnapshot($http);

        $this->line(sprintf(
            'Snapshot OK | HTTP=%s (%sms) | Load=%s | RAM=%s%% | Disk=%s%% | shm=%s%% | Meili=%s | Jobs=%d/%d | Err15m=%d',
            $m['http']['status'] ?? 'n/a',
            $m['http']['ms'] ?? 'n/a',
            $m['infra']['load_1m'] ?? 'n/a',
            $m['infra']['ram_used_pct'] ?? 'n/a',
            $m['infra']['disk_used_pct'] ?? 'n/a',
            $m['infra']['shm_used_pct'] ?? 'n/a',
            $m['infra']['meili_ok'] ? 'OK' : 'DOWN',
            $m['queues']['pending'],
            $m['queues']['failed'],
            $m['logs']['errors_15m']
        ));

        if ($alerts) {
            $sent = $monitor->evaluateAlerts($m);
            if ($sent !== []) {
                $this->warn('Alerts sent: '.implode(', ', $sent));
            }
        }

        return self::SUCCESS;
    }
}
