<?php

namespace App\Services\Feeds;

use App\Models\EntityTranslation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class TranslationDictionary
{
    private const CACHE_TTL = 86400;

    private const TYPES = ['title_prefix', 'color', 'spec', 'category_segment'];

    /**
     * @param  list<string>  $hashes
     * @return array<string, array<string, string>>
     */
    public static function lookup(array $hashes, string $locale): array
    {
        $dictionary = array_fill_keys(self::TYPES, []);
        foreach (array_chunk(array_unique($hashes), 400) as $batch) {
            $keys = [];
            foreach (self::TYPES as $type) {
                foreach ($batch as $hash) {
                    $keys[self::key($type, $locale, $hash)] = [$type, $hash];
                }
            }

            $missing = [];
            $misses = [];
            $cached = Cache::many(array_keys($keys));
            foreach ($keys as $key => [$type, $hash]) {
                $value = $cached[$key] ?? null;
                if ($value === '__MISS__') {
                    continue;
                }
                if (is_string($value) && $value !== '') {
                    $dictionary[$type][$hash] = $value;
                } else {
                    $missing[$hash] = true;
                    $misses[$key] = '__MISS__';
                }
            }
            if ($missing === []) {
                continue;
            }

            $rows = DB::table('entity_translations')->whereIn('entity_type', self::TYPES)
                ->whereIn('source_hash', array_keys($missing))
                ->get(['entity_type', 'source_hash', 'source_text', 'text_en', 'text_ru', 'text_ka']);
            $found = [];
            foreach ($rows as $row) {
                $key = self::key($row->entity_type, $locale, $row->source_hash);
                if (! isset($misses[$key])) {
                    continue;
                }
                $value = EntityTranslation::resolveForLocale($row, $locale);
                if ($value !== '') {
                    $dictionary[$row->entity_type][$row->source_hash] = $value;
                    $found[$key] = $value;
                    unset($misses[$key]);
                }
            }
            if ($found !== []) {
                Cache::putMany($found, self::CACHE_TTL);
            }
            if ($misses !== []) {
                Cache::putMany($misses, now()->addMinutes(15));
            }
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
}
