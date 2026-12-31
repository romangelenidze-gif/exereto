<?php

namespace App\Services;

use App\Services\Monitoring\DailyDigest;
use App\Services\Monitoring\HealthHistory;
use App\Services\Monitoring\InfrastructureMetrics;
use App\Services\Monitoring\LogStatistics;
use App\Services\Monitoring\TelegramNotifier;
use Carbon\CarbonInterval;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Events\Terminating;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\PreparingResponse;
use Illuminate\Routing\Events\ResponsePrepared;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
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
        'deals:prepare',
        'deals:publish',
        'deals:facebook-check',
        'deals:facebook-publish',
        'img-cache:warm',
        'img-cache:prune',
    ];

    public const SLOW_SQL_MS = 800;

    public const SLOW_HTTP_MS = 1500;

    private const HOMEPAGE_ALERT_MS = 5000;

    /** @var array<string, array{id: int, started_at: float, audit?: array, error?: string, stages?: list<array>, import_timings?: array}> */
    private static array $activeCommands = [];

    private static ?bool $tablesReady = null;

    private static bool $recordingSlow = false;

    private static int $slowWritesThisRequest = 0;

    public function __construct(
        private readonly DailyDigest $digest,
        private readonly InfrastructureMetrics $infrastructure,
        private readonly LogStatistics $logs,
        private readonly TelegramNotifier $telegram,
    ) {}

    public static function registerHooks(Application $app): void
    {
        Event::listen(RouteMatched::class, static function (RouteMatched $event): void {
            if ($event->route->named('feed-product.show', '*.feed-product.show', 'feed-category.show', '*.feed-category.show',
                'brand.show', '*.brand.show', 'product-search', '*.product-search', 'trending', '*.trending')) {
                $event->request->attributes->set('storefront_matched', hrtime(true));
            }
        });
        Event::listen(PreparingResponse::class, static function (PreparingResponse $event): void {
            $attributes = $event->request->attributes;
            if ($attributes->has('storefront_web') && $attributes->has('catalog_ms') && ! $attributes->has('product_stage_ms') && ! $attributes->has('catalog_render_start')) {
                $attributes->set('catalog_render_start', hrtime(true));
            }
        });
        Event::listen(ResponsePrepared::class, static function (ResponsePrepared $event): void {
            $attributes = $event->request->attributes;
            if ($attributes->has('product_controller_end') && ! $attributes->has('product_render_end')) {
                $attributes->set('product_render_end', hrtime(true));
            } elseif ($attributes->has('catalog_render_start') && ! $attributes->has('catalog_render_end')) {
                $attributes->set('catalog_render_end', hrtime(true));
            }
        });
        Event::listen(RequestHandled::class, static function (RequestHandled $event): void {
            if ($event->request->attributes->has('product_render_end')) {
                $event->request->attributes->set('product_handled', hrtime(true));
            }
        });
        Event::listen(Terminating::class, static function () use ($app): void {
            if ($app->bound('request') && $app['request']->attributes->has('product_handled')) {
                $app['request']->attributes->set('product_sent', hrtime(true));
            }
        });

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
                } elseif ($cmd === 'showcase:sync-trends' && $ok) {
                    $trends = LlmStatistics::trends();
                    if ($trends !== null) {
                        $meta = ['total_rules' => $trends['total'], 'matched_rules' => $trends['matched']];
                    }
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
            $normalized = DiagnosticPrivacy::sql($sql);
            $prefix = $app->runningInConsole() ? '[cli] ' : '[web] ';
            self::recordSlowEvent(
                'sql',
                mb_substr($prefix.$normalized, 0, 250),
                (int) round($query->time),
                $app->runningInConsole()
                    ? DiagnosticPrivacy::commandName($_SERVER['argv'] ?? [])
                    : DiagnosticPrivacy::requestPath(request())
            );
        });

        // 3. Хук медленных HTTP-запросов (>= 1500 мс)
        if (! $app->runningInConsole()) {
            try {
                $kernel = $app->make(HttpKernel::class);
                if (method_exists($kernel, 'whenRequestLifecycleIsLongerThan')) {
                    $kernel->whenRequestLifecycleIsLongerThan(
                        $app['request']->headers->has('X-Exereto-Probe') ? 0 : CarbonInterval::milliseconds(self::SLOW_HTTP_MS),
                        function ($startedAt, $request, $response): void {
                            $ms = (int) round($startedAt->diffInMilliseconds(now()));
                            $status = method_exists($response, 'getStatusCode') ? $response->getStatusCode() : 0;
                            self::recordSlowRequest($request, $status, $ms, $startedAt);
                        }
                    );
                }
            } catch (\Throwable) {
            }
        }
    }

    public static function recordSlowRequest(Request $request, int $status, int $durationMs, ?\DateTimeInterface $kernelStartedAt = null): void
    {
        $path = DiagnosticPrivacy::requestPath($request);
        $context = "HTTP {$status}";
        $stages = $request->attributes->get('product_stage_ms');
        if (is_array($stages)) {
            $marks = $request->attributes;
            if ($marks->has('product_sent')) {
                $last = $marks->get('product_controller_end');
                foreach ([
                    'render' => $marks->get('product_render_end'),
                    'middleware_out' => $marks->get('product_handled'),
                    'send' => $marks->get('product_sent'),
                    'termination' => hrtime(true),
                ] as $stage => $end) {
                    $stages[$stage] = (int) round(($end - $last) / 1e6);
                    $last = $end;
                }
                if ($marks->has('storefront_web') && $marks->has('product_controller_start')) {
                    $stages['web_middleware'] = (int) round(($marks->get('storefront_web') - $marks->get('storefront_matched')) / 1e6);
                    $stages['dispatch'] = (int) round(($marks->get('product_controller_start') - $marks->get('storefront_web')) / 1e6);
                    $stages['bootstrap_route'] = max(0, $durationMs - array_sum($stages));
                } else {
                    $stages['before_controller'] = max(0, $durationMs - array_sum($stages));
                }
                if ($marks->has('product_related_end') && $marks->has('header_render_ns')) {
                    $stages['render_header'] = (int) round($marks->get('header_render_ns') / 1e6);
                    $stages['render_related'] = (int) round(($marks->get('product_related_end') - $marks->get('product_related_start')) / 1e6);
                    $stages['render_product'] = (int) round(($marks->get('product_related_start') - $marks->get('product_controller_end')) / 1e6);
                    $stages['render_layout'] = max(0, $stages['render'] - $stages['render_product'] - $stages['render_related'] - $stages['render_header']);
                }
            } else {
                $stages['outside_controller'] = max(0, $durationMs - array_sum($stages));
            }
            $profile = 'pdp';
        } elseif ($request->attributes->has('catalog_ms')) {
            $profile = 'catalog';
            $marks = $request->attributes;
            if ($marks->has('catalog_pagination')) {
                [$page, $sort] = $marks->get('catalog_pagination');
                $context .= " page={$page} sort={$sort}";
            }
            $stages = $marks->get('catalog_ms');
            if ($marks->has('catalog_render_end')) {
                $end = hrtime(true);
                $stages['bootstrap_route'] = max(0, $durationMs - (int) round(($end - $marks->get('storefront_matched')) / 1e6));
                $stages['web_middleware'] = (int) round(($marks->get('storefront_web') - $marks->get('storefront_matched')) / 1e6);
                $stages['action'] = (int) round(($marks->get('catalog_render_start') - $marks->get('storefront_web')) / 1e6);
                $stages['render'] = (int) round(($marks->get('catalog_render_end') - $marks->get('catalog_render_start')) / 1e6);
                $stages['after_render'] = (int) round(($end - $marks->get('catalog_render_end')) / 1e6);
            }
        }
        if (isset($profile)) {
            $requestTime = $request->server('REQUEST_TIME_FLOAT');
            if ($kernelStartedAt !== null && is_numeric($requestTime)) {
                $elapsed = (float) $kernelStartedAt->format('U.u') - (float) $requestTime;
                $stages['pre_kernel'] = max(0, (int) round($elapsed * 1000));
            }
            $probe = $request->headers->get('X-Exereto-Probe', '');
            if (preg_match('/^[a-f0-9]{32}$/D', $probe)) {
                try {
                    if (Cache::pull($profile.':pending:'.$probe) === $request->getPathInfo()) {
                        $stages['kernel_total'] = $durationMs;
                        Cache::put($profile.':result:'.$probe, $stages, 60);

                        return;
                    }
                } catch (\Throwable) {
                    // A missing probe result is reported by the benchmark client.
                }
            }
            $context .= ' '.$profile.'_ms='.json_encode($stages);
        }
        if ($durationMs >= self::SLOW_HTTP_MS) {
            self::recordSlowEvent('request', $request->method().' '.$path, $durationMs, $context);
        }
    }

    private static function recordSlowEvent(string $type, string $signature, int $durationMs, ?string $context = null): void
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
            'stale' => ! $active || ! $lastFetch || $lastFetch < now()->subHours(30)->toDateTimeString()
                || ($pending && $pending->rate_date <= now('UTC')->subHours(6)->toDateString()),
        ];
    }

    /**
     * Сбор всех живых метрик сервера, сайта, очередей, LLM и логов.
     *
     * @return array<string, mixed>
     */
    public function collectLiveMetrics(bool $includeHttpProbe = true): array
    {
        $metrics = $this->collectHealthMetrics($this->infrastructure->homepage($includeHttpProbe));
        $translations = LlmStatistics::translations();
        $trends = LlmStatistics::trends();
        $metrics['llm'] += [
            'translations_total' => $translations['total'] ?? 0,
            'translations_24h' => $translations['last_24h'] ?? 0,
            'translations_7d' => $translations['last_7d'] ?? 0,
            'translations_last' => $translations['last_at'] ?? null,
            'trends_total' => $trends['total'] ?? 0,
            'trends_matched' => $trends['matched'] ?? 0,
            'trends_last' => $trends['last_at'] ?? null,
        ];

        return $metrics;
    }

    /** @param  array{status: ?int, ms: ?int, cache: ?string, error: ?string}  $http */
    private function collectHealthMetrics(array $http): array
    {
        $infra = $this->infrastructure->collect();
        $queues = $this->infrastructure->queues();
        $slow = $this->slowEventCounts();
        $logStats = $this->parseLogErrors();

        $llm = [
            'gemini_set' => trim((string) config('services.gemini.api_key', '')) !== '',
            'gemini_model' => (string) config('services.gemini.model', 'gemini-3.1-flash-lite'),
            'groq_disabled' => trim((string) config('services.groq.api_key', '')) === '',
            'warnings_24h' => $logStats['llm_warnings_24h'],
        ];

        return [
            'captured_at' => now(),
            'currency' => $this->currencyStatus(),
            'http' => $http,
            'infra' => $infra,
            'queues' => $queues,
            'slow' => $slow,
            'logs' => $logStats,
            'llm' => $llm,
        ];
    }

    /** @return array{last_15m: int, last_24h: int} */
    private function slowEventCounts(): array
    {
        if (! Schema::hasTable('system_slow_events')) {
            return ['last_15m' => 0, 'last_24h' => 0];
        }

        $now = now()->toImmutable();
        $events = DB::table('system_slow_events')
            ->where('created_at', '>=', $now->subDay())
            ->selectRaw('COUNT(CASE WHEN created_at >= ? THEN 1 END) AS recent, COUNT(*) AS total', [$now->subMinutes(15)])
            ->first();

        return ['last_15m' => (int) $events->recent, 'last_24h' => (int) $events->total];
    }

    /**
     * Записать снимок в system_health_snapshots и подчистить старые записи.
     *
     * @param  array{status: ?int, ms: ?int, cache: ?string, error: ?string}|null  $http
     * @return array<string, mixed>
     */
    public function captureSnapshot(?array $http = null): array
    {
        $m = $this->collectHealthMetrics($http ?? $this->infrastructure->homepage(true));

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
            $prune = rescue(fn () => Cache::add('sysmon:prune_lock', 1, now()->addMinutes(55)), false, report: false);
            if ($prune) {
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
     * Run before collecting database metrics. Keep the incident local to this VPS
     * so that a Redis outage cannot hide an HTTP failure or its recovery.
     *
     * @param  array{status: ?int, ms: ?int, error: ?string, cache?: ?string}  $http
     */
    public function evaluateHomepage(array $http): ?string
    {
        $status = $http['status'];
        $ms = $http['ms'];
        if ($status === null || $ms === null || ! $this->telegram->configured()) {
            return null;
        }

        $store = Cache::store('file');
        $key = 'sysmon:homepage:incident';
        $last = rescue(fn () => $store->get($key), null, report: false);
        if ($status === 200 && $ms < self::HOMEPAGE_ALERT_MS) {
            if ($last === null) {
                return null;
            }

            $message = "✅ <b>Exereto снова работает</b>\nГлавная страница ответила за {$ms} мс (HTTP 200).";
            if (! $this->telegram->send($message)['ok']) {
                return null;
            }
            rescue(fn () => $store->forget($key), false, report: false);

            return 'site_recovered';
        }

        $event = $status === 200 ? 'site_slow' : 'site_down';
        $escalated = ($last['event'] ?? null) === 'site_slow' && $event === 'site_down';
        if ($last !== null && ! $escalated && $last['until'] > now()->timestamp) {
            return null;
        }

        $title = match ($status) {
            0 => 'Главная страница не отвечает',
            200 => 'Главная страница отвечает медленно',
            default => "Главная страница недоступна (HTTP {$status})",
        };
        $error = $http['error'] ? "\nОшибка: <code>".e($http['error']).'</code>' : '';
        $message = "🚨 <b>Exereto: {$title}</b>\nВремя проверки: {$ms} мс.{$error}\n\n".TelegramNotifier::dashboardLink();
        if (! $this->telegram->send($message)['ok']) {
            return null;
        }

        $incident = ['event' => $event, 'until' => now()->addMinutes(15)->timestamp];
        rescue(fn () => $store->put($key, $incident, now()->addDay()), false, report: false);

        return $event;
    }

    /**
     * Проверка остальных метрик после записи среза.
     *
     * @param  array<string, mixed>  $m
     * @return string[] Список отправленных алертов
     */
    public function evaluateAlerts(array $m): array
    {
        $sent = [];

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
            $top = $m['logs']['top_error_15m'] ?? '';
            if ($this->sendTelegramAlert(
                'log_error_spike',
                "Всплеск ошибок в laravel.log ({$m['logs']['errors_15m']} за 15 мин)",
                "Частая ошибка за 15 минут:\n<code>".e(mb_substr($top, 0, 220)).'</code>',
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
                'error' => mb_substr(DiagnosticPrivacy::message($e->getMessage()), 0, 180),
            ];
        }
    }

    public static function recordCommandFailure(string $command, string $reason): void
    {
        if (isset(self::$activeCommands[$command])) {
            $detail = self::$activeCommands[$command]['error'] ?? null;
            self::$activeCommands[$command]['error'] = DiagnosticPrivacy::message($reason).($detail ? ' '.$detail : '');
        }
    }

    public static function canResumeShowcase(): bool
    {
        $id = self::$activeCommands['feeds:sync-all']['id'] ?? null;
        if (! $id) {
            return false;
        }

        $previous = DB::table('system_task_runs')->where('command', 'feeds:sync-all')
            ->where('id', '<', $id)->latest('id')->first();
        if (! $previous || $previous->status !== 'failed'
            || ! str_starts_with($previous->started_at, now('UTC')->toDateString())) {
            return false;
        }

        $stages = array_column(json_decode($previous->meta ?? '{}', true)['stages'] ?? [], 'stage');

        return end($stages) === 'showcase:rebuild' && in_array('feeds:audit', $stages, true);
    }

    /** @param array<string, int> $timings */
    public static function recordFeedTimings(string $feed, array $timings): void
    {
        if (isset(self::$activeCommands['feeds:sync-all'])) {
            self::$activeCommands['feeds:sync-all']['import_timings'][$feed] = $timings;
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
        $reserved = memory_get_usage(true);
        $used = memory_get_usage();
        memory_reset_peak_usage();
        try {
            return $work();
        } finally {
            $duration = (int) round((hrtime(true) - $start) / 1e6);
            $peak = memory_get_peak_usage(true);
            $growth = max(0, memory_get_peak_usage() - $used);
            $delta = ServerActivity::differences($before, ServerActivity::counters());
            $details = [];
            if ($stage === 'feeds:import' && isset(self::$activeCommands['feeds:sync-all']['import_timings'][$feed])) {
                $details['timings'] = self::$activeCommands['feeds:sync-all']['import_timings'][$feed];
                unset(self::$activeCommands['feeds:sync-all']['import_timings'][$feed]);
            }
            self::$activeCommands['feeds:sync-all']['stages'][] = $details + [
                'stage' => $stage, 'feed' => $feed, 'started_at' => $startedAt,
                'duration_ms' => $duration, 'php_peak_mib' => round($peak / 1048576, 1),
                'php_start_mib' => round($reserved / 1048576, 1),
                'php_used_growth_mib' => round($growth / 1048576, 1),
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

    public function parseLogErrors(): array
    {
        return $this->logs->read(storage_path('logs/laravel.log'));
    }

    public function buildDailyDigestHtml(bool $withLiveLlm = true): string
    {
        $metrics = $this->collectHealthMetrics($this->infrastructure->homepage(true));
        $metrics['llm']['translations_24h'] = LlmStatistics::translations()['last_24h'] ?? 0;
        $metrics['llm']['title_counts'] = LlmStatistics::catalogTitles();
        $probe = $withLiveLlm ? $this->probeLlmLive() : null;

        return $this->digest->render($metrics, $this->computeFeedStats(), HealthHistory::lastDay(), $probe);
    }

    public function sendTelegramAlert(string $dedupKey, string $title, string $body, int $cooldownMinutes = 60): bool
    {
        return $this->telegram->alert($dedupKey, $title, $body, $cooldownMinutes);
    }

    /** @return array{ok: bool, error: ?string} */
    public function sendTelegramRaw(string $htmlMessage): array
    {
        return $this->telegram->send($htmlMessage);
    }

    /**
     * Все 6 блоков данных для страницы Filament "Командный пункт".
     *
     * @return array<string, mixed>
     */
    public function getDashboardData(): array
    {
        $live = $this->collectLiveMetrics(false);

        $history = HealthHistory::lastDay();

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
                    'error_summary' => $r->error_summary === null ? null : DiagnosticPrivacy::message($r->error_summary),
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
                ->map(fn ($r) => ['signature' => DiagnosticPrivacy::message($r->signature)] + (array) $r)
                ->all();

            $topSlowSql = DB::table('system_slow_events')
                ->where('type', 'sql')
                ->where('created_at', '>=', now()->subDay())
                ->selectRaw('signature, COUNT(*) as hits, MAX(duration_ms) as max_ms, ROUND(AVG(duration_ms)) as avg_ms, MAX(created_at) as last_at')
                ->groupBy('signature')
                ->orderByDesc('max_ms')
                ->limit(10)
                ->get()
                ->map(fn ($r) => ['signature' => DiagnosticPrivacy::sql($r->signature)] + (array) $r)
                ->all();
        }

        return [
            'live' => $live,
            'latest_snap' => $history->latest(),
            'http_stats_24h' => $history->http,
            'activity' => $history->activity,
            'snapshots_24h' => $history->chart(),
            'latest_tasks' => $latestTasks,
            'telegram_posts' => Schema::hasTable('telegram_deal_posts')
                ? DB::table('telegram_deal_posts')->where('day', now('Asia/Tbilisi')->toDateString())
                    ->orderBy('hour')->pluck('status', 'hour')->all()
                : [],
            'facebook_posts' => Schema::hasColumn('telegram_deal_posts', 'facebook_status')
                ? DB::table('telegram_deal_posts')->where('day', now('Asia/Tbilisi')->toDateString())
                    ->orderBy('hour')->pluck('facebook_status', 'hour')->all()
                : [],
            'recent_tasks' => $recentTasks,
            'feed_stats' => $this->computeFeedStats(),
            'top_slow_requests' => $topSlowRequests,
            'top_slow_sql' => $topSlowSql,
            'telegram_configured' => $this->telegram->configured(),
        ];
    }
}
