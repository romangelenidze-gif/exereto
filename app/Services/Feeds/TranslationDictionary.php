<?php

namespace App\Services\Feeds;

use App\Models\EntityTranslation;
use App\Services\Catalog\CatalogCache;
use Illuminate\Cache\RedisStore;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Redis\Connections\PredisConnection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class TranslationDictionary
{
    private const TYPES = ['title_prefix', 'color', 'spec', 'category_segment'];

    private const CACHE_SECONDS = 900;

    private const CACHE_READ_BATCH = 800;

    private const SQL_BATCH = 200;

    /**
     * @param  list<string>  $hashes
     * @return array<string, array<string, string>>
     */
    public static function lookup(array $hashes, string $locale): array
    {
        return self::lookupMany([$locale => $hashes])[$locale];
    }

    /**
     * @param  array<string,list<string>>  $byLocale
     * @return array<string,array<string,array<string,string>>>
     */
    public static function lookupMany(array $byLocale): array
    {
        $profile = app()->bound('request') && request()->attributes->has('catalog_ms')
            && request()->headers->has('X-Exereto-Probe');
        $requested = [];
        $dictionaries = [];
        foreach ($byLocale as $locale => $hashes) {
            $dictionaries[$locale] = array_fill_keys(self::TYPES, []);
            foreach ($hashes as $hash) {
                $requested[$hash][$locale] = true;
            }
        }
        foreach (array_chunk(array_keys($requested), self::CACHE_READ_BATCH) as $batch) {
            $keys = [];
            foreach ($batch as $hash) {
                $keys[self::key($hash)] = $hash;
            }

            $start = hrtime(true);
            $cached = Cache::many(array_keys($keys));
            if ($profile) {
                CatalogCache::record('dictionary_read', $start);
            }
            $uncached = array_filter($keys, static fn (string $key): bool => ! isset($cached[$key]), ARRAY_FILTER_USE_KEY);
            foreach (array_chunk($uncached, self::SQL_BATCH, preserve_keys: true) as $hashes) {
                $missing = array_fill_keys(array_keys($hashes), []);
                $start = hrtime(true);
                $rows = DB::table('entity_translations')->whereIn('entity_type', self::TYPES)
                    ->whereIn('source_hash', $hashes)
                    ->get(['entity_type', 'source_hash', 'source_text', 'text_en', 'text_ru', 'text_ka']);
                if ($profile) {
                    CatalogCache::record('dictionary_sql', $start);
                }
                foreach ($rows as $row) {
                    $missing[self::key($row->source_hash)][$row->entity_type] = [
                        'source_text' => $row->source_text, 'text_en' => $row->text_en,
                        'text_ru' => $row->text_ru, 'text_ka' => $row->text_ka,
                    ];
                }
                $start = hrtime(true);
                self::cacheRows($missing);
                if ($profile) {
                    CatalogCache::record('dictionary_write', $start);
                }
                $cached = array_replace($cached, $missing);
            }
            foreach ($keys as $key => $hash) {
                foreach ($cached[$key] as $type => $row) {
                    foreach (array_keys($requested[$hash]) as $locale) {
                        $value = EntityTranslation::resolveForLocale((object) $row, $locale);
                        if ($value !== '') {
                            $dictionaries[$locale][$type][$hash] = $value;
                        }
                    }
                }
            }
        }

        return $dictionaries;
    }

    /**
     * Pipeline independent SETEX writes using the same array encoding as RedisStore.
     * Cluster connections and other drivers retain Laravel's own batching rules.
     *
     * @param  array<string,array<string,array<string,?string>>>  $values
     */
    private static function cacheRows(array $values): void
    {
        if (count($values) === 1) {
            $key = array_key_first($values);
            Cache::put($key, $values[$key], self::CACHE_SECONDS);

            return;
        }

        $store = Cache::getStore();
        $connection = $store instanceof RedisStore ? $store->connection() : null;
        if ($connection === null || ! in_array($connection::class, [PhpRedisConnection::class, PredisConnection::class], true)) {
            Cache::putMany($values, self::CACHE_SECONDS);

            return;
        }

        $prefix = $store->getPrefix();
        $native = $connection instanceof PhpRedisConnection && $connection->serialized();
        $connection->pipeline(static function (object $pipeline) use ($values, $prefix, $native): void {
            foreach ($values as $key => $value) {
                $pipeline->setex($prefix.$key, self::CACHE_SECONDS, $native ? $value : serialize($value));
            }
        });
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
            foreach (array_unique(array_column($rows, 'source_hash')) as $hash) {
                Cache::forget(self::key($hash));
            }
        });

        return count($rows);
    }

    private static function key(string $hash): string
    {
        return "entity_tr:v3:{$hash}";
    }
}
