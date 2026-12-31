<?php

namespace App\Console\Commands;

use App\Models\FeedProduct;
use App\Services\Monitoring\NginxTraffic;
use App\Services\ServerActivity;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Meilisearch\Client;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Throwable;

class SitePerformanceCommand extends Command
{
    protected $signature = 'site:performance {--hours=24 : Report the last 1-168 hours}
        {--meili : Read live index settings and rank recorded slow catalog requests by engine time}
        {--nginx : Read Nginx combined access logs from standard input}
        {--nginx-zone= : Include error logs in the given time zone and correlate dry-run peaks with Laravel}
        {--minute= : Focus --nginx on one UTC minute (Y-m-d H:i) instead of --hours}';

    protected $description = 'Summarize storefront probes, slow operations, database memory and search indexing without running a sync';

    public function handle(): int
    {
        $hours = filter_var($this->option('hours'), FILTER_VALIDATE_INT);
        if ($hours < 1 || $hours > 168) {
            $this->error('Expected 1-168 hours.');

            return self::INVALID;
        }

        $minute = $this->option('minute');
        if ($minute !== null) {
            $time = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $minute, new DateTimeZone('UTC'));
            if (! $this->option('nginx') || ! $time || $time->format('Y-m-d H:i') !== $minute) {
                $this->error('Use --nginx --minute="YYYY-MM-DD HH:MM" (UTC).');

                return self::INVALID;
            }
        }

