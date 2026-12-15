<?php

namespace App\Services;

use Carbon\CarbonInterval;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;

class SystemMonitorService
{
    public const TRACKED_COMMANDS = [
        'feeds:sync-all',
        'showcase:sync-trends',
        'site:warm',
        'sitemap:generate',
        'currency:sync-nbg',
        'prices:notify-drops',
        'img-cache:warm',
        'img-cache:prune',
    ];

    public const SLOW_SQL_MS = 800;

    public const SLOW_HTTP_MS = 1500;

    /** @var array<string, array{id: int, started_at: float, audit?: array, error?: string, stages?: list<array>}> */
    private static array $activeCommands = [];

    private static ?bool $tablesReady = null;

    private static bool $recordingSlow = false;

    private static int $slowWritesThisRequest = 0;

    public static function registerHooks(Application $app): void
    {
        // 1. Автотрекинг ночных и служебных команд
        Event::listen(CommandStarting::class, function (CommandStarting $event): void {
            $cmd = (string) ($event->command ?? '');
            if (! in_array($cmd, self::TRACKED_COMMANDS, true)) {
                return;
            }
            if (! self::hasMonitoringTables()) {
                return;
            }

            try {
                $id = DB::table('system_task_runs')->insertGetId([
                    'command' => $cmd,
                    'status' => 'running',
                    'started_at' => now(),
                ]);
                self::$activeCommands[$cmd] = [
                    'id' => (int) $id,
                    'started_at' => microtime(true),
                ];
            } catch (\Throwable) {
            }
        });

        Event::listen(CommandFinished::class, function (CommandFinished $event): void {
            $cmd = (string) ($event->command ?? '');
            if (! isset(self::$activeCommands[$cmd])) {
                return;
            }

            $run = self::$activeCommands[$cmd];
            unset(self::$activeCommands[$cmd]);

            $durationMs = (int) round((microtime(true) - $run['started_at']) * 1000);
            $exitCode = (int) $event->exitCode;
            $ok = $exitCode === 0;
            $meta = null;

            try {
                $svc = app(self::class);
                if ($cmd === 'feeds:sync-all' && $ok && isset($run['audit'])) {
                    $meta = $run['audit'];
                    $meta['drops'] = $svc->computeFeedStats($meta)['drops'];
                } elseif ($cmd === 'showcase:sync-trends' && $ok && Schema::hasTable('showcase_trend_rules')) {
                    $row = DB::table('showcase_trend_rules')
                        ->where('source', 'llm')
                        ->selectRaw('COUNT(*) as cnt, SUM(CASE WHEN matched_count > 0 THEN 1 ELSE 0 END) as matched')
                        ->first();
                    $meta = [
                        'total_rules' => (int) ($row->cnt ?? 0),
                        'matched_rules' => (int) ($row->matched ?? 0),
                    ];
                }

                if (isset($run['stages'])) {
                    $meta['stages'] = $run['stages'];
                }

                DB::table('system_task_runs')
                    ->where('id', $run['id'])
                    ->update([
                        'status' => $ok ? 'ok' : 'failed',
                        'exit_code' => $exitCode,
                        'duration_ms' => $durationMs,
                        'meta' => $meta !== null ? json_encode($meta, JSON_UNESCAPED_UNICODE) : null,
                        'error_summary' => $ok ? null : ($run['error'] ?? "Exit code {$exitCode}"),
                        'finished_at' => now(),
                    ]);

                // Мгновенный Telegram-алерт при падении критической команды, просадке или исчезновении фида
                if (! $ok && in_array($cmd, ['feeds:sync-all', 'showcase:sync-trends', 'site:warm', 'sitemap:generate', 'prices:notify-drops'], true)) {
                    $svc->sendTelegramAlert(
                        "cmd_fail:{$cmd}",
                        "Сбой задачи {$cmd}",
                        "Команда <code>{$cmd}</code> завершилась с кодом <b>{$exitCode}</b> за ".round($durationMs / 1000, 1).'с.'
                            .(isset($run['error']) ? "\n".e($run['error']) : ''),
                        180
                    );
                } elseif ($cmd === 'feeds:sync-all' && ! empty($meta['drops'])) {
                    $lines = [];
                    foreach ($meta['drops'] as $d) {
                        $lines[] = "• <b>{$d['feed']}</b>: {$d['prev']} → {$d['now']} ({$d['delta_pct']}%)";
                    }
                    $svc->sendTelegramAlert(
                        'feed_drop:'.now()->format('Y-m-d'),
                        'Резкая просадка товаров в фидах',
                        "После ночного синка обнаружено падение на 40% и более:\n".implode("\n", $lines),
                        720
                    );
                }
            } catch (\Throwable) {
            }
        });

        // 2. Хук медленных SQL-запросов (>= 800 мс, нулевая нагрузка на быстрые)
        DB::listen(function ($query) use ($app): void {
            if ($query->time < self::SLOW_SQL_MS || self::$recordingSlow || self::$slowWritesThisRequest >= 5) {
                return;
            }
            $sql = (string) $query->sql;
            if (
                str_contains($sql, 'system_slow_events')
                || str_contains($sql, 'system_health_snapshots')
                || str_contains($sql, 'system_task_runs')
                || str_contains($sql, 'migrations')
            ) {
                return;
            }
            $normalized = preg_replace('/\s+/', ' ', trim($sql)) ?? $sql;
            $prefix = $app->runningInConsole() ? '[cli] ' : '[web] ';
            self::recordSlowEvent(
                'sql',
                mb_substr($prefix.$normalized, 0, 250),
                (int) round($query->time),
                $app->runningInConsole()
                    ? implode(' ', array_slice((array) ($_SERVER['argv'] ?? []), 1, 4))
                    : mb_substr((string) request()->fullUrl(), 0, 400)
            );
        });

        // 3. Хук медленных HTTP-запросов (>= 1500 мс)
        if (! $app->runningInConsole()) {
            try {
                $kernel = $app->make(HttpKernel::class);
                if (method_exists($kernel, 'whenRequestLifecycleIsLongerThan')) {
                    $kernel->whenRequestLifecycleIsLongerThan(
                        CarbonInterval::milliseconds(self::SLOW_HTTP_MS),
                        function ($startedAt, $request, $response): void {
                            $ms = (int) round($startedAt->diffInMilliseconds(now()));
                            $path = '/'.ltrim((string) $request->path(), '/');
                            $sig = strtoupper((string) $request->method()).' '.$path;
                            $status = method_exists($response, 'getStatusCode') ? $response->getStatusCode() : 0;
                            self::recordSlowEvent(
                                'request',
                                mb_substr($sig, 0, 250),
                                $ms,
                                "HTTP {$status} | ".mb_substr((string) $request->fullUrl(), 0, 400)
                            );
                        }
                    );
                }
            } catch (\Throwable) {
            }
        }
    }

