<?php

namespace App\Console\Commands;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

class CollectStorefrontViews extends Command
{
    protected $signature = 'site:views {--log=/var/log/nginx/access.log}';

    protected $description = 'Count approximate storefront views from combined Nginx logs';

    public function handle(): int
    {
        $base = (string) $this->option('log');
        $now = now('Asia/Tbilisi');
        $previous = Cache::get('storefront.views.files', []);
        $files = [];
        $days = array_fill_keys([$now->toDateString(), $now->copy()->subDay()->toDateString()], 0);
        $first = null;

        foreach ([$base, $base.'.1', $base.'.1.gz', $base.'.2', $base.'.2.gz'] as $path) {
            if ($path !== $base && ! is_file($path)) {
                continue;
            }
            if (! is_readable($path)) {
                $this->error("Cannot read $path");

                return self::FAILURE;
            }
            $stat = stat($path);
            $compressed = str_ends_with($path, '.gz');
            $identity = $stat['ino'] ? $stat['dev'].':'.$stat['ino'] : $path;
            $key = $compressed ? 'gz:'.$identity.':'.$stat['mtime'].':'.$stat['size'] : 'log:'.$identity;
            if (isset($files[$key])) {
                continue;
            }
            $state = $previous[$key] ?? [];
            if (! $state || ! $compressed) {
                $state = $this->readLog($path, $compressed, $stat['size'], $state);
            }
            $state['days'] = array_intersect_key($state['days'], $days);
            $files[$key] = $state;
            if ($state['first'] !== null) {
                $first = min($first ?? $state['first'], $state['first']);
            }
            foreach ($state['days'] as $day => $count) {
                $days[$day] += $count;
            }
        }

        if ($first === null) {
            $this->error('No combined Nginx records found.');

            return self::FAILURE;
        }
        $report = ['days' => $days, 'first' => $first, 'updated' => $now->format('Y-m-d H:i')];
        Cache::put('storefront.views.files', $files, now()->addDays(3));
        Cache::put('storefront.views.report', $report, now()->addHours(2));
        $this->line(json_encode($report, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }

    /**
     * @param  array{offset:int,first:?string,days:array<string,int>}|array{}  $state
     * @return array{offset:int,first:?string,days:array<string,int>}
     */
    private function readLog(string $path, bool $compressed, int $size, array $state): array
    {
        $stream = fopen($compressed ? 'compress.zlib://'.$path : $path, 'rb');
        $zone = new DateTimeZone('Asia/Tbilisi');
        if (! $state || $state['offset'] > $size) {
            $state = ['offset' => 0, 'first' => null, 'days' => []];
        }
        try {
            if ($state['offset'] && fseek($stream, $state['offset']) !== 0) {
                throw new RuntimeException('Cannot seek access log');
            }
            while (($line = fgets($stream)) !== false) {
                if (! str_ends_with($line, "\n")) {
                    break;
                }
                $state['offset'] += strlen($line);
                if (! preg_match('~^\S+ [^"]*?\[([^\]]+)\] "([^"]+)" (\d{3}) \S+ "[^"]*" "([^"]*)"~', $line, $match)) {
                    continue;
                }
                $view = $match[3] === '200' && str_starts_with($match[4], 'Mozilla/')
                    && ! preg_match('~bot|crawl|spider|slurp|facebookexternalhit|headless|lighthouse|preview|monitor~i', $match[4])
                    && preg_match('~^GET /(?:(?:ka|el|ru)(?:/|(?=[? ])))?(?:product/[\w-]+/[\w.-]+|(?:brand|category)/[\w-]+|categories|product-search)?/?(?:\?[^ ]*)? HTTP/~', $match[2])
                    && ! preg_match('~[?&](?:_catalog=|page=[1-9]\d+|page=[2-9])~', $match[2]);
                if (! $view && $state['first'] !== null) {
                    continue;
                }
                $time = DateTimeImmutable::createFromFormat('d/M/Y:H:i:s O', $match[1]);
                if (! $time) {
                    continue;
                }
                $local = $time->setTimezone($zone);
                $state['first'] ??= $local->format('Y-m-d H:i');
                if ($view) {
                    $day = $local->format('Y-m-d');
                    $state['days'][$day] = ($state['days'][$day] ?? 0) + 1;
                }
            }
        } finally {
            fclose($stream);
        }

        return $state;
    }
}
