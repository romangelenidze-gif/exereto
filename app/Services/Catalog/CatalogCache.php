<?php

namespace App\Services\Catalog;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;

final class CatalogCache
{
    /**
     * Only the producer takes the lock. Other requests can read the published
     * result together, without queuing for a turn to acquire the same lock.
     *
     * @param  Closure(): ?array  $load
     * @param  int|Closure(array): int  $ttl
     */
    public static function remember(string $key, string $stage, Closure $load, int|Closure $ttl, ?array $unavailable = null): array
    {
        $start = hrtime(true);
        $cached = Cache::get($key);
        if ($cached !== null) {
            self::record($stage.'_hit', $start);

            return $cached;
        }

        $lock = Cache::lock('catalog:fill:'.hash('sha256', $key), 20);
        if (! $lock->get()) {
            $remaining = 1200;
            $delay = 15;
            while ($remaining > 0) {
                $delay = min($delay, $remaining);
                Sleep::usleep($delay * 1000);
                $remaining -= $delay;
                $delay = min(120, $delay * 2);
                $cached = Cache::get($key);
                if ($cached !== null) {
                    self::record($stage.'_wait', $start);

                    return $cached;
                }
                if (hrtime(true) - $start >= 1_200_000_000) {
                    break;
                }
            }

            self::record($stage.'_timeout', $start);
            if ($unavailable !== null) {
                return $unavailable;
            }

            // Required data must remain available if a worker died before publishing.
            return $load();
        }

        try {
            $cached = Cache::get($key);
            if ($cached !== null) {
                self::record($stage.'_wait', $start);

                return $cached;
            }

            $result = $load();
            $seconds = $result === null ? 60 : ($ttl instanceof Closure ? $ttl($result) : $ttl);
            $result ??= $unavailable ?? throw new \UnexpectedValueException('Missing catalog result.');
            if ($seconds > 0) {
                Cache::put($key, $result, $seconds);
            }

            return $result;
        } finally {
            $lock->release();
            self::record($stage.'_build', $start);
        }
    }

    public static function record(string $stage, int $start): void
    {
        self::recordMs($stage, (int) round((hrtime(true) - $start) / 1e6));
    }

    public static function recordMs(string $stage, int $milliseconds): void
    {
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return;
        }

        $attributes = request()->attributes;
        $times = $attributes->get('catalog_ms', []);
        $times[$stage] = ($times[$stage] ?? 0) + $milliseconds;
        $attributes->set('catalog_ms', $times);
    }
}
