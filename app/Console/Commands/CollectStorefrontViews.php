<?php

namespace App\Console\Commands;

use App\Services\Monitoring\StorefrontTraffic;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

class CollectStorefrontViews extends Command
{
    protected $signature = 'site:views {--log=/var/log/nginx/access.log}';

    protected $description = 'Count approximate storefront views from combined Nginx logs';

    public function handle(StorefrontTraffic $traffic): int
    {
        $base = (string) $this->option('log');
        $now = now('Asia/Tbilisi');
        $previous = Cache::get('storefront.views.files', []);
        $files = [];
        $breakdown = array_fill_keys([$now->toDateString(), $now->copy()->subDay()->toDateString()], StorefrontTraffic::EMPTY_DAY);
        $latestBucket = 0;
        $first = null;

        foreach ([$base.'.2.gz', $base.'.2', $base.'.1.gz', $base.'.1', $base] as $path) {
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
            $state = isset($previous[$key]['windows']) ? $previous[$key] : [];
            if (! $state || $state['windows'] || (! $compressed && $stat['size'] !== $state['offset'])) {
                $state = $this->readLog($path, $compressed, $stat['size'], $state, $traffic);
            }
            $state['days'] = array_intersect_key($state['days'], $breakdown);
            if ($state['windows']) {
                $latestBucket = max($latestBucket, max(array_keys($state['windows'])));
            }
            $files[$key] = $state;
            if ($state['first'] !== null) {
                $first = min($first ?? $state['first'], $state['first']);
            }
            foreach ($state['days'] as $day => $counts) {
                foreach ($counts as $group => $count) {
                    $breakdown[$day][$group] += $count;
                }
            }
        }

        if ($first === null) {
            $this->error('No combined Nginx records found.');

            return self::FAILURE;
        }
        foreach ($files as $key => $state) {
            $files[$key]['windows'] = array_intersect_key($state['windows'], [$latestBucket => true, $latestBucket - 1 => true]);
        }
        $days = array_map(static fn (array $counts): int => array_sum($counts) - $counts['robots'], $breakdown);
        $report = ['days' => $days, 'breakdown' => $breakdown, 'first' => $first, 'updated' => $now->format('Y-m-d H:i')];
        Cache::put('storefront.views.files', $files, now()->addDays(3));
        Cache::put('storefront.views.report', $report, now()->addHours(2));
        $this->line(json_encode($report, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }

    /**
     * @param  array{offset:int,first:?string,days:array<string,array<string,int>>,windows:array<int,int>}|array{}  $state
     * @return array{offset:int,first:?string,days:array<string,array<string,int>>,windows:array<int,int>}
     */
    private function readLog(string $path, bool $compressed, int $size, array $state, StorefrontTraffic $traffic): array
    {
        $stream = fopen($compressed ? 'compress.zlib://'.$path : $path, 'rb');
        $zone = new DateTimeZone('Asia/Tbilisi');
        if (! $state || (! $compressed && $state['offset'] > $size)) {
            $state = ['offset' => 0, 'first' => null, 'days' => [], 'windows' => []];
        }
        // Replay only the recent tail for navigation context, without recounting old lines.
        $countFrom = $state['offset'];
        $offset = $state['windows'] ? min($state['windows']) : $countFrom;
        try {
            if ($offset && fseek($stream, $offset) !== 0) {
                throw new RuntimeException('Cannot seek access log');
            }
            while (($line = fgets($stream)) !== false) {
                if (! str_ends_with($line, "\n")) {
                    break;
                }
                $start = $offset;
                $offset += strlen($line);
                if ($state['first'] === null && preg_match('~^\S+ [^"]*?\[([^\]]+)\] "[^"]+" \d{3} \S+ "[^"]*" "[^"]*"~', $line, $match)) {
                    $time = DateTimeImmutable::createFromFormat('d/M/Y:H:i:s O', $match[1]);
                    if ($time) {
                        $state['first'] = $time->setTimezone($zone)->format('Y-m-d H:i');
                    }
                }
                $event = $traffic->observe($line, contextOnly: $start < $countFrom);
                if ($event === null || $start < $countFrom) {
                    continue;
                }
                $state['windows'][$event['bucket']] ??= $start;
                if ($event['group'] !== null) {
                    $day = $event['time']->setTimezone($zone)->format('Y-m-d');
                    $state['days'][$day] ??= StorefrontTraffic::EMPTY_DAY;
                    $state['days'][$day][$event['group']]++;
                }
            }
            $state['offset'] = $offset;
        } finally {
            fclose($stream);
        }

        return $state;
    }
}
