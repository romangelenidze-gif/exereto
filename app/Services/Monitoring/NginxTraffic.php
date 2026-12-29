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
        $pattern = '~^(?<peer>\S+) [^"]*?\[(?<time>\d{2}/[A-Za-z]{3}/\d{4}:\d\d:\d\d:\d\d [+-]\d{4})\] "\S+ (?<target>[^\s"]+)[^"]*" (?<status>\d{3}) \S+ "(?<ref>[^"]*)" "(?<agent>[^"]*)"~';
        $focus = $until - $since === 59 && $since % 60 === 0;
        $addresses = $agents = $targets = $products = [];
        $withoutReferrer = $withQuery = 0;
        foreach ($lines as $line) {
            if (! preg_match($pattern, $line, $match)) {
                $skipped++;

                continue;
            }

            $time = DateTimeImmutable::createFromFormat('d/M/Y:H:i:s O', $match['time']);
            if (! $time || $time->getTimestamp() < $since || $time->getTimestamp() > $until) {
                continue;
            }

            $minute = gmdate('Y-m-d H:i', $time->getTimestamp());
            $path = explode('?', $match['target'], 2)[0];
            $route = preg_match('~^/(?:(?:ru|el|ka|en)/)?(product|category|brand|product-search|img-cache)(?:/|$)~', $path, $parts)
                ? $parts[1] : 'other';
            $agent = $this->agentGroup($match['agent']);
            $status = (int) $match['status'];
            if ($focus && $route === 'product') {
                $address = hash('xxh128', $match['peer'], true);
                $addresses[$address] = ($addresses[$address] ?? 0) + 1;
                $agents[hash('xxh128', $match['agent'], true)] = true;
                $targets[hash('xxh128', $match['target'], true)] = true;
                $product = hash('xxh128', substr($path, strlen($parts[0])), true);
                $products[$product] = ($products[$product] ?? 0) + 1;
                $withoutReferrer += (int) ($match['ref'] === '-');
                $withQuery += (int) ($path !== $match['target']);
            }
            $keys = ['requests'];
            if (in_array($status, [429, 499, 502, 503, 504], true)) {
                $keys[] = $status;
                $totals[$status] ??= 0;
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

        $report = ['total' => $totals, 'unparsed' => $skipped, 'worst_minute_utc' => $peak, 'breakdown' => $minutes[$peak] ?? []];
        if ($addresses !== []) {
            rsort($addresses);
            $report['product_traffic'] = [
                'logged_addresses' => count($addresses),
                'top_address_requests' => $addresses[0],
                'top_10_addresses_requests' => array_sum(array_slice($addresses, 0, 10)),
                'distinct_agents' => count($agents),
                'distinct_targets' => count($targets),
                'distinct_product_paths_without_locale' => count($products),
                'top_product_requests' => max($products),
                'with_query' => $withQuery,
                'without_referrer' => $withoutReferrer,
            ];
        }

        return $report;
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
