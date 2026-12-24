<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class LlmStatistics
{
    /** @return array<string,array<string,int>> */
    public static function catalogTitles(): array
    {
        if (! Schema::hasTable('catalog_title_memories')) {
            return [];
        }
        $counts = [];
        $rows = DB::table('catalog_title_memories')->whereNotNull('current_key')
            ->whereIn('locale', ['ka', 'ru'])->groupBy('locale', 'status')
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
