<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class LlmStatistics
{
    private const TITLE_BATCHES = 'translations:rotation:batches:v1';

    /** Called under the shared translation pilot lock. */
    public static function recordTitleBatch(string $feed, int $attempts, int $dictionary, int $gemini, int $queued, bool $completed, array $languages = []): void
    {
        $batches = self::recentTitleBatches();
        $time = now()->timestamp;
        $batches[] = compact('feed', 'time', 'attempts', 'dictionary', 'gemini', 'queued', 'completed', 'languages');
        Cache::put(self::TITLE_BATCHES, array_values($batches), 7 * 86400);
    }

    /** @return array<int,array{feed:string,time:int,attempts:int,dictionary:int,gemini:int,queued:int,completed:bool,languages?:array<string,array{published:int,queued:int}>}> */
    private static function recentTitleBatches(int $days = 7): array
    {
        $cutoff = now()->timestamp - $days * 86400;

        return array_filter(Cache::get(self::TITLE_BATCHES, []), static fn (array $batch): bool => $batch['time'] > $cutoff);
    }

    /** @return array<string,array{runs:int,errors:int,attempts:int,dictionary:int,gemini:int,queued:int,last:string,completed:bool,percent:?float,languages?:array<string,array{published:int,queued:int}>}> */
    public static function titleBatches(int $days = 1): array
    {
        $totals = [];
        foreach (self::recentTitleBatches($days) as $batch) {
            $feed = $batch['feed'];
            $row = $totals[$feed] ?? ['runs' => 0, 'errors' => 0, 'attempts' => 0, 'dictionary' => 0, 'gemini' => 0, 'queued' => 0];
            $row['runs']++;
            foreach ($batch['languages'] ?? [] as $language => $counts) {
                foreach (['published', 'queued'] as $metric) {
                    $row['languages'][$language][$metric] = ($row['languages'][$language][$metric] ?? 0) + $counts[$metric];
                }
            }
            $row['errors'] += (int) ! $batch['completed'];
            foreach (['attempts', 'dictionary', 'gemini', 'queued'] as $field) {
                $row[$field] += $batch[$field];
            }
            $row['last'] = gmdate('d.m H:i', $batch['time']);
            $row['completed'] = $batch['completed'];
            $published = $row['dictionary'] + $row['gemini'];
            $total = $published + $row['queued'];
            $row['percent'] = $total ? round(100 * $published / $total, 1) : null;
            $totals[$feed] = $row;
        }

        return $totals;
    }

    /** @return array<string,array<string,int>> */
    public static function catalogTitles(): array
    {
        if (! Schema::hasTable('catalog_title_memories')) {
            return [];
        }
        $counts = [];
        $rows = DB::table('catalog_title_memories')->whereNotNull('current_key')
            ->whereIn('locale', ['ka', 'ru', 'en'])->groupBy('locale', 'status')
            ->selectRaw('locale, status, COUNT(*) AS total')->get();
        foreach ($rows as $row) {
            $counts[$row->locale][$row->status] = (int) $row->total;
        }

        return $counts;
    }

    /** @return array{total: int, last_24h: int, last_7d: int, last_at: ?string}|null */
    public static function translations(): ?array
    {
        if (! Schema::hasTable('entity_translations')) {
            return null;
        }

        $now = now()->toImmutable();
        $row = DB::table('entity_translations')
            ->selectRaw('COUNT(*) AS total, MAX(updated_at) AS last_at')
            ->selectRaw('COUNT(CASE WHEN updated_at >= ? THEN 1 END) AS last_24h', [$now->subDay()])
            ->selectRaw('COUNT(CASE WHEN updated_at >= ? THEN 1 END) AS last_7d', [$now->subDays(7)])
            ->first();

        return [
            'total' => (int) $row->total,
            'last_24h' => (int) $row->last_24h,
            'last_7d' => (int) $row->last_7d,
            'last_at' => $row->last_at,
        ];
    }

    /** @return array{total: int, matched: int, last_at: ?string}|null */
    public static function trends(): ?array
    {
        if (! Schema::hasTable('showcase_trend_rules')) {
            return null;
        }

        $row = DB::table('showcase_trend_rules')
            ->where('source', 'llm')
            ->selectRaw('COUNT(*) AS total, MAX(updated_at) AS last_at')
            ->selectRaw('COUNT(CASE WHEN matched_count > 0 THEN 1 END) AS matched')
            ->first();

        return [
            'total' => (int) $row->total,
            'matched' => (int) $row->matched,
            'last_at' => $row->last_at,
        ];
    }
}
