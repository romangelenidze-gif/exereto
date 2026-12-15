<?php

namespace App\Services\Monitoring;

use App\Services\ServerActivity;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final readonly class HealthHistory
{
    /** @var array{avg_ms: ?int, p95_ms: ?int, max_ms: ?int, downtime: int, total: int} */
    public array $http;

    public array $activity;

    /** @param Collection<int, \stdClass> $snapshots */
    private function __construct(private Collection $snapshots)
    {
        $this->activity = ServerActivity::summarize($snapshots);
        $times = [];
        $downtime = 0;
        foreach ($snapshots as $snapshot) {
            if ($snapshot->http_status !== null && (int) $snapshot->http_status !== 200) {
                $downtime++;
            }
            if ($snapshot->http_ms !== null) {
                $times[] = (int) $snapshot->http_ms;
            }
        }

        sort($times);
        $count = count($times);
        $this->http = [
            'avg_ms' => $count ? (int) round(array_sum($times) / $count) : null,
            'p95_ms' => $times[(int) floor($count * 0.95)] ?? null,
            'max_ms' => $times[$count - 1] ?? null,
            'downtime' => $downtime,
            'total' => $snapshots->count(),
        ];
    }

    public static function lastDay(): self
    {
        $rows = Schema::hasTable('system_health_snapshots')
            ? DB::table('system_health_snapshots')
                ->where('captured_at', '>=', now()->subDay())
                ->orderBy('captured_at')->orderBy('id')
                ->get(['captured_at', 'http_status', 'http_ms', 'ram_used_pct', 'meta', 'load_1m', 'errors_15m', 'slow_events_15m'])
            : collect();

        return new self($rows);
    }

    public function latest(): ?array
    {
        $latest = $this->snapshots->last();

        return $latest ? [
            'captured_at' => $latest->captured_at,
            'http_status' => $latest->http_status,
            'http_ms' => $latest->http_ms,
        ] : null;
    }

    /** Only the last 48 probes are plotted, even though the summary covers the full day. */
    public function chart(): array
    {
        return $this->snapshots->take(-48)->values()->map(static fn (\stdClass $row): array => [
            'time' => substr((string) $row->captured_at, 11, 5),
            'http_status' => $row->http_status,
            'http_ms' => (int) ($row->http_ms ?? 0),
            'load_1m' => (float) ($row->load_1m ?? 0),
            'errors_15m' => (int) ($row->errors_15m ?? 0),
            'slow_15m' => (int) ($row->slow_events_15m ?? 0),
        ])->all();
    }
}