        $zone = null;
        if ($this->option('nginx-zone') !== null) {
            $name = $this->option('nginx-zone');
            if (! $this->option('nginx') || ! in_array($name, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
                $this->error('Use --nginx --nginx-zone with the Nginx time zone, e.g. Europe/Berlin.');

                return self::INVALID;
            }
            $zone = new DateTimeZone($name);
        }

        if ($this->option('meili')) {
            if ($this->option('nginx')) {
                $this->error('Use --meili separately from --nginx.');

                return self::INVALID;
            }

            return $this->meiliReport($hours);
        }

        if ($this->option('nginx')) {
            $input = $this->input instanceof StreamableInputInterface ? $this->input->getStream() : null;
            $input ??= defined('STDIN') ? STDIN : null;
            if (! is_resource($input) || stream_isatty($input)) {
                $this->error('Pipe the Nginx combined access log into this command.');

                return self::INVALID;
            }

            $lines = static function () use ($input): \Generator {
                while (($line = fgets($input)) !== false) {
                    yield $line;
                }
            };
            $until = isset($time) ? $time->getTimestamp() + 59 : now()->timestamp;
            $since = isset($time) ? $time->getTimestamp() : $until - $hours * 3600;
            $report = app(NginxTraffic::class)->summarize($lines(), $since, $until, $zone);
            $this->line('Nginx='.json_encode($report));
            if ($peak = $report['pdp_dry_run']['peak_minute_utc'] ?? null) {
                $this->slowProductsAtPeak($peak);
            }

            return $report['total']['requests'] > 0 ? self::SUCCESS : self::FAILURE;
        }

        $this->infrastructure();
        foreach (['system_health_snapshots', 'system_slow_events', 'system_task_runs'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->warn("Monitoring history unavailable. Missing table {$table}.");

                return self::FAILURE;
            }
        }

        $since = now()->subHours($hours);
        $snapshots = DB::table('system_health_snapshots')->where('captured_at', '>=', $since)
            ->orderBy('captured_at')->get(['captured_at', 'ram_used_pct', 'http_status', 'http_ms', 'cache_status', 'meta']);
        $ok = $snapshots->where('http_status', 200);
        $this->line("Since={$since} Probes=".$snapshots->count().' HTTP200='.$ok->count());
        foreach ($snapshots->where('http_status', '!=', 200)->take(-10) as $snapshot) {
            $this->line(sprintf('HomepageFailure at=%s status=%d duration=%dms',
                $snapshot->captured_at, $snapshot->http_status, $snapshot->http_ms));
        }
        $times = $ok->pluck('http_ms')->filter(fn ($ms): bool => is_numeric($ms))->sort()->values();
        if ($times->isNotEmpty()) {
            $this->line(sprintf('Homepage HTTP200 p50=%dms p95=%dms max=%dms',
                $times[(int) ceil($times->count() * 0.5) - 1], $times[(int) ceil($times->count() * 0.95) - 1], $times->last()));
        }
        $this->line('HomepageCacheHeaders='.$ok->countBy(fn (object $row): string => $row->cache_status ?: 'unknown')->toJson());
        $this->line('Activity='.json_encode(ServerActivity::summarize($snapshots)));

        $events = DB::table('system_slow_events')->where('created_at', '>=', $since)
            ->get(['signature', 'type', 'duration_ms', 'context', 'created_at']);
        $this->line('SlowEvents='.$events->countBy('type')->toJson());
        $requests = $events->where('type', 'request')->sortByDesc('duration_ms');
        foreach (['pdp_ms' => 'SlowPDP', 'catalog_ms' => 'SlowCatalog'] as $field => $label) {
            $stageTotals = [];
            $stageMax = [];
            $stageCounts = [];
            $samples = 0;
            foreach ($requests as $event) {
                $data = explode(" {$field}=", (string) $event->context, 2);
                $stages = json_decode($data[1] ?? '', true);
                if (! is_array($stages)) {
                    continue;
                }
                $samples++;
                if ($samples <= 5) {
                    $pagination = $field === 'catalog_ms' && preg_match('/ page=\d+ sort=[a-z_]+$/D', $data[0], $match)
                        ? $match[0] : '';
                    $this->line(sprintf('%sRequest at=%s route=%s%s kernel=%dms StagesMs=%s',
                        $label, $event->created_at, $this->routeGroup($event->signature), $pagination, $event->duration_ms,
                        json_encode(array_filter($stages, 'is_int'))));
                }
                foreach ($stages as $stage => $ms) {
                    $stageTotals[$stage] = ($stageTotals[$stage] ?? 0) + (int) $ms;
                    $stageMax[$stage] = max($stageMax[$stage] ?? 0, (int) $ms);
                    $stageCounts[$stage] = ($stageCounts[$stage] ?? 0) + 1;
                }
            }
            if ($samples > 0) {
                arsort($stageTotals);
                $this->line("{$label} Samples={$samples} TotalMs=".json_encode($stageTotals));
                if ($field === 'catalog_ms') {
                    $this->line('CatalogStages InclusiveMaxMs='.json_encode($stageMax).' Requests='.json_encode($stageCounts));
                }
            }
        }
        foreach (['request', 'sql'] as $type) {
            $groups = $events->where('type', $type)->groupBy(function (object $event) use ($type): string {
                if ($type === 'request') {
                    return $this->routeGroup($event->signature);
                }
                $scope = str_starts_with($event->signature, '[cli]') ? 'cli' : 'web';
                preg_match('/\b(?:from|into|update)\s+["\x60]?([a-z0-9_]+)/i', $event->signature, $match);
                $table = $match[1] ?? 'other';
                $operation = str_contains($event->signature, 'variant_label') ? ' variants' : '';

                return $scope.' '.$table.$operation.' '.$this->routeGroup((string) $event->context);
            });
            foreach ($groups->sortByDesc(fn ($rows) => $rows->sum('duration_ms'))->take(10) as $name => $rows) {
                $this->line(sprintf('%s %s count=%d total=%.2fs max=%dms first=%s last=%s', $type, $name, $rows->count(),
                    $rows->sum('duration_ms') / 1000, $rows->max('duration_ms'), $rows->min('created_at'), $rows->max('created_at')));
            }
        }

        $sync = DB::table('system_task_runs')->where('command', 'feeds:sync-all')->where('status', 'ok')
            ->where('started_at', '>=', $since)->latest('started_at')->first(['started_at', 'duration_ms', 'meta']);
        if ($sync) {
            $stages = collect(json_decode($sync->meta ?? '{}', true)['stages'] ?? [])->where('stage', 'meilisearch');
            $this->line(sprintf('Sync=%s Total=%.1fs Meili=%.1fs SwapInPages=%d SwapOutPages=%d', $sync->started_at,
                $sync->duration_ms / 1000, $stages->sum('duration_ms') / 1000, $stages->sum('swap_in'), $stages->sum('swap_out')));
        }

        return self::SUCCESS;
    }

