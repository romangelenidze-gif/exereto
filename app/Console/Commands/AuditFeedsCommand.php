<?php

namespace App\Console\Commands;

use App\Models\FeedProduct;
use App\Services\Feeds\FeedAuditQuery;
use App\Services\Feeds\FeedAuditSnapshot;
use App\Services\SystemMonitorService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Meilisearch\Client;

class AuditFeedsCommand extends Command
{
    protected $signature = 'feeds:audit {--explain : Показать планы SQL без запуска аудита}';

    protected $description = 'Проверка целостности БД, синхронизации с Meilisearch, свежести фидов и качества фильтрации';

    public function handle(FeedAuditQuery $audit, FeedAuditSnapshot $snapshot): int
    {
        if ($this->option('explain')) {
            foreach ($audit->plans() as $label => $plan) {
                $this->line($label.' '.json_encode($plan, JSON_THROW_ON_ERROR));
            }

            return self::SUCCESS;
        }

        $warnings = [];
        $critical = [];

        $started = hrtime(true);
        $rows = $snapshot->verifiedRows();
        $mode = $rows === null ? 'full' : 'verified';
        $rows ??= $audit->summary()->get();
        $sqlMs = (int) round((hrtime(true) - $started) / 1e6);
        $meiliMs = null;

        SystemMonitorService::recordFeedAudit($rows);

        $table = [];
        $activeTotal = 0;
        $visibleTotal = 0;

        foreach ($rows as $r) {
            $activeTotal += (int) $r->active;
            $visibleTotal += (int) $r->visible;
            $table[] = [
                $r->feed,
                $r->total,
                $r->active,
                $r->inactive,
                $r->active_oos,
                $r->with_ean,
                $r->cascade_cnt,
                $r->last_seen,
            ];

            if ($r->last_seen && Carbon::parse($r->last_seen)->lt(now()->subHours(36))) {
                $warnings[] = "Фид {$r->feed} не обновлялся более 36 часов (last_seen: {$r->last_seen})";
            }
        }

        $this->table(
            ['Feed', 'Total', 'Active', 'Inactive', 'Active OOS', 'With EAN', 'Cascade', 'Last Seen'],
            $table
        );

        if (config('scout.driver') === 'meilisearch') {
            $started = hrtime(true);
            try {
                $client = app(Client::class);
                $indexName = (new FeedProduct)->searchableAs();
                $stats = $client->index($indexName)->stats();
                $meiliDocs = (int) ($stats['numberOfDocuments'] ?? 0);
                $drift = abs($meiliDocs - $visibleTotal);

                $this->info("MySQL active: {$activeTotal} (visible: {$visibleTotal}) | Meilisearch docs: {$meiliDocs} | Расхождение: {$drift}");
                if ($drift > 500) {
                    $critical[] = "Критический рассинхрон MySQL visible ({$visibleTotal}) vs Meilisearch ({$meiliDocs}) — риск 404!";
                }
            } catch (\Throwable $e) {
                $critical[] = 'Meilisearch недоступен: '.$e->getMessage();
            } finally {
                $meiliMs = (int) round((hrtime(true) - $started) / 1e6);
            }
        }

        $this->line('Audit timing: SQL='.$sqlMs.' ms | Meilisearch='.($meiliMs === null ? 'off' : $meiliMs.' ms'));
        $this->line("Audit mode: {$mode}");
        Log::info('Feed audit timings', ['mode' => $mode, 'sql_ms' => $sqlMs, 'meilisearch_ms' => $meiliMs]);

        $junkCount = (int) $rows->sum('forbidden_count');

        if ($junkCount > 0) {
            $warnings[] = "Найдено {$junkCount} активных товаров из запрещённых категорий в toysgr/moustakas/public.";
        }

        foreach ($warnings as $w) {
            $this->warn("WARN: {$w}");
        }

        if ($critical !== []) {
            foreach ($critical as $c) {
                $this->error("CRITICAL: {$c}");
            }

            return self::FAILURE;
        }

        $this->info('Аудит завершён: критических ошибок нет.');

        return self::SUCCESS;
    }
}