    public static function recordSlowEvent(string $type, string $signature, int $durationMs, ?string $context = null): void
    {
        if (self::$recordingSlow || ! self::hasMonitoringTables()) {
            return;
        }

        self::$recordingSlow = true;
        self::$slowWritesThisRequest++;
        try {
            $dedupKey = 'sysmon:slow:'.md5($type.'|'.$signature);
            if (! Cache::add($dedupKey, 1, now()->addSeconds(15))) {
                return;
            }

            DB::table('system_slow_events')->insert([
                'type' => $type,
                'signature' => mb_substr($signature, 0, 255),
                'duration_ms' => max(0, $durationMs),
                'context' => $context !== null ? mb_substr($context, 0, 1000) : null,
                'created_at' => now(),
            ]);
        } catch (\Throwable) {
        } finally {
            self::$recordingSlow = false;
        }
    }

    private static function hasMonitoringTables(): bool
    {
        if (self::$tablesReady !== null) {
            return self::$tablesReady;
        }
        try {
            self::$tablesReady = Schema::hasTable('system_task_runs')
                && Schema::hasTable('system_slow_events')
                && Schema::hasTable('system_health_snapshots');
        } catch (\Throwable) {
            self::$tablesReady = false;
        }

        return self::$tablesReady;
    }

    public function currencyStatus(): array
    {
        if (! Schema::hasTable('exchange_rates')) {
            return [];
        }

        $rates = DB::table('exchange_rates')->whereIn('pair', ['EUR_GEL', CurrencyService::PENDING_PAIR])->get()->keyBy('pair');
        $active = $rates->get('EUR_GEL');
        $pending = $rates->get(CurrencyService::PENDING_PAIR);
        $lastFetch = $rates->max('fetched_at');

        return [
            'rate' => $active->rate ?? null, 'date' => $active->rate_date ?? null,
            'next_rate' => $pending->rate ?? null, 'next_date' => $pending->rate_date ?? null,
            'fetched_at' => $lastFetch,
            'stale' => ! $active || ! $lastFetch || $lastFetch < now()->subDay()->toDateTimeString()
                || ($pending && $pending->rate_date <= now('UTC')->toDateString()),
        ];
    }

