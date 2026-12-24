<?php

namespace App\Services\Feeds;

use App\Models\FeedProduct;
use App\Services\HomeShowcaseService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

final class CatalogTitleMemory
{
    private const TABLE = 'catalog_title_memories';

    public static function version(string $locale): string
    {
        return (string) Cache::get('titles:version:'.$locale, '0');
    }

    public static function identity(string $feed, string $sku, string $locale): string
    {
        return hash('sha256', serialize([$feed, $sku, $locale]));
    }

    /**
     * @param  array<int,array<string,mixed>>  $cards
     * @return array<int,string>
     */
    public function cardTitles(array $cards, string $locale): array
    {
        $keys = [];
        foreach ($cards as $index => $card) {
            if (isset($card['feed'], $card['sku'])) {
                $keys[$index] = self::identity((string) $card['feed'], (string) $card['sku'], $locale);
            }
        }
        if (! $keys) {
            return [];
        }

        $rows = DB::table(self::TABLE)->whereIn('current_key', array_unique($keys))
            ->whereIn('status', ['confirmed', 'automatic'])
            ->get(['current_key', 'source', 'title'])->keyBy('current_key');
        $titles = [];
        foreach ($keys as $index => $key) {
            $row = $rows->get($key);
            $card = $cards[$index];
            if ($row && $row->source === ($card['original_title'] ?? $card['title'] ?? null)) {
                $titles[$index] = $row->title;
            }
        }

        return $titles;
    }

    /** @param list<string> $reasons */
    public function propose(FeedProduct $product, string $locale, string $title, array $reasons = []): int
    {
        return $this->record($product, $locale, $title, $reasons, null, null);
    }

    public function publishIfMissing(FeedProduct $product, string $locale, string $title): bool
    {
        return $this->record($product, $locale, $title, [], null, null, onlyMissing: true) > 0;
    }

    public function archiveOutdated(FeedProduct $product, string $locale, int $revision): bool
    {
        return DB::transaction(function () use ($product, $locale, $revision): bool {
            $fresh = FeedProduct::query()->lockForUpdate()->find($product->getKey());
            if (! $fresh || $fresh->name !== $product->name || $this->key($fresh, $locale) !== $this->key($product, $locale)) {
                return false;
            }
            $row = DB::table(self::TABLE)->where('id', $revision)->where('current_key', $this->key($fresh, $locale))
                ->lockForUpdate()->first();
            if (! $row || $row->source === $fresh->name) {
                return false;
            }
            DB::table(self::TABLE)->where('id', $revision)->update(['current_key' => null]);
            $this->invalidateAfterCommit($locale);

            return true;
        });
    }

    public function publishReviewed(FeedProduct $product, string $locale, string $title, int $revision): bool
    {
        return $this->record($product, $locale, $title, [], null, $revision, onlyMissing: true) > 0;
    }

    /** @param non-empty-list<string> $reasons */
    public function queueIfMissing(FeedProduct $product, string $locale, string $title, array $reasons): bool
    {
        if (! $reasons) {
            throw new InvalidArgumentException('Review requires a reason.');
        }

        return $this->record($product, $locale, $title, $reasons, null, null, onlyMissing: true) > 0;
    }

    public function confirm(FeedProduct $product, string $locale, string $title, int $editorId, ?int $expectedRevision): int
    {
        if ($editorId < 1) {
            throw new InvalidArgumentException('Missing editor.');
        }

        return $this->record($product, $locale, $title, [], $editorId, $expectedRevision);
    }

    public function published(FeedProduct $product, string $locale): ?string
    {
        $row = DB::table(self::TABLE)->where('current_key', $this->key($product, $locale))->first();

        return $row && $row->source === $product->name && $row->status !== 'review' ? $row->title : null;
    }

