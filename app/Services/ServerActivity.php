<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class ServerActivity
{
    /** @return array<string,int> */
    public static function counters(): array
    {
        $values = [];
        if (is_readable('/proc/vmstat')) {
            preg_match_all('/^(pswpin|pswpout) (\d+)$/m', (string) @file_get_contents('/proc/vmstat'), $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                $values[$match[1]] = (int) $match[2];
            }
        }

        try {
            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $rows = DB::select("SHOW GLOBAL STATUS WHERE Variable_name IN
                    ('Uptime', 'Innodb_buffer_pool_reads', 'Innodb_buffer_pool_read_requests')");
                foreach ($rows as $row) {
                    $values[strtolower($row->Variable_name)] = (int) $row->Value;
                }
            }
        } catch (\Throwable) {
            // Monitoring must not prevent a job from running or hide its original exception.
        }

        return $values;
    }

    /** @return array<string,int> */
    public static function differences(array $before, array $after): array
    {
        $delta = [];
        foreach (array_intersect_key($after, $before) as $key => $value) {
            if ($value >= $before[$key]) {
                $delta[$key] = $value - $before[$key];
            }
        }

        return $delta;
    }

    /** Sum counter differences, excluding resets and gaps in monitoring. */
    public static function summarize(iterable $snapshots): array
    {
        $last = [];
        $lastTime = null;
        $reads = $requests = 0;
        $swapIn = $swapOut = null;
        $peakRam = null;
        $peakReads = null;
        $peakTime = null;

        foreach ($snapshots as $snapshot) {
            $current = json_decode((string) $snapshot->meta, true)['activity'] ?? [];
            $time = strtotime($snapshot->captured_at);
            if ($snapshot->ram_used_pct !== null) {
                $peakRam = max($peakRam, (float) $snapshot->ram_used_pct);
            }
            if ($lastTime !== null && $time > $lastTime && $time - $lastTime <= 600) {
                $delta = self::differences($last, $current);
                if (isset($delta['pswpin'], $delta['pswpout'])) {
                    $swapIn += $delta['pswpin'];
                    $swapOut += $delta['pswpout'];
                }
                if (isset($delta['uptime'], $delta['innodb_buffer_pool_reads'], $delta['innodb_buffer_pool_read_requests'])) {
                    $physical = $delta['innodb_buffer_pool_reads'];
                    $reads += $physical;
                    $requests += $delta['innodb_buffer_pool_read_requests'];
                    $perSecond = $physical / ($time - $lastTime);
                    if ($peakReads === null || $perSecond > $peakReads) {
                        $peakReads = $perSecond;
                        $peakTime = substr($snapshot->captured_at, 11, 5);
                    }
                }
            }
            $last = $current;
            $lastTime = $time;
        }

        return [
            'hit_pct' => $requests > 0 && $reads <= $requests ? round(100 * (1 - $reads / $requests), 2) : null,
            'peak_read_rate' => $peakReads !== null ? round($peakReads, 1) : null,
            'peak_time' => $peakTime, 'peak_ram' => $peakRam,
            'swap_in' => $swapIn, 'swap_out' => $swapOut,
        ];
    }
}