    /**
     * Сбор всех живых метрик сервера, сайта, очередей, LLM и логов.
     *
     * @return array<string, mixed>
     */
    public function collectLiveMetrics(bool $includeHttpProbe = true): array
    {
        $http = ['status' => null, 'ms' => null, 'cache' => null, 'error' => null];
        if ($includeHttpProbe) {
            $url = rtrim((string) config('app.url', 'https://exereto.com'), '/').'/';
            $t0 = microtime(true);
            try {
                $resp = Http::connectTimeout(3)
                    ->timeout(8)
                    ->withHeaders(['User-Agent' => 'ExeretoMonitor/1.0'])
                    ->get($url);
                $http['status'] = $resp->status();
                $http['ms'] = (int) round((microtime(true) - $t0) * 1000);
                $http['cache'] = $resp->header('X-FastCGI-Cache')
                    ?: $resp->header('X-Cache')
                    ?: $resp->header('CF-Cache-Status')
                    ?: null;
            } catch (\Throwable $e) {
                $http['status'] = 0;
                $http['ms'] = (int) round((microtime(true) - $t0) * 1000);
                $http['error'] = mb_substr($e->getMessage(), 0, 180);
            }
        }

        // Load Average (Linux)
        $load = function_exists('sys_getloadavg') ? (sys_getloadavg() ?: [null, null, null]) : [null, null, null];

        // RAM (/proc/meminfo)
        $ramTotalGb = null;
        $ramUsedGb = null;
        $ramUsedPct = null;
        if (is_readable('/proc/meminfo')) {
            $mem = (string) file_get_contents('/proc/meminfo');
            if (
                preg_match('/MemTotal:\s+(\d+)\s+kB/', $mem, $mt)
                && preg_match('/MemAvailable:\s+(\d+)\s+kB/', $mem, $ma)
            ) {
                $totalKb = (int) $mt[1];
                $availKb = (int) $ma[1];
                if ($totalKb > 0) {
                    $usedKb = max(0, $totalKb - $availKb);
                    $ramTotalGb = round($totalKb / 1048576, 2);
                    $ramUsedGb = round($usedKb / 1048576, 2);
                    $ramUsedPct = round(($usedKb / $totalKb) * 100, 1);
                }
            }
        }

        // Disk /
        $diskPath = DIRECTORY_SEPARATOR === '/' ? '/' : base_path();
        $diskTotal = @disk_total_space($diskPath) ?: 0;
        $diskFree = @disk_free_space($diskPath) ?: 0;
        $diskUsedPct = $diskTotal > 0 ? round((($diskTotal - $diskFree) / $diskTotal) * 100, 1) : null;
        $diskFreeGb = $diskTotal > 0 ? round($diskFree / 1073741824, 1) : null;
        $diskTotalGb = $diskTotal > 0 ? round($diskTotal / 1073741824, 1) : null;

        // /dev/shm (Nginx FastCGI microcache)
        $shmUsedPct = null;
        $shmUsedMb = null;
        $shmTotalMb = null;
        if (DIRECTORY_SEPARATOR === '/' && is_dir('/dev/shm')) {
            $shmTotal = @disk_total_space('/dev/shm') ?: 0;
            $shmFree = @disk_free_space('/dev/shm') ?: 0;
            if ($shmTotal > 0) {
                $shmUsedPct = round((($shmTotal - $shmFree) / $shmTotal) * 100, 1);
                $shmUsedMb = round(($shmTotal - $shmFree) / 1048576, 1);
                $shmTotalMb = round($shmTotal / 1048576, 0);
            }
        }

        // Redis memory & keys
        $redisMb = null;
        $redisKeys = null;
        try {
            $r = Redis::connection('cache');
            $info = $r->info('memory');
            $usedBytes = (int) ($info['used_memory'] ?? ($info['Memory']['used_memory'] ?? 0));
            if ($usedBytes > 0) {
                $redisMb = round($usedBytes / 1048576, 1);
            }
            $redisKeys = (int) $r->dbsize();
        } catch (\Throwable) {
        }

        // Meilisearch health
        $meiliOk = false;
        $meiliMs = null;
        $meiliHost = rtrim((string) (config('scout.meilisearch.host') ?: env('MEILISEARCH_HOST', 'http://127.0.0.1:7700')), '/');
        $mt0 = microtime(true);
        try {
            $mr = Http::connectTimeout(2)->timeout(3)->get($meiliHost.'/health');
            $meiliMs = (int) round((microtime(true) - $mt0) * 1000);
            $meiliOk = $mr->successful() && ($mr->json('status') === 'available');
        } catch (\Throwable) {
            $meiliMs = (int) round((microtime(true) - $mt0) * 1000);
            $meiliOk = false;
        }

        // Queues
        $pendingJobs = Schema::hasTable('jobs') ? (int) DB::table('jobs')->count() : 0;
        $failedJobs = Schema::hasTable('failed_jobs') ? (int) DB::table('failed_jobs')->count() : 0;
        $oldestJobAgeMin = 0;
        if ($pendingJobs > 0 && Schema::hasTable('jobs')) {
            $minCreated = DB::table('jobs')->min('created_at');
            if ($minCreated) {
                $oldestJobAgeMin = (int) max(0, floor((time() - (int) $minCreated) / 60));
            }
        }

        // Slow events (15m & 24h)
        $slow15m = 0;
        $slow24h = 0;
        if (Schema::hasTable('system_slow_events')) {
            $slow15m = (int) DB::table('system_slow_events')->where('created_at', '>=', now()->subMinutes(15))->count();
            $slow24h = (int) DB::table('system_slow_events')->where('created_at', '>=', now()->subDay())->count();
        }

        // Logs (errors 15m / 24h + LLM warnings 24h)
        $logStats = $this->parseLogErrors();

        // LLM & Translations & Trends
        $llm = [
            'gemini_set' => trim((string) config('services.gemini.api_key', '')) !== '',
            'gemini_model' => (string) config('services.gemini.model', 'gemini-3.1-flash-lite'),
            'groq_disabled' => trim((string) config('services.groq.api_key', '')) === '',
            'translations_total' => 0,
            'translations_24h' => 0,
            'translations_7d' => 0,
            'translations_last' => null,
            'trends_total' => 0,
            'trends_matched' => 0,
            'trends_last' => null,
            'warnings_24h' => $logStats['llm_warnings_24h'],
        ];

        if (Schema::hasTable('entity_translations')) {
            $llm['translations_total'] = (int) DB::table('entity_translations')->count();
            $llm['translations_24h'] = (int) DB::table('entity_translations')->where('updated_at', '>=', now()->subDay())->count();
            $llm['translations_7d'] = (int) DB::table('entity_translations')->where('updated_at', '>=', now()->subDays(7))->count();
            $llm['translations_last'] = DB::table('entity_translations')->max('updated_at');
        }
        if (Schema::hasTable('showcase_trend_rules')) {
            $row = DB::table('showcase_trend_rules')
                ->where('source', 'llm')
                ->selectRaw('COUNT(*) as cnt, SUM(CASE WHEN matched_count > 0 THEN 1 ELSE 0 END) as matched, MAX(updated_at) as last_upd')
                ->first();
            $llm['trends_total'] = (int) ($row->cnt ?? 0);
            $llm['trends_matched'] = (int) ($row->matched ?? 0);
            $llm['trends_last'] = $row->last_upd ?? null;
        }

        return [
            'captured_at' => now(),
            'currency' => $this->currencyStatus(),
            'http' => $http,
            'infra' => [
                'load_1m' => $load[0] !== null ? round((float) $load[0], 2) : null,
                'load_5m' => $load[1] !== null ? round((float) $load[1], 2) : null,
                'load_15m' => $load[2] !== null ? round((float) $load[2], 2) : null,
                'ram_used_pct' => $ramUsedPct,
                'ram_used_gb' => $ramUsedGb,
                'ram_total_gb' => $ramTotalGb,
                'disk_used_pct' => $diskUsedPct,
                'disk_free_gb' => $diskFreeGb,
                'disk_total_gb' => $diskTotalGb,
                'shm_used_pct' => $shmUsedPct,
                'shm_used_mb' => $shmUsedMb,
                'shm_total_mb' => $shmTotalMb,
                'redis_mb' => $redisMb,
                'redis_keys' => $redisKeys,
                'meili_ok' => $meiliOk,
                'meili_ms' => $meiliMs,
            ],
            'queues' => [
                'pending' => $pendingJobs,
                'failed' => $failedJobs,
                'oldest_age_min' => $oldestJobAgeMin,
            ],
            'slow' => [
                'last_15m' => $slow15m,
                'last_24h' => $slow24h,
            ],
            'logs' => $logStats,
            'llm' => $llm,
        ];
    }

