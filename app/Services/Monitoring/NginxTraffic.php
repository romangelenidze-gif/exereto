<?php

namespace App\Services\Monitoring;

use DateTimeImmutable;

final class NginxTraffic
{
    /** Aggregate combined access logs by completion time. Never retain client addresses, URLs or raw agents. */
    public function summarize(iterable $lines, int $since, int $until): array
    {
        $minutes = [];
        $skipped = 0;
        $totals = ['requests' => 0, '499' => 0, '5xx' => 0, '502' => 0, '504' => 0];
        $pattern = '~^[^"]*?\[(\d{2}/[A-Za-z]{3}/\d{4}:\d\d:\d\d:\d\d [+-]\d{4})\] "\S+ ([^\s"?]+)[^"]*" (\d{3}) \S+ "[^"]*" "([^"]*)"~';
        foreach ($lines as $line) {
            if (! preg_match($pattern, $line, $match)) {
                $skipped++;

                continue;
            }

            $time = DateTimeImmutable::createFromFormat('d/M/Y:H:i:s O', $match[1]);
            if (! $time || $time->getTimestamp() < $since || $time->getTimestamp() > $until) {
                continue;
            }

            $minute = gmdate('Y-m-d H:i', $time->getTimestamp());
            $route = preg_match('~^/(?:(?:ru|el|ka|en)/)?(product|category|brand|product-search|img-cache)(?:/|$)~', $match[2], $path)
                ? $path[1] : 'other';
            $agent = $this->agentGroup($match[4]);
            $status = (int) $match[3];
            $keys = ['requests'];
            if (in_array($status, [499, 502, 504], true)) {
                $keys[] = $status;
            }
            if ($status >= 500 && $status < 600) {
                $keys[] = '5xx';
            }
            foreach ($keys as $key) {
                $totals[$key]++;
                $minutes[$minute][$key] = ($minutes[$minute][$key] ?? 0) + 1;
                $minutes[$minute]['routes'][$route][$key] = ($minutes[$minute]['routes'][$route][$key] ?? 0) + 1;
                $minutes[$minute]['agents'][$agent][$key] = ($minutes[$minute]['agents'][$agent][$key] ?? 0) + 1;
            }
        }

        $peak = null;
        $score = [];
        foreach ($minutes as $minute => $counts) {
            $candidate = [$counts['5xx'] ?? 0, $counts[499] ?? 0, $counts['requests']];
            if ($candidate > $score) {
                $score = $candidate;
                $peak = $minute;
            }
        }

        return ['total' => $totals, 'unparsed' => $skipped, 'worst_minute_utc' => $peak, 'breakdown' => $minutes[$peak] ?? []];
    }

    private function agentGroup(string $agent): string
    {
        foreach (['ExeretoPerformanceBot', 'SERankingBacklinksBot', 'Claude-SearchBot', 'Googlebot', 'bingbot'] as $name) {
            if (stripos($agent, $name) !== false) {
                return $name;
            }
        }

        return preg_match('/bot|crawl|spider/i', $agent) ? 'other_bot' : 'unclassified';
    }
}