    /** @param list<string> $reasons */
    private function record(FeedProduct $product, string $locale, string $title, array $reasons, ?int $editorId, ?int $expectedRevision, bool $onlyMissing = false): int
    {
        $title = trim($title);
        if ($title === '' || ! in_array($locale, ['ka', 'ru', 'en'], true)) {
            throw new InvalidArgumentException('Invalid title or locale.');
        }

        return DB::transaction(function () use ($product, $locale, $title, $reasons, $editorId, $expectedRevision, $onlyMissing): int {
            $fresh = FeedProduct::query()->lockForUpdate()->findOrFail($product->getKey());
            $key = $this->key($fresh, $locale);
            if ($onlyMissing && ($fresh->name !== $product->name || $key !== $this->key($product, $locale)
                || $fresh->brand !== $product->brand || $fresh->model_code !== $product->model_code
                || ! $fresh->in_stock || ! $fresh->is_active || $fresh->cascade_hidden)) {
                return 0;
            }
            if ($fresh->name !== $product->name || $key !== $this->key($product, $locale)) {
                throw new RuntimeException('Product source changed. Reload before saving.');
            }

            $previous = DB::table(self::TABLE)->where('current_key', $key)->lockForUpdate()->first();
            if ($onlyMissing) {
                if ($previous?->id !== $expectedRevision || ($previous && ($previous->status !== 'review'
                    || $previous->source !== $fresh->name || $previous->editor_id !== null
                    || in_array('manual', json_decode($previous->reasons, true, flags: JSON_THROW_ON_ERROR), true)))) {
                    return 0;
                }
            } elseif ($editorId !== null) {
                if ($previous?->id !== $expectedRevision) {
                    throw new RuntimeException('Translation changed. Reload before saving.');
                }
            } elseif ($previous) {
                if ($previous->source !== $fresh->name) {
                    $reasons[] = 'source_changed';
                } elseif ($previous->status !== 'automatic' || ($previous->title === $title && $reasons === [])) {
                    return $previous->id;
                }
            }

            if ($previous) {
                DB::table(self::TABLE)->where('id', $previous->id)->update(['current_key' => null]);
            }

            $term = $editorId !== null && $locale === 'ka' ? $this->phrase($fresh, $title) : null;

            $id = DB::table(self::TABLE)->insertGetId([
                'feed' => $fresh->feed, 'sku' => $fresh->sku, 'locale' => $locale,
                'current_key' => $key, 'source' => $fresh->name, 'title' => $title,
                'status' => $editorId !== null ? 'confirmed' : ($reasons ? 'review' : 'automatic'),
                'editor_id' => $editorId, 'reasons' => json_encode(array_values(array_unique($reasons)), JSON_THROW_ON_ERROR),
                'brand' => $term ? mb_strtolower(trim($fresh->brand)) : null,
                'term_key' => $term['key'] ?? null, 'term_translation' => $term['translation'] ?? null,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            if ($editorId !== null || ! $reasons || $previous?->status === 'automatic' || $previous?->status === 'confirmed') {
                $this->invalidateAfterCommit($locale);
            }

            return $id;
        });
    }

    private function invalidateAfterCommit(string $locale): void
    {
        DB::afterCommit(static function () use ($locale): void {
            Cache::forever('titles:version:'.$locale, bin2hex(random_bytes(8)));
            Cache::forget(HomeShowcaseService::BLOCKS_CACHE_PREFIX.$locale);
        });
    }

    private function key(FeedProduct $product, string $locale): string
    {
        return self::identity($product->feed, $product->sku, $locale);
    }

    /** @return array{key:string,translation:string}|null */
    private function phrase(FeedProduct $product, string $title): ?array
    {
        $brand = trim((string) $product->brand);
        $category = trim((string) $product->category_path);
        if ($brand === '' || $category === '') {
            return null;
        }
        $prefix = '~^'.preg_quote($brand, '~').'\s+~iu';
        $source = preg_replace($prefix, '', trim($product->name), 1, $sourceMatches);
        $translation = preg_replace($prefix, '', $title, 1, $targetMatches);
        if (! $sourceMatches || ! $targetMatches
            || ! preg_match('/^[a-zA-Z\p{Greek}]+(?: [a-zA-Z\p{Greek}]+){0,2}$/u', $source)
            || ! preg_match('/^[ა-ჰ]+(?: [ა-ჰ]+){0,3}$/u', $translation)) {
            return null;
        }

        return ['key' => $this->termKey($category, $source), 'translation' => $translation];
    }

    private function termKey(string $category, string $source): string
    {
        return hash('sha256', serialize([trim($category), mb_strtolower(trim($source))]));
    }

    public function hintFor(FeedProduct $product): ?string
    {
        $category = trim((string) $product->category_path);
        $brand = trim((string) $product->brand);
        if ($category === '') {
            return null;
        }
        $source = trim($product->name);
        if ($brand !== '') {
            $source = preg_replace('~^'.preg_quote($brand, '~').'\s+~iu', '', $source, 1);
        }

        return $this->georgianHint($category, $source);
    }

    public function georgianHint(string $category, string $source): ?string
    {
        $evidence = DB::table(self::TABLE)
            ->where('term_key', $this->termKey($category, $source))
            ->whereNotNull('current_key')
            ->where('status', 'confirmed')
            ->get(['brand', 'term_translation']);
        $translations = $evidence->pluck('term_translation')->uniqueStrict();

        return $translations->count() === 1 && $evidence->pluck('brand')->uniqueStrict()->count() >= 3
            ? $translations->first() : null;
    }
}