    /**
     * Записать снимок в system_health_snapshots и подчистить старые записи.
     *
     * @return array<string, mixed>
     */
    public function captureSnapshot(): array
    {
        $m = $this->collectLiveMetrics(true);

        if (Schema::hasTable('system_health_snapshots')) {
            DB::table('system_health_snapshots')->insert([
                'captured_at' => $m['captured_at'],
                'http_status' => $m['http']['status'],
                'http_ms' => $m['http']['ms'],
                'cache_status' => $m['http']['cache'],
                'load_1m' => $m['infra']['load_1m'],
                'ram_used_pct' => $m['infra']['ram_used_pct'],
                'disk_used_pct' => $m['infra']['disk_used_pct'],
                'shm_used_pct' => $m['infra']['shm_used_pct'],
                'redis_mb' => $m['infra']['redis_mb'],
                'meili_ok' => (bool) $m['infra']['meili_ok'],
                'pending_jobs' => $m['queues']['pending'],
                'failed_jobs' => $m['queues']['failed'],
                'errors_15m' => $m['logs']['errors_15m'],
                'slow_events_15m' => $m['slow']['last_15m'],
                'meta' => json_encode([
                    'activity' => ServerActivity::counters(),
                    'http_error' => $m['http']['error'],
                    'meili_ms' => $m['infra']['meili_ms'],
                    'oldest_job_age_min' => $m['queues']['oldest_age_min'],
                ], JSON_UNESCAPED_UNICODE),
            ]);

            // Самоочистка старой телеметрии (раз в ~час)
            if (Cache::add('sysmon:prune_lock', 1, now()->addMinutes(55))) {
                DB::table('system_health_snapshots')->where('captured_at', '<', now()->subDays(14))->delete();
                if (Schema::hasTable('system_slow_events')) {
                    DB::table('system_slow_events')->where('created_at', '<', now()->subDays(14))->delete();
                }
                if (Schema::hasTable('system_task_runs')) {
                    DB::table('system_task_runs')->where('started_at', '<', now()->subDays(60))->delete();
                }
            }
        }

        return $m;
    }

    /**
     * Проверка критических порогов и отправка красных алертов в Telegram (с антиспамом).
     *
     * @param  array<string, mixed>  $m
     * @return string[] Список отправленных алертов
     */
    public function evaluateAlerts(array $m): array
    {
        $sent = [];

        // 1. Доступность сайта
        $status = $m['http']['status'];
        if ($status !== null && $status !== 200) {
            $err = $m['http']['error'] ? "\nОшибка: <code>".e($m['http']['error']).'</code>' : '';
            if ($this->sendTelegramAlert(
                'site_down',
                "Сайт недоступен (HTTP {$status})",
                "Проверка главной страницы вернула статус <b>{$status}</b> за {$m['http']['ms']} мс.{$err}",
                15
            )) {
                $sent[] = 'site_down';
            }
        }

        // 2. Упавшие джобы очередей
        if (($m['queues']['failed'] ?? 0) > 0) {
            if ($this->sendTelegramAlert(
                'failed_jobs',
                "Упавшие задачи в очереди ({$m['queues']['failed']})",
                "В таблице <code>failed_jobs</code> накопилось <b>{$m['queues']['failed']}</b> ошибок. Проверьте переводы и фоновые воркеры.",
                60
            )) {
                $sent[] = 'failed_jobs';
            }
        }

        // 3. Зависшая очередь (воркер Supervisor не разбирает задачи > 20 мин)
        if (($m['queues']['pending'] ?? 0) > 0 && ($m['queues']['oldest_age_min'] ?? 0) >= 20) {
            if ($this->sendTelegramAlert(
                'queue_stuck',
                'Очередь не разбирается',
                "В очереди <b>{$m['queues']['pending']}</b> задач, самая старая ждёт уже <b>{$m['queues']['oldest_age_min']} мин</b>. Проверьте Supervisor (exereto-worker).",
                45
            )) {
                $sent[] = 'queue_stuck';
            }
        }

        // 4. Meilisearch недоступен
        if (($m['infra']['meili_ok'] ?? true) === false) {
            if ($this->sendTelegramAlert(
                'meilisearch_down',
                'Meilisearch не отвечает',
                'Поиск по каталогу не получил ответ <code>available</code> от Meilisearch. Проверьте <code>systemctl status meilisearch</code>.',
                30
            )) {
                $sent[] = 'meilisearch_down';
            }
        }

        // 5. Диск / > 85% или /dev/shm > 80%
        if (($m['infra']['disk_used_pct'] ?? 0) >= 85) {
            if ($this->sendTelegramAlert(
                'disk_high',
                "Заполнен диск VPS ({$m['infra']['disk_used_pct']}%)",
                "На разделе <code>/</code> осталось свободно <b>{$m['infra']['disk_free_gb']} ГБ</b> из {$m['infra']['disk_total_gb']} ГБ.",
                180
            )) {
                $sent[] = 'disk_high';
            }
        }
        if (($m['infra']['shm_used_pct'] ?? 0) >= 80) {
            if ($this->sendTelegramAlert(
                'shm_high',
                "Переполняется /dev/shm ({$m['infra']['shm_used_pct']}%)",
                "FastCGI-кэш в <code>/dev/shm</code> занял <b>{$m['infra']['shm_used_mb']} МБ</b>. При 100% Nginx может отдавать 500.",
                60
            )) {
                $sent[] = 'shm_high';
            }
        }

        // 6. Всплеск ошибок в laravel.log (>= 10 за 15 мин)
        if (($m['logs']['errors_15m'] ?? 0) >= 10) {
            $top = $m['logs']['grouped_24h'][0]['message'] ?? '';
            if ($this->sendTelegramAlert(
                'log_error_spike',
                "Всплеск ошибок в laravel.log ({$m['logs']['errors_15m']} за 15 мин)",
                "Последняя частая ошибка:\n<code>".e(mb_substr($top, 0, 220)).'</code>',
                60
            )) {
                $sent[] = 'log_error_spike';
            }
        }

        // 7. Отсутствует GEMINI_API_KEY
        if (($m['llm']['gemini_set'] ?? true) === false) {
            if ($this->sendTelegramAlert(
                'gemini_key_missing',
                'Отсутствует GEMINI_API_KEY',
                'В конфигурации не задан ключ Gemini API — ночные переводы и граундинг трендов не смогут работать.',
                360
            )) {
                $sent[] = 'gemini_key_missing';
            }
        }

        if (($m['currency']['stale'] ?? false) && $this->sendTelegramAlert(
            'currency_stale', 'Проверьте курс EUR/GEL',
            'Нет действующего курса, пропущена активация или NBG не обновлялся более 24 часов.', 360
        )) {
            $sent[] = 'currency_stale';
        }

        return $sent;
    }

