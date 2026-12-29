<?php

namespace App\Services\Feeds;

use App\Models\EntityTranslation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class TranslationDictionary
{
    private const TYPES = ['title_prefix', 'color', 'spec', 'category_segment'];

    /**
     * @param  list<string>  $hashes
     * @return array<string, array<string, string>>
     */
    public static function lookup(array $hashes, string $locale): array
    {
        $dictionary = array_fill_keys(self::TYPES, []);
        foreach (array_chunk(array_unique($hashes), 200) as $batch) {
            $keys = [];
            foreach ($batch as $hash) {
                $keys[self::key($locale, $hash)] = $hash;
            }

            $cached = Cache::many(array_keys($keys));
            $missing = [];
            foreach ($keys as $key => $hash) {
                if (! isset($cached[$key])) {
                    $missing[$hash] = [];

                    continue;
                }
                foreach ($cached[$key] as $type => $value) {
                    $dictionary[$type][$hash] = $value;
                }
            }
            if ($missing === []) {
                continue;
            }

            $rows = DB::table('entity_translations')->whereIn('entity_type', self::TYPES)
                ->whereIn('source_hash', array_keys($missing))
                ->get(['entity_type', 'source_hash', 'source_text', 'text_en', 'text_ru', 'text_ka']);
            foreach ($rows as $row) {
                $value = EntityTranslation::resolveForLocale($row, $locale);
                if ($value !== '') {
                    $dictionary[$row->entity_type][$row->source_hash] = $value;
                    $missing[$row->source_hash][$row->entity_type] = $value;
                }
            }

            // One entry per phrase. Missing types must be checked again after 15 minutes.
            $entries = [];
            foreach ($missing as $hash => $translations) {
                $entries[self::key($locale, $hash)] = $translations;
            }
            Cache::putMany($entries, now()->addMinutes(15));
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
                    Cache::forget(self::key($locale, $row['source_hash']));
                }
            }
        });

        return count($rows);
    }

    private static function key(string $locale, string $hash): string
    {
        return "entity_tr:v2:{$locale}:{$hash}";
    }
}
