<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

final class MessengerDiagnostics
{
    private const STAGES = ['webhook', 'filter', 'dispatch', 'worker', 'graph'];

    public static function record(string $stage, string $status): void
    {
        if (config('services.messenger.mode') === 'test') {
            Cache::put('messenger.diagnostics.'.$stage, now()->utc()->format('H:i:s.v').' UTC '.$status, 900);
        }
    }

    /** @return array<string,string> */
    public static function report(): array
    {
        $report = [];
        foreach (self::STAGES as $stage) {
            $report[$stage] = Cache::get('messenger.diagnostics.'.$stage, '-');
        }

        return $report;
    }
}