    /**
     * Живая проверка LLM Gemini (как в llm:health).
     *
     * @return array{ok: bool, ms: int, model: string, sample: string, error: ?string}
     */
    public function probeLlmLive(): array
    {
        $t0 = microtime(true);
        try {
            $groq = app(GroqAiService::class);
            $res = $groq->translateEntitiesBatch(['Δερμάτινα αθλητικά παπούτσια'], 'title_prefix');
            $ms = (int) round((microtime(true) - $t0) * 1000);

            $usedModel = (string) config('services.gemini.model', 'unknown');
            try {
                $ref = new \ReflectionProperty($groq, 'lastModel');
                $ref->setAccessible(true);
                $usedModel = (string) ($ref->getValue($groq) ?: $usedModel);
            } catch (\Throwable) {
            }

            if (is_array($res) && ! empty($res[0]['en']) && ! empty($res[0]['ru']) && ! empty($res[0]['ka'])) {
                return [
                    'ok' => true,
                    'ms' => $ms,
                    'model' => $usedModel,
                    'sample' => "{$res[0]['en']} / {$res[0]['ru']} / {$res[0]['ka']}",
                    'error' => null,
                ];
            }

            return [
                'ok' => false,
                'ms' => $ms,
                'model' => $usedModel,
                'sample' => '',
                'error' => 'Пустой или некорректный JSON-ответ от модели',
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'ms' => (int) round((microtime(true) - $t0) * 1000),
                'model' => (string) config('services.gemini.model', 'unknown'),
                'sample' => '',
                'error' => mb_substr($e->getMessage(), 0, 180),
            ];
        }
    }

    public static function recordCommandFailure(string $command, string $reason): void
    {
        if (isset(self::$activeCommands[$command])) {
            self::$activeCommands[$command]['error'] = $reason;
        }
    }

    /** Server counters cover all processes during a stage. Only the PHP peak belongs to the importer. */
    public static function measureFeedStage(string $stage, callable $work, ?string $feed = null): mixed
    {
        if (! isset(self::$activeCommands['feeds:sync-all'])) {
            return $work();
        }

        $before = ServerActivity::counters();
        $startedAt = now('UTC')->toDateTimeString();
        $start = hrtime(true);
        memory_reset_peak_usage();
        try {
            return $work();
        } finally {
            $duration = (int) round((hrtime(true) - $start) / 1e6);
            $peak = memory_get_peak_usage(true);
            $delta = ServerActivity::differences($before, ServerActivity::counters());
            self::$activeCommands['feeds:sync-all']['stages'][] = [
                'stage' => $stage, 'feed' => $feed, 'started_at' => $startedAt,
                'duration_ms' => $duration, 'php_peak_mib' => round($peak / 1048576, 1),
                'reads' => isset($delta['uptime']) ? ($delta['innodb_buffer_pool_reads'] ?? null) : null,
                'swap_in' => $delta['pswpin'] ?? null, 'swap_out' => $delta['pswpout'] ?? null,
            ];
        }
    }

    /** Reuse the aggregate already calculated by feeds:audit inside feeds:sync-all. */
    public static function recordFeedAudit(iterable $rows): void
    {
        if (! isset(self::$activeCommands['feeds:sync-all'])) {
            return;
        }
        $counts = [];
        $missing = [];
        foreach ($rows as $row) {
            if ($row->available > 0) {
                $counts[$row->feed] = (int) $row->available;
                $missing[$row->feed] = (int) $row->no_img;
            }
        }
        self::$activeCommands['feeds:sync-all']['audit'] = [
            'feeds' => $counts, 'no_img' => $missing, 'total_active' => array_sum($counts),
        ];
    }

    /** The in-progress audit has not yet been saved when CommandFinished runs. */
    public function computeFeedStats(?array $audit = null): array
    {
        $snapshots = [];
        if (Schema::hasTable('system_task_runs')) {
            $runs = DB::table('system_task_runs')->where('command', 'feeds:sync-all')
                ->where('status', 'ok')->whereNotNull('meta')->orderByDesc('id')
                ->limit(2)->get(['id', 'meta', 'finished_at']);
            foreach ($runs as $run) {
                $meta = json_decode($run->meta, true);
                if (is_array($meta['feeds'] ?? null)) {
                    $snapshots[] = ['run_id' => $run->id, 'captured_at' => $run->finished_at] + $meta;
                }
            }
        }
        if ($audit !== null) {
            array_unshift($snapshots, $audit);
        }

        $counts = $snapshots[0]['feeds'] ?? [];
        $previous = $snapshots[1]['feeds'] ?? [];
        $all = $counts + array_fill_keys(array_keys($previous), 0);
        arsort($all);
        $feeds = [];
        $drops = [];
        foreach ($all as $name => $count) {
            $prev = $previous[$name] ?? null;
            $delta = $prev > 0 ? round(100 * ($count - $prev) / $prev, 1) : null;
            $feeds[] = [
                'feed' => $name, 'count' => $count, 'prev' => $prev, 'delta_pct' => $delta,
                'no_img' => $snapshots[0]['no_img'][$name] ?? null,
            ];
            if ($prev > 0 && ($count === 0 || ($prev >= 50 && $count * 100 <= $prev * 60))) {
                $drops[] = ['feed' => $name, 'prev' => $prev, 'now' => $count, 'delta_pct' => $delta];
            }
        }

        return [
            'run_id' => $snapshots[0]['run_id'] ?? null,
            'captured_at' => $snapshots[0]['captured_at'] ?? null,
            'total_active' => array_sum($counts), 'feeds' => $feeds, 'counts_map' => $counts, 'drops' => $drops,
        ];
    }

