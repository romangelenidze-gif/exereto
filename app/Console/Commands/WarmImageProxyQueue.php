<?php

namespace App\Console\Commands;

use App\Services\ImageProxyService;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

class WarmImageProxyQueue extends Command
{
    protected $signature = 'img-cache:warm-queue
        {--limit=120 : Max images to warm per run}
        {--max-per-host=24 : Max images per partner host per run (1 concurrent per host)}
        {--concurrency=8 : Max parallel downloads across DISTINCT hosts}
        {--budget=45 : Soft execution time budget in seconds}';

    protected $description = 'Partner-safe background image warmer (Redis queue, 1 req/host concurrency, time budget, circuit breaker)';

    private const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
    private const CB_ERROR_THRESHOLD = 5;
    private const CB_COOLDOWN_SECONDS = 900; // 15 minutes

    public function handle(ImageProxyService $proxy): int
    {
        $startedAt = microtime(true);
        $budgetSec = max(10.0, (float) $this->option('budget'));
        $deadline = $startedAt + $budgetSec;

        $queueKey = (string) config('image_proxy.queue_key', 'exereto:img_warm:queue');
        $maxSize = max(500, (int) config('image_proxy.queue_max_size', 5000));
        $limit = max(1, (int) $this->option('limit'));
        $maxPerHost = max(1, (int) $this->option('max-per-host'));
        $concurrency = max(1, min(12, (int) $this->option('concurrency')));

        $redis = Redis::connection();
        $raw = $redis->spop($queueKey, max(300, $limit * 4));
        if (is_string($raw)) {
            $raw = [$raw];
        }
        if (!is_array($raw) || $raw === []) {
            return self::SUCCESS;
        }

        /** @var array<string, array<int, array<string, mixed>>> $byHost */
        $byHost = [];
        $requeue = [];

        foreach ($raw as $entry) {
            if (!is_string($entry) || !str_contains($entry, '|')) {
                continue;
            }
            [$preset, $url] = explode('|', $entry, 2);
            $url = trim($url);
            if ($url === '' || !isset(ImageProxyService::PRESETS[$preset])) {
                continue;
            }

            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            if ($host === '' || ImageProxyService::isDeniedHost($host)) {
                continue;
            }

            $destPath = $proxy->buildCachePath($preset, $url);
            if (is_file($destPath) && (@filesize($destPath) ?: 0) > 0) {
                continue;
            }

            $key = sha1($preset . '|' . $url);
            if (Cache::has('img_proxy:fail:' . $key)) {
                continue;
            }

            if (Cache::has('img_proxy:cb:open:' . $host)) {
                $requeue[] = $entry;
                continue;
            }

            if (!$proxy->isUrlSafe($url)) {
                continue;
            }

            if (count($byHost[$host] ?? []) >= $maxPerHost) {
                $requeue[] = $entry;
                continue;
            }

            $byHost[$host][] = [
                'entry' => $entry,
                'key' => $key,
                'host' => $host,
                'preset' => $preset,
                'url' => $url,
                'dest' => $destPath,
                'candidates' => $proxy->candidateDownloadUrls($url),
            ];
        }

        // Round-Robin волны: в каждой волне строго 1 запрос на один домен партнёра
        $waves = [];
        $picked = 0;
        for ($round = 0; $round < $maxPerHost; $round++) {
            $wave = [];
            foreach ($byHost as $host => $items) {
                if (!isset($items[$round])) {
                    continue;
                }
                if ($picked >= $limit) {
                    $requeue[] = $items[$round]['entry'];
                    continue;
                }
                $wave[] = $items[$round];
                $picked++;
            }
            if ($wave !== []) {
                $waves[] = $wave;
            }
        }

        $warmed = 0;
        $failed = 0;
        $trippedHosts = [];

        foreach ($waves as $waveIdx => $wave) {
            if (microtime(true) >= $deadline) {
                foreach (array_slice($waves, $waveIdx) as $leftWave) {
                    foreach ($leftWave as $leftItem) {
                        $requeue[] = $leftItem['entry'];
                    }
                }
                break;
            }

            if ($waveIdx > 0) {
                usleep(300000); // 0.3 сек пауза между волнами
            }

            $activeWave = [];
            foreach ($wave as $item) {
                if (isset($trippedHosts[$item['host']])) {
                    $requeue[] = $item['entry'];
                    continue;
                }
                $activeWave[] = $item;
            }

            foreach (array_chunk($activeWave, $concurrency) as $chunkIdx => $chunk) {
                if (microtime(true) >= $deadline) {
                    foreach (array_slice(array_chunk($activeWave, $concurrency), $chunkIdx) as $leftChunk) {
                        foreach ($leftChunk as $leftItem) {
                            $requeue[] = $leftItem['entry'];
                        }
                    }
                    break;
                }

                $responses = Http::pool(function (Pool $pool) use ($chunk): void {
                    foreach ($chunk as $idx => $item) {
                        $pool->as((string) $idx)
                            ->timeout(4)
                            ->connectTimeout(2)
                            ->withHeaders([
                                'User-Agent' => self::USER_AGENT,
                                'Accept' => 'image/webp,image/avif,image/apng,image/*,*/*;q=0.8',
                            ])
                            ->get($item['candidates'][0]);
                    }
                });

                foreach ($chunk as $idx => $item) {
                    $host = $item['host'];
                    $resp = $responses[(string) $idx] ?? null;
                    $status = ($resp instanceof Response) ? $resp->status() : 0;

                    if (in_array($status, [403, 429, 503], true)) {
                        $errKey = 'img_proxy:cb:err:' . $host;
                        $errs = (int) Cache::get($errKey, 0) + 1;
                        Cache::put($errKey, $errs, 600);
                        if ($errs >= self::CB_ERROR_THRESHOLD) {
                            Cache::put('img_proxy:cb:open:' . $host, 1, self::CB_COOLDOWN_SECONDS);
                            $trippedHosts[$host] = true;
                            Log::warning('ImageProxy circuit breaker opened for host', [
                                'host' => $host,
                                'status' => $status,
                                'cooldown_sec' => self::CB_COOLDOWN_SECONDS,
                            ]);
                        }
                        $failed++;
                        continue;
                    }

                    $body = ($resp instanceof Response && $resp->successful()) ? $resp->body() : null;

                    if (($body === null || $body === '') && isset($item['candidates'][1])) {
                        try {
                            $fb = Http::timeout(4)
                                ->connectTimeout(2)
                                ->withHeaders([
                                    'User-Agent' => self::USER_AGENT,
                                    'Accept' => 'image/webp,image/avif,image/apng,image/*,*/*;q=0.8',
                                ])
                                ->get($item['candidates'][1]);
                            if ($fb->successful()) {
                                $body = $fb->body();
                            }
                        } catch (\Throwable) {
                            $body = null;
                        }
                    }

                    if ($body !== null && $body !== '' && $proxy->cacheFromBinary($body, $item['preset'], $item['dest'])) {
                        Cache::forget('img_proxy:cb:err:' . $host);
                        $warmed++;
                    } else {
                        Cache::put('img_proxy:fail:' . $item['key'], 1, 1800);
                        $failed++;
                    }
                }
            }
        }

        if ($requeue !== [] && (int) $redis->scard($queueKey) < $maxSize) {
            $redis->sadd($queueKey, ...array_slice(array_values(array_unique($requeue)), 0, 1500));
        }

        $this->line(sprintf(
            'Warmed: %d | Failed: %d | Re-queued: %d | Tripped hosts: %d | Elapsed: %.1fs',
            $warmed,
            $failed,
            count($requeue),
            count($trippedHosts),
            microtime(true) - $startedAt
        ));

        return self::SUCCESS;
    }
}
