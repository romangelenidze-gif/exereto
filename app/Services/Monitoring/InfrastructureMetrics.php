<?php

namespace App\Services\Monitoring;

use App\Services\DiagnosticPrivacy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;

final class InfrastructureMetrics
{
    /** @return array{status: ?int, ms: ?int, cache: ?string, error: ?string} */
    public function homepage(bool $probe): array
    {
        $http = ['status' => null, 'ms' => null, 'cache' => null, 'error' => null];
        if (! $probe) {
            return $http;
        }

        $url = rtrim((string) config('app.url', 'https://exereto.com'), '/').'/';
        $start = hrtime(true);
        try {
            $response = Http::connectTimeout(3)->timeout(8)
                ->withHeaders(['User-Agent' => 'ExeretoMonitor/1.0'])->get($url);
            $http['status'] = $response->status();
            $http['cache'] = $response->header('X-FastCGI-Cache')
                ?: $response->header('X-Cache')
                ?: $response->header('CF-Cache-Status')
                ?: null;
        } catch (\Throwable $e) {
            $http['status'] = 0;
            $http['error'] = mb_substr(DiagnosticPrivacy::message($e->getMessage()), 0, 180);
        }
        $http['ms'] = (int) round((hrtime(true) - $start) / 1e6);

        return $http;
    }

    /** @return array<string, int|float|bool|null> */
    public function collect(): array
    {
        $load = function_exists('sys_getloadavg') ? sys_getloadavg() : false;
        $disk = $this->space(DIRECTORY_SEPARATOR === '/' ? '/' : base_path());
        $shm = $this->space(DIRECTORY_SEPARATOR === '/' && is_dir('/dev/shm') ? '/dev/shm' : null);

        return [
            'load_1m' => $load ? round($load[0], 2) : null,
            'load_5m' => $load ? round($load[1], 2) : null,
            'load_15m' => $load ? round($load[2], 2) : null,
            'disk_used_pct' => $disk['pct'],
            'disk_free_gb' => $disk['free'] === null ? null : round($disk['free'] / 1073741824, 1),
            'disk_total_gb' => $disk['total'] === null ? null : round($disk['total'] / 1073741824, 1),
            'shm_used_pct' => $shm['pct'],
            'shm_used_mb' => $shm['total'] === null ? null : round(($shm['total'] - $shm['free']) / 1048576, 1),
            'shm_total_mb' => $shm['total'] === null ? null : round($shm['total'] / 1048576),
        ] + $this->memory() + $this->redis() + $this->meilisearch();
    }

    /** @return array{free: ?float, total: ?float, pct: ?float} */
    private function space(?string $path): array
    {
        $total = $path === null ? false : @disk_total_space($path);
        $free = $path === null ? false : @disk_free_space($path);
        if (! $total || $free === false) {
            return ['free' => null, 'total' => null, 'pct' => null];
        }

        return ['free' => $free, 'total' => $total, 'pct' => round(($total - $free) / $total * 100, 1)];
    }

    private function memory(): array
    {
        $info = is_readable('/proc/meminfo') ? (string) @file_get_contents('/proc/meminfo') : '';
        if (! preg_match('/MemTotal:\s+(\d+)\s+kB/', $info, $total)
            || ! preg_match('/MemAvailable:\s+(\d+)\s+kB/', $info, $available)
            || (int) $total[1] === 0) {
            return ['ram_used_pct' => null, 'ram_used_gb' => null, 'ram_total_gb' => null];
        }

        $totalKb = (int) $total[1];
        $usedKb = max(0, $totalKb - (int) $available[1]);

        return [
            'ram_used_pct' => round($usedKb / $totalKb * 100, 1),
            'ram_used_gb' => round($usedKb / 1048576, 2),
            'ram_total_gb' => round($totalKb / 1048576, 2),
        ];
    }

    private function redis(): array
    {
        $memory = $keys = null;
        try {
            $redis = Redis::connection('cache');
            $info = $redis->info('memory');
            $bytes = (int) ($info['used_memory'] ?? $info['Memory']['used_memory'] ?? 0);
            $memory = $bytes > 0 ? round($bytes / 1048576, 1) : null;
            $keys = (int) $redis->dbsize();
        } catch (\Throwable) {
            // A restricted Redis account may allow INFO but not DBSIZE.
        }

        return ['redis_mb' => $memory, 'redis_keys' => $keys];
    }

    private function meilisearch(): array
    {
        $host = rtrim((string) (config('scout.meilisearch.host') ?: 'http://127.0.0.1:7700'), '/');
        $start = hrtime(true);
        try {
            $response = Http::connectTimeout(2)->timeout(3)->get($host.'/health');
            $available = $response->successful() && $response->json('status') === 'available';
        } catch (\Throwable) {
            $available = false;
        }

        return ['meili_ok' => $available, 'meili_ms' => (int) round((hrtime(true) - $start) / 1e6)];
    }

    /** @return array{pending: int, failed: int, oldest_age_min: int} */
    public function queues(): array
    {
        $jobs = Schema::hasTable('jobs')
            ? DB::table('jobs')->selectRaw('COUNT(*) AS pending, MIN(created_at) AS oldest')->first()
            : null;

        return [
            'pending' => (int) ($jobs->pending ?? 0),
            'failed' => Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0,
            'oldest_age_min' => $jobs?->oldest ? max(0, intdiv(now()->timestamp - (int) $jobs->oldest, 60)) : 0,
        ];
    }
}