    /**
     * Парсинг хвоста storage/logs/laravel.log (макс. 512 КБ, нулевой риск OOM).
     *
     * @return array{errors_15m: int, errors_24h: int, llm_warnings_24h: int, grouped_24h: array<int, array{level: string, message: string, count: int, last_at: string}>}
     */
    public function parseLogErrors(): array
    {
        $logPath = storage_path('logs/laravel.log');
        if (! is_file($logPath) || ! is_readable($logPath)) {
            return ['errors_15m' => 0, 'errors_24h' => 0, 'llm_warnings_24h' => 0, 'grouped_24h' => []];
        }

        $maxBytes = 524288; // 512 KB
        $size = (int) (@filesize($logPath) ?: 0);
        $fh = @fopen($logPath, 'rb');
        if (! $fh) {
            return ['errors_15m' => 0, 'errors_24h' => 0, 'llm_warnings_24h' => 0, 'grouped_24h' => []];
        }
        if ($size > $maxBytes) {
            fseek($fh, $size - $maxBytes);
        }
        $chunk = (string) fread($fh, $maxBytes);
        fclose($fh);

        $cutoff24h = now()->subDay()->timestamp;
        $cutoff15m = now()->subMinutes(15)->timestamp;

        $errors15m = 0;
        $errors24h = 0;
        $llmWarnings24h = 0;
        $grouped = [];

        foreach (preg_split('/\r\n|\r|\n/', $chunk) ?: [] as $line) {
            if (! preg_match('/^\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\]\s+[a-zA-Z0-9_-]+\.(ERROR|CRITICAL|ALERT|EMERGENCY|WARNING):\s+(.*)$/', $line, $m)) {
                continue;
            }
            $ts = strtotime($m[1]);
            if ($ts === false || $ts < $cutoff24h) {
                continue;
            }

            $level = $m[2];
            $msg = trim($m[3]);

            if ($level === 'WARNING') {
                if (preg_match('/gemini|groq|TranslateFeedEntitiesJob|HomeTrendSync/i', $msg)) {
                    $llmWarnings24h++;
                }

                continue;
            }

            $errors24h++;
            if ($ts >= $cutoff15m) {
                $errors15m++;
            }

            // Группировка дублей (убираем JSON-хвост контекста)
            $clean = preg_replace('/\s*\{.*$/u', '', $msg) ?? $msg;
            $clean = mb_substr(trim($clean), 0, 180);
            $key = md5($level.'|'.$clean);

            if (! isset($grouped[$key])) {
                $grouped[$key] = [
                    'level' => $level,
                    'message' => $clean,
                    'count' => 1,
                    'last_at' => $m[1],
                ];
            } else {
                $grouped[$key]['count']++;
                $grouped[$key]['last_at'] = $m[1];
            }
        }

        usort($grouped, static fn (array $a, array $b): int => [$b['count'], $b['last_at']] <=> [$a['count'], $a['last_at']]);

        return [
            'errors_15m' => $errors15m,
            'errors_24h' => $errors24h,
            'llm_warnings_24h' => $llmWarnings24h,
            'grouped_24h' => array_slice(array_values($grouped), 0, 12),
        ];
    }

    /** @return array{lines: list<string>, warning: ?string, failed: bool} */
    private function digestTasks(?int $snapshotRunId): array
    {
        $now = now('UTC');
        $runs = Schema::hasTable('system_task_runs')
            ? DB::table('system_task_runs')
                ->where('started_at', '>=', $now->copy()->startOfDay())
                ->orderByDesc('id')
                ->get(['id', 'command', 'status', 'duration_ms', 'started_at', 'finished_at'])
                ->unique('command')->keyBy('command')
            : collect();

        $import = $runs->get('feeds:sync-all');
        $warning = match ($import?->status) {
            'ok' => $snapshotRunId === $import->id && $import->finished_at !== null
                ? null : 'Импорт завершён без нового снимка каталога.',
            'running' => 'Импорт ещё выполняется.',
            'failed' => 'Импорт завершился с ошибкой.',
            default => 'Сегодня запуск импорта не зарегистрирован.',
        };
        $lines = [];
        $failed = false;
        foreach ($runs as $r) {
            if (in_array($r->command, ['sitemap:generate', 'prices:notify-drops'], true)
                && ($import?->status !== 'ok' || ! $import->finished_at || $r->started_at < $import->finished_at)) {
                continue;
            }
            $icon = match ($r->status) {
                'ok' => '✅', 'failed' => '❌', default => '⏳',
            };
            $failed = $failed || $r->status === 'failed';
            $duration = $r->duration_ms === null ? '—' : ($r->duration_ms >= 60000
                ? round($r->duration_ms / 60000, 1).' мин' : round($r->duration_ms / 1000, 1).' с');
            $lines[] = "{$icon} <code>".e($r->command)."</code> ({$duration})";
        }

        return ['lines' => $lines, 'warning' => $warning, 'failed' => $failed];
    }

