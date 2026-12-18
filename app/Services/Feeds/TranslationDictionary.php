<?php

namespace App\Services\Feeds;

use App\Models\EntityTranslation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class TranslationDictionary
{
    private const CACHE_TTL = 86400;

    /**
     * @param  list<string>  $hashes
     * @return array<string, array<string, string>>
     */
    public static function lookup(array $hashes, string $locale): array
    {
        $dictionary = [];
        foreach (['title_prefix', 'color', 'spec', 'category_segment'] as $type) {
            $dictionary[$type] = self::getMap($type, $hashes, $locale);
        }

        return $dictionary;
    }

    /** @param array<array-key, array{entity_type: string, source_hash: string, source_text: string, text_en: ?string, text_ru: ?string, text_ka: ?string, created_at: \DateTimeInterface, updated_at: \DateTimeInterface}> $rows */
    public static function store(array $rows): int
    {
        if ($rows === []) {
            return 0;
        }

        DB::table('entity_translations')->upsert(
            array_values($rows),
            ['entity_type', 'source_hash'],
            ['text_en', 'text_ru', 'text_ka', 'updated_at']
        );

        DB::afterCommit(static function () use ($rows): void {
            foreach ($rows as $row) {
                foreach (['en', 'ru', 'ka'] as $locale) {
                    Cache::forget(self::key($row['entity_type'], $locale, $row['source_hash']));
                }
            }
        });

        return count($rows);
    }

    private static function key(string $entityType, string $locale, string $hash): string
    {
        return "entity_tr:{$entityType}:{$locale}:{$hash}";
    }

    /**
     * @param  string[]  $hashes
     * @return array<string, string>
     */
    private static function getMap(string $entityType, array $hashes, string $locale): array
    {
        if ($hashes === []) {
            return [];
        }

        $hashes = array_values(array_unique($hashes));
        $keys = [];
        foreach ($hashes as $h) {
            $keys[$h] = self::key($entityType, $locale, $h);
        }

        $cachedValues = Cache::many(array_values($keys));

        $out = [];
        $missing = [];

        foreach ($hashes as $h) {
            $cached = $cachedValues[$keys[$h]] ?? null;
            if ($cached === '__MISS__') {
                continue;
            }
            if (is_string($cached) && $cached !== '') {
                $out[$h] = $cached;
            } else {
                $missing[] = $h;
            }
        }

        if ($missing !== []) {
            $rows = EntityTranslation::query()
                ->where('entity_type', $entityType)
                ->whereIn('source_hash', $missing)
                ->get();

            $foundHashes = [];
            $toPut = [];

            foreach ($rows as $row) {
                $val = $row->forLocale($locale);
                if (is_string($val) && $val !== '') {
                    $out[$row->source_hash] = $val;
                    $toPut[$keys[$row->source_hash]] = $val;
                    $foundHashes[$row->source_hash] = true;
                }
            }

            if ($toPut !== []) {
                Cache::putMany($toPut, self::CACHE_TTL);
            }

            // Кэшируем отсутствие перевода на 15 минут, чтобы не дергать MySQL на каждый клик
            $missesToPut = [];
            foreach ($missing as $h) {
                if (! isset($foundHashes[$h])) {
                    $missesToPut[$keys[$h]] = '__MISS__';
                }
            }

            if ($missesToPut !== []) {
                Cache::putMany($missesToPut, now()->addMinutes(15));
            }
        }

        return $out;
    }
}
