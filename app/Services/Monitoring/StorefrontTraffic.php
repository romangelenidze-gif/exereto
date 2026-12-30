<?php

namespace App\Services\Monitoring;

use DateTimeImmutable;

final class StorefrontTraffic
{
    public const EMPTY_DAY = ['likely' => 0, 'suspicious' => 0, 'unknown' => 0, 'robots' => 0];

    private const PAGE = '~^/(?:(?:ka|el|ru)(?:/|$))?(?:(product)/[\w-]+/[\w.-]+|(?:brand|category)/[\w-]+|categories|product-search)?/?$~D';

    private const WINDOW_SECONDS = 1800;

    private const MAX_PAGES_PER_WINDOW = 50000;

    /** @var array<int, array<string, int>> Temporary fingerprints, never persisted. */
    private array $history = [];

    private readonly string $host;

    public function __construct()
    {
        $this->host = strtolower((string) parse_url(config('app.url'), PHP_URL_HOST));
    }

    /**
     * The same time buckets let the log reader rebuild the recent context on restart.
     *
     * @return array{time: DateTimeImmutable, bucket: int, group: ?string}|null
     */
    public function observe(string $line, bool $contextOnly = false): ?array
    {
        if (! preg_match('~^(\S+) [^"]*?\[([^\]]+)\] "GET ([^ ?]+)(\?[^ ]*)? HTTP/[^"]+" (200|304) \S+ "([^"]*)" "([^"]*)"~', $line, $match)) {
            return null;
        }
        [, $address, $date, $path, $query, $status, $referrer, $agent] = $match;
        if (! preg_match(self::PAGE, $path, $page) || preg_match('~Exereto(?:PerformanceBot|Monitor|FeedInspector)|headless|lighthouse|preview|monitor~i', $agent)) {
            return null;
        }
        $robot = preg_match('~bot|crawl|spider|slurp|facebookexternalhit|Epochal-Search~i', $agent);
        if (! $robot && ! str_starts_with($agent, 'Mozilla/')) {
            return null;
        }

        $time = DateTimeImmutable::createFromFormat('d/M/Y:H:i:s O', $date);
        if (! $time) {
            return null;
        }
        $timestamp = $time->getTimestamp();
        $bucket = intdiv($timestamp, self::WINDOW_SECONDS);
        if (! isset($this->history[$bucket])) {
            $this->history = array_intersect_key($this->history, [$bucket - 1 => true, $bucket + 1 => true]);
            $this->history[$bucket] = [];
        }
        $count = ! $contextOnly && $status === '200' && ! preg_match('~[?&](?:_catalog=|page=[1-9]\d+|page=[2-9])~', $query);
        $group = null;
        if ($robot) {
            $group = $count ? 'robots' : null;
        } else {
            $client = $address."\0".$agent."\0";
            if ($count) {
                $group = $this->classify($client, $referrer, isset($page[1]), $timestamp);
            }
            if (count($this->history[$bucket]) < self::MAX_PAGES_PER_WINDOW) {
                $this->history[$bucket][hash('xxh128', $client.rtrim($path, '/'), true)] = $timestamp;
            }
        }

        return ['time' => $time, 'bucket' => $bucket, 'group' => $group];
    }

    private function classify(string $client, string $referrer, bool $product, int $timestamp): string
    {
        $source = parse_url($referrer);
        $path = $source['path'] ?? '/';
        if (! isset($source['host']) || strtolower($source['host']) !== $this->host || ! preg_match(self::PAGE, $path)) {
            return 'unknown';
        }

        $key = hash('xxh128', $client.rtrim($path, '/'), true);
        $bucket = intdiv($timestamp, self::WINDOW_SECONDS);
        $seen = $this->history[$bucket][$key] ?? $this->history[$bucket - 1][$key] ?? null;
        if ($seen !== null && $seen <= $timestamp && $timestamp - $seen <= self::WINDOW_SECONDS) {
            return 'likely';
        }

        $full = count($this->history[$bucket]) >= self::MAX_PAGES_PER_WINDOW
            || count($this->history[$bucket - 1] ?? []) >= self::MAX_PAGES_PER_WINDOW;

        return $product && ! $full ? 'suspicious' : 'unknown';
    }
}