    /**
     * Формирование компактного утреннего дайджеста в Telegram.
     */
    public function buildDailyDigestHtml(bool $withLiveLlm = true): string
    {
        $m = $this->collectLiveMetrics(true);
        $llmProbe = $withLiveLlm ? $this->probeLlmLive() : null;
        $feedStats = $this->computeFeedStats();
        $tasks = $this->digestTasks($feedStats['run_id']);

        // Статистика 24ч по снимкам
        $avgMs = $m['http']['ms'] ?? 0;
        $p95Ms = $m['http']['ms'] ?? 0;
        $downtimeChecks = 0;
        $totalChecks = 0;
        $activity = [];
        if (Schema::hasTable('system_health_snapshots')) {
            $snaps = DB::table('system_health_snapshots')
                ->where('captured_at', '>=', now()->subDay())
                ->orderBy('captured_at')
                ->get(['captured_at', 'http_status', 'http_ms', 'ram_used_pct', 'meta']);
            $activity = ServerActivity::summarize($snaps);
            $totalChecks = $snaps->count();
            $times = [];
            foreach ($snaps as $s) {
                if ($s->http_status !== null && (int) $s->http_status !== 200) {
                    $downtimeChecks++;
                }
                if ($s->http_ms !== null) {
                    $times[] = (int) $s->http_ms;
                }
            }
            if ($times !== []) {
                sort($times);
                $avgMs = (int) round(array_sum($times) / count($times));
                $p95Ms = $times[(int) min(count($times) - 1, floor(count($times) * 0.95))];
            }
        }

        $hasProblems = $tasks['failed'] || $tasks['warning'] !== null
            || ($m['currency']['stale'] ?? true)
            || ! empty($feedStats['drops'])
            || ($m['queues']['failed'] > 0)
            || ! $m['infra']['meili_ok']
            || ($m['http']['status'] !== 200)
            || ($llmProbe !== null && ! $llmProbe['ok'])
            || ($downtimeChecks > 0);

        $headerEmoji = $hasProblems ? '🟡' : '🟢';
        $dateStr = now()->timezone('Asia/Tbilisi')->format('d.m.Y H:i');

        $lines = [];
        $lines[] = "{$headerEmoji} <b>Exereto — Утренняя сводка ({$dateStr})</b>";
        $lines[] = '';
        $lines[] = '<b>🌐 Сайт (24ч):</b> HTTP '.($m['http']['status'] ?? '—')
            ." | avg {$avgMs} мс | p95 {$p95Ms} мс"
            .($downtimeChecks > 0 ? " | ⚠️ сбоев: {$downtimeChecks}/{$totalChecks}" : ' | сбоев: 0');

        if ($llmProbe !== null) {
            $llmIcon = $llmProbe['ok'] ? '✅' : '❌';
            $lines[] = "<b>🤖 LLM Gemini:</b> {$llmIcon} {$llmProbe['model']} ({$llmProbe['ms']} мс) | переведено 24ч: <b>{$m['llm']['translations_24h']}</b> | warn: {$m['llm']['warnings_24h']}";
        } else {
            $lines[] = "<b>🤖 LLM:</b> {$m['llm']['gemini_model']} | переведено 24ч: <b>{$m['llm']['translations_24h']}</b> | warn: {$m['llm']['warnings_24h']}";
        }

        $lines[] = "<b>⚙️ Очереди:</b> pending {$m['queues']['pending']} | failed <b>{$m['queues']['failed']}</b> | Meilisearch: ".($m['infra']['meili_ok'] ? 'OK' : '❌ DOWN');
        $lines[] = '<b>EUR/GEL:</b> '.($m['currency']['rate'] ?? '—').' с '.($m['currency']['date'] ?? '—')
            .(($m['currency']['stale'] ?? true) ? ' ⚠️ Проверьте обновление' : '');
        if ($tasks['warning'] !== null) {
            $lines[] = '⚠️ '.$tasks['warning'];
        }
        $lines[] = '<b>📦 Каталог:</b> '.($feedStats['captured_at'] === null
            ? 'нет сохранённого снимка'
            : number_format($feedStats['total_active'], 0, '.', ' ').' активных товаров ('.count($feedStats['counts_map']).' фидов)'
                .' · '.($tasks['warning'] !== null ? 'прошлый снимок ' : 'снимок ').$feedStats['captured_at'].' UTC');

        if (! empty($feedStats['drops'])) {
            foreach ($feedStats['drops'] as $d) {
                $lines[] = "   ⚠️ Просадка <b>{$d['feed']}</b>: {$d['prev']} → {$d['now']} ({$d['delta_pct']}%)";
            }
        }

        $lines[] = '<b>🖥 VPS:</b> Load '.($m['infra']['load_1m'] ?? '—')
            .' | RAM '.($m['infra']['ram_used_pct'] ?? '—').'%'
            .' | Disk '.($m['infra']['disk_used_pct'] ?? '—').'%'
            .' | /dev/shm '.($m['infra']['shm_used_pct'] ?? '—').'%'
            .' | Redis '.($m['infra']['redis_mb'] ?? '—').' МБ';

        if (isset($activity['peak_read_rate'])) {
            $hitRate = isset($activity['hit_pct']) ? $activity['hit_pct'].'%' : 'н/д';
            $lines[] = "<b>InnoDB (24ч):</b> кеш {$hitRate} | пик чтений {$activity['peak_read_rate']}/с в {$activity['peak_time']} UTC";
        }
        if (isset($activity['swap_in'], $activity['swap_out'])) {
            $lines[] = '<b>SWAP (24ч):</b> прочитано '.number_format($activity['swap_in'], 0, '.', ' ')
                .' | записано '.number_format($activity['swap_out'], 0, '.', ' ').' стр.';
        }

        $lines[] = "<b>🔎 Логи и тормоза (24ч):</b> ошибок {$m['logs']['errors_24h']} | медленных запросов/SQL: {$m['slow']['last_24h']}";

        if ($tasks['lines'] !== []) {
            $lines[] = '';
            $lines[] = '<b>🌙 Ночные задачи (с 00:00 UTC):</b>';
            foreach ($tasks['lines'] as $tl) {
                $lines[] = $tl;
            }
        }

        $dashUrl = rtrim((string) config('app.url', 'https://exereto.com'), '/').'/admin/system-command-center';
        $lines[] = '';
        $lines[] = "<a href=\"{$dashUrl}\">Открыть Командный пункт →</a>";

        return implode("\n", $lines);
    }

    public function sendTelegramAlert(string $dedupKey, string $title, string $body, int $cooldownMinutes = 60): bool
    {
        $lockKey = 'sysmon:alert:'.md5($dedupKey);
        if (! Cache::add($lockKey, now()->toIso8601String(), now()->addMinutes($cooldownMinutes))) {
            return false;
        }

        $dashUrl = rtrim((string) config('app.url', 'https://exereto.com'), '/').'/admin/system-command-center';
        $msg = '🚨 <b>Exereto Alert: '.e($title)."</b>\n\n{$body}\n\n<a href=\"{$dashUrl}\">Открыть Командный пункт →</a>";

        $res = $this->sendTelegramRaw($msg);
        if (! $res['ok']) {
            Cache::forget($lockKey);

            return false;
        }

        return true;
    }