    private function meiliReport(int $hours): int
    {
        if (config('scout.driver') !== 'meilisearch') {
            $this->error('Meilisearch is not configured.');

            return self::FAILURE;
        }

        $status = self::SUCCESS;
        try {
            $settings = app(Client::class)->index((new FeedProduct)->searchableAs())->getSettings();
            $this->line('MeiliSettings='.json_encode([
                'pageSize' => max(1, (int) config('feeds.search_limit', 24)),
                'maxTotalHits' => $settings['pagination']['maxTotalHits'] ?? null,
                'searchCutoffMs' => $settings['searchCutoffMs'] ?? null,
                'distinct' => $settings['distinctAttribute'] ?? null,
                'ranking' => $settings['rankingRules'] ?? [],
                'sortable' => $settings['sortableAttributes'] ?? [],
            ]));
        } catch (Throwable) {
            $this->warn('Meilisearch settings unavailable. Check connectivity and settings.get permission.');
            $status = self::FAILURE;
        }

        if (! Schema::hasTable('system_slow_events')) {
            $this->error('Slow request history unavailable.');

            return self::FAILURE;
        }
        $events = DB::table('system_slow_events')->where('type', 'request')
            ->where('created_at', '>=', now()->subHours($hours))
            ->where('context', 'like', '% catalog_ms=%')
            ->select(['created_at', 'duration_ms', 'context', 'signature'])->cursor();
        $top = $depths = [];
        foreach ($events as $event) {
            [$context, $json] = explode(' catalog_ms=', $event->context, 2) + [1 => ''];
            $stages = json_decode($json, true);
            $engine = $stages['meili_engine'] ?? null;
            if (! is_int($engine)) {
                continue;
            }
            $page = $sort = null;
            if (preg_match('/ page=(\d+) sort=(relevance|price_asc|price_desc|discount_desc)$/D', $context, $match)) {
                $page = (int) $match[1];
                $sort = $match[2];
            }
            $depth = match (true) {
                $page === null => 'unknown',
                $page === 1 => '1',
                $page <= 10 => '2-10',
                default => '11+',
            };
            $depths[$depth] ??= ['samples' => 0, 'engineMs' => 0, 'maxMs' => 0];
            $depths[$depth]['samples']++;
            $depths[$depth]['engineMs'] += $engine;
            $depths[$depth]['maxMs'] = max($depths[$depth]['maxMs'], $engine);
            $route = 'other';
            if (preg_match('~^GET /(?:(?:el|ka|ru|en)/)?(?:category/[a-z0-9-]+|product-search)$~D', $event->signature)) {
                $route = $event->signature;
            } elseif (preg_match('~^GET /(?:(?:el|ka|ru|en)/)?(?:brand|category)/~', $event->signature)) {
                $route = $this->routeGroup($event->signature);
            }
            $top[] = ['engineMs' => $engine, 'at' => $event->created_at, 'route' => $route,
                'page' => $page, 'sort' => $sort, 'searchMs' => $stages['meili_search'] ?? null,
                'kernelMs' => $event->duration_ms];
            usort($top, static fn (array $a, array $b): int => $b['engineMs'] <=> $a['engineMs']);
            if (count($top) > 5) {
                array_pop($top);
            }
        }
        $this->line("SlowCatalogByPage hours={$hours} ".json_encode($depths));
        foreach ($top as $row) {
            $this->line('SlowCatalogEngine='.json_encode($row, JSON_UNESCAPED_SLASHES));
        }

        return $status;
    }

    private function slowProductsAtPeak(string $minute): void
    {
        try {
            $start = new DateTimeImmutable($minute, new DateTimeZone('UTC'));
            $events = DB::table('system_slow_events')->where('type', 'request')
                ->where('created_at', '>=', $start)->where('created_at', '<', $start->modify('+1 minute'))
                ->where('signature', 'like', 'GET /%product/%')
                ->get(['signature', 'duration_ms'])
                ->filter(static fn (object $row): bool => (bool) preg_match('~^GET /(?:(?:el|ka|ru|en)/)?product/~', $row->signature));
            $this->line('SlowPDPAtPeak='.json_encode([
                'minute_utc' => $minute, 'samples' => $events->count(), 'max_ms' => $events->max('duration_ms'),
            ]));
        } catch (Throwable) {
            $this->warn('Laravel slow request history unavailable.');
        }
    }

    private function routeGroup(string $path): string
    {
        $path = explode('?', $path, 2)[0];

        return preg_replace('~/(product|category|brand)/.*$~', '/$1/*', $path) ?? 'other';
    }

    private function infrastructure(): void
    {
        $this->line('Cache='.config('cache.default').' Search='.config('scout.driver').' FeedSync='.config('scout.meilisearch.feed_sync'));
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $pool = DB::selectOne('SELECT @@innodb_buffer_pool_size AS bytes');
            $this->line('InnoDBBufferMiB='.round($pool->bytes / 1048576));
        }
        if (config('cache.stores.'.config('cache.default').'.driver') !== 'redis') {
            return;
        }
        try {
            $redis = Redis::connection(config('cache.stores.'.config('cache.default').'.connection', 'cache'));
            $info = $redis->info('memory');
            $stats = $redis->info('stats');
            $memory = $info['Memory'] ?? $info;
            $stats = $stats['Stats'] ?? $stats;
            $this->line(sprintf('RedisMiB=%.1f LimitMiB=%.1f EvictedSinceStart=%s',
                ($memory['used_memory'] ?? 0) / 1048576, ($memory['maxmemory'] ?? 0) / 1048576, $stats['evicted_keys'] ?? '-'));
            $prefix = Cache::getStore()->getPrefix();
            $version = (int) Cache::get('catalog:version', 1);
            $bytes = [];
            foreach (['catalog.categories_map.v2', 'catalog.covers.v1', 'catalog.size_prices.v3', 'catalog.offers.v1'] as $name) {
                $bytes[$name] = (int) $redis->strlen($prefix.$name.'.'.$version);
            }
            $this->line("CatalogVersion={$version} RedisBytes=".json_encode($bytes));
        } catch (Throwable) {
            $this->warn('Redis diagnostics unavailable.');
        }
    }
}