    /**
     * @return array{ok: bool, error: ?string}
     */
    public function sendTelegramRaw(string $htmlMessage): array
    {
        $token = trim((string) config('services.telegram.bot_token', ''));
        $chatId = trim((string) config('services.telegram.admin_chat_id', ''));

        if ($token === '' || $chatId === '') {
            return ['ok' => false, 'error' => 'Не задан TELEGRAM_BOT_TOKEN или TELEGRAM_ADMIN_CHAT_ID в .env'];
        }

        try {
            $res = Http::connectTimeout(4)
                ->timeout(10)
                ->post("https://api.telegram.org/bot{$token}/sendMessage", [
                    'chat_id' => $chatId,
                    'text' => $htmlMessage,
                    'parse_mode' => 'HTML',
                    'disable_web_page_preview' => true,
                ]);

            if ($res->successful() && (bool) $res->json('ok', false)) {
                return ['ok' => true, 'error' => null];
            }

            return ['ok' => false, 'error' => 'HTTP '.$res->status().': '.mb_substr($res->body(), 0, 180)];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => mb_substr($e->getMessage(), 0, 180)];
        }
    }

    /**
     * Все 6 блоков данных для страницы Filament "Командный пункт".
     *
     * @return array<string, mixed>
     */
    public function getDashboardData(): array
    {
        $live = $this->collectLiveMetrics(false);

        // Последний снимок HTTP-пробы
        $latestSnap = null;
        $snapshots24h = [];
        $activity = [];
        $httpStats24h = ['avg_ms' => null, 'p95_ms' => null, 'max_ms' => null, 'downtime' => 0, 'total' => 0];

        if (Schema::hasTable('system_health_snapshots')) {
            $rows = DB::table('system_health_snapshots')
                ->where('captured_at', '>=', now()->subDay())
                ->orderBy('captured_at')
                ->get();

            $activity = ServerActivity::summarize($rows);
            $times = [];
            foreach ($rows as $row) {
                $latestSnap = $row;
                $httpStats24h['total']++;
                if ($row->http_status !== null && (int) $row->http_status !== 200) {
                    $httpStats24h['downtime']++;
                }
                if ($row->http_ms !== null) {
                    $times[] = (int) $row->http_ms;
                }
                $snapshots24h[] = [
                    'time' => substr((string) $row->captured_at, 11, 5),
                    'http_status' => $row->http_status,
                    'http_ms' => (int) ($row->http_ms ?? 0),
                    'load_1m' => (float) ($row->load_1m ?? 0),
                    'errors_15m' => (int) ($row->errors_15m ?? 0),
                    'slow_15m' => (int) ($row->slow_events_15m ?? 0),
                ];
            }
            if ($times !== []) {
                sort($times);
                $httpStats24h['avg_ms'] = (int) round(array_sum($times) / count($times));
                $httpStats24h['p95_ms'] = $times[(int) min(count($times) - 1, floor(count($times) * 0.95))];
                $httpStats24h['max_ms'] = end($times);
            }
        }

        // Последние запуски каждой отслеживаемой команды + история 12 последних
        $latestTasks = [];
        $recentTasks = [];
        if (Schema::hasTable('system_task_runs')) {
            $recentIds = DB::table('system_task_runs')->orderByDesc('id')->limit(12)->pluck('id');
            $latestIds = DB::table('system_task_runs')->selectRaw('MAX(id)')->groupBy('command');
            $allRecent = DB::table('system_task_runs')->whereIn('id', $latestIds)
                ->orWhereIn('id', $recentIds)->orderByDesc('id')->get();

            foreach ($allRecent as $r) {
                $item = [
                    'id' => (int) $r->id,
                    'command' => (string) $r->command,
                    'status' => (string) $r->status,
                    'exit_code' => $r->exit_code,
                    'duration_s' => $r->duration_ms !== null ? round($r->duration_ms / 1000, 2) : null,
                    'started_at' => (string) $r->started_at,
                    'finished_at' => $r->finished_at ? (string) $r->finished_at : null,
                    'error_summary' => $r->error_summary,
                ];
                if (! isset($latestTasks[$item['command']])) {
                    if ($item['command'] === 'feeds:sync-all') {
                        $item['stages'] = json_decode((string) $r->meta, true)['stages'] ?? [];
                    }
                    $latestTasks[$item['command']] = $item;
                }
                if (count($recentTasks) < 12) {
                    $recentTasks[] = $item;
                }
            }
        }

        // Топ медленных запросов и SQL за 24ч
        $topSlowRequests = [];
        $topSlowSql = [];
        if (Schema::hasTable('system_slow_events')) {
            $topSlowRequests = DB::table('system_slow_events')
                ->where('type', 'request')
                ->where('created_at', '>=', now()->subDay())
                ->selectRaw('signature, COUNT(*) as hits, MAX(duration_ms) as max_ms, ROUND(AVG(duration_ms)) as avg_ms, MAX(created_at) as last_at')
                ->groupBy('signature')
                ->orderByDesc('max_ms')
                ->limit(10)
                ->get()
                ->map(fn ($r) => (array) $r)
                ->all();

            $topSlowSql = DB::table('system_slow_events')
                ->where('type', 'sql')
                ->where('created_at', '>=', now()->subDay())
                ->selectRaw('signature, COUNT(*) as hits, MAX(duration_ms) as max_ms, ROUND(AVG(duration_ms)) as avg_ms, MAX(created_at) as last_at')
                ->groupBy('signature')
                ->orderByDesc('max_ms')
                ->limit(10)
                ->get()
                ->map(fn ($r) => (array) $r)
                ->all();
        }

        return [
            'live' => $live,
            'latest_snap' => $latestSnap ? (array) $latestSnap : null,
            'http_stats_24h' => $httpStats24h,
            'activity' => $activity,
            'snapshots_24h' => array_slice($snapshots24h, -48), // последние 48 точек (~4 ч при шаге 5 мин)
            'latest_tasks' => $latestTasks,
            'recent_tasks' => $recentTasks,
            'feed_stats' => $this->computeFeedStats(),
            'top_slow_requests' => $topSlowRequests,
            'top_slow_sql' => $topSlowSql,
            'telegram_configured' => trim((string) config('services.telegram.bot_token', '')) !== ''
                && trim((string) config('services.telegram.admin_chat_id', '')) !== '',
        ];
    }
}
