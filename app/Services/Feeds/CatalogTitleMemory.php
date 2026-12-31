<?php

namespace App\Services\Feeds;

use App\Models\FeedProduct;
use App\Services\HomeShowcaseService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

final class CatalogTitleMemory
{
    private const TABLE = 'catalog_title_memories';

    public function __construct(private readonly CatalogTitleHints $hints) {}

    public static function version(string $locale): string
    {
        $language = self::displayLocale($locale);

        return $language.':'.Cache::get(self::versionKey($language), '0');
    }

    private static function versionKey(string $language): string
    {
        return 'titles:version:'.$language;
    }

    public static function displayLocale(string $locale): string
    {
        return $locale === 'ka' && ! config('services.gemini.georgian_titles') ? 'en' : $locale;
    }

    /** @return list<string> */
    public static function translationLocales(): array
    {
        return config('services.gemini.georgian_titles') ? ['ka', 'ru'] : ['ru', 'en'];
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

    /**
     * Overlay published titles without expiring the page, its prices or its variants.
     * Keep one small entry per ordered selection even when the translator runs every few minutes.
     *
     * @param  array<int,array<string,mixed>>  $cards
     * @param  array<int,string>  $deferredTitles  Clean source titles whose dictionary translation was skipped.
     * @return array<int,array<string,mixed>>
     */
    public function withPublishedTitles(array $cards, string $locale, array $deferredTitles = []): array
    {
        $published = $this->publishedTitles($cards, $locale);
        foreach ($published as $index => $title) {
            $cards[$index]['title'] = $title;
        }

        $withdrawn = array_diff_key($deferredTitles, $published);
        if ($withdrawn !== []) {
            $inputs = array_map(static fn (string $title): array => ['title' => $title], $withdrawn);
            foreach (app(FeedEntityLocalizer::class)->localizeCardTitles($inputs, $locale, includePublished: false) as $index => $card) {
                $cards[$index]['title'] = $card['title'];
            }
        }

        return $cards;
    }

    /**
     * @param  array<int,array<string,mixed>>  $cards
     * @return array<int,string>
     */
    public function publishedTitles(array $cards, string $locale): array
    {
        if ($cards === [] || $locale === 'el') {
            return [];
        }

        $language = self::displayLocale($locale);
        $selection = array_map(static fn (array $card): array => [
            $card['feed'], $card['sku'], $card['original_title'] ?? $card['title'],
        ], $cards);
        $key = 'catalog:published:'.$language.':'.hash('sha256', serialize($selection));
        $versionKey = self::versionKey($language);
        $values = Cache::many([$versionKey, $key]);
        $version = $values[$versionKey] ?? '0';
        $cached = $values[$key] ?? null;
        if (($cached['version'] ?? null) !== $version) {
            $cached = ['version' => $version, 'titles' => $this->cardTitles($cards, $language)];
            Cache::put($key, $cached, now()->addHours(6));
        }

        return $cached['titles'];
    }

    /** @param list<string> $reasons */
    public function propose(FeedProduct $product, string $locale, string $title, array $reasons = []): int
    {
        return $this->record($product, $locale, $title, $reasons, null, null);
    }

    public function publishIfMissing(FeedProduct $product, string $locale, string $title, bool $defer = false): bool
    {
        return $this->record($product, $locale, $title, [], null, null, onlyMissing: true, defer: $defer) > 0;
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

    public function publishReviewed(FeedProduct $product, string $locale, string $title, int $revision, bool $defer = false): bool
    {
        return $this->record($product, $locale, $title, [], null, $revision, onlyMissing: true, defer: $defer) > 0;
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

        return $row && $row->source === $product->name && in_array($row->status, ['automatic', 'confirmed'], true) ? $row->title : null;
    }

    public function publishPending(): int
    {
        return DB::transaction(function (): int {
            $published = 0;
            $languages = [];
            $pending = DB::table(self::TABLE)->where('status', 'pending')->whereNotNull('current_key');
            (clone $pending)->lockForUpdate()->chunkById(500, function (Collection $rows) use ($pending, &$published, &$languages): void {
                $sources = FeedProduct::query()->visible()->where('in_stock', true)
                    ->whereIn('sku', $rows->pluck('sku'))->whereIn('feed', $rows->pluck('feed'))
                    ->get(['feed', 'sku', 'name'])->keyBy(fn (FeedProduct $product): string => $product->feed."\0".$product->sku);
                $valid = $stale = [];
                foreach ($rows as $row) {
                    if ($sources->get($row->feed."\0".$row->sku)?->name !== $row->source) {
                        $stale[] = $row->id;

                        continue;
                    }
                    $valid[] = $row->id;
                    $languages[$row->locale] = true;
                }
                if ($stale !== []) {
                    (clone $pending)->whereIn('id', $stale)->update(['current_key' => null, 'updated_at' => now()]);
                }
                if ($valid !== []) {
                    $published += (clone $pending)->whereIn('id', $valid)->update(['status' => 'automatic', 'updated_at' => now()]);
                }
            });
            foreach (array_keys($languages) as $language) {
                $this->invalidateAfterCommit($language);
            }

            return $published;
        }, 3);
    }

    /** @param list<string> $reasons */
    private function record(FeedProduct $product, string $locale, string $title, array $reasons, ?int $editorId, ?int $expectedRevision, bool $onlyMissing = false, bool $defer = false): int
    {
        $title = trim($title);
        if ($title === '' || ! in_array($locale, ['ka', 'ru', 'en'], true)) {
            throw new InvalidArgumentException('Invalid title or locale.');
        }

        return DB::transaction(function () use ($product, $locale, $title, $reasons, $editorId, $expectedRevision, $onlyMissing, $defer): int {
            $fresh = FeedProduct::query()->lockForUpdate()->findOrFail($product->getKey());
            $key = $this->key($fresh, $locale);
            if ($onlyMissing && ($fresh->name !== $product->name || $key !== $this->key($product, $locale)
                || $fresh->brand !== $product->brand || $fresh->model_code !== $product->model_code
                || (array_key_exists('category_path', $product->getAttributes()) && $fresh->category_path !== $product->category_path)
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

            $term = $editorId !== null ? $this->hints->extract($fresh, $locale, $title) : null;

            $id = DB::table(self::TABLE)->insertGetId([
                'feed' => $fresh->feed, 'sku' => $fresh->sku, 'locale' => $locale,
                'current_key' => $key, 'source' => $fresh->name, 'title' => $title,
                'status' => $editorId !== null ? 'confirmed' : ($reasons ? 'review' : ($defer ? 'pending' : 'automatic')),
                'editor_id' => $editorId, 'reasons' => json_encode(array_values(array_unique($reasons)), JSON_THROW_ON_ERROR),
                'brand' => $term ? mb_strtolower(trim($fresh->brand)) : null,
                'term_key' => $term['key'] ?? null, 'term_translation' => $term['translation'] ?? null,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            if ($editorId !== null || (! $reasons && ! $defer) || $previous?->status === 'automatic' || $previous?->status === 'confirmed') {
                $this->invalidateAfterCommit($locale);
            }
            if ($editorId !== null || in_array('manual', $reasons, true)) {
                $productId = (int) $fresh->getKey();
                DB::afterCommit(static fn () => HomeShowcaseService::forgetEditedTitle($productId, $locale));
            }

            return $id;
        });
    }

    private function invalidateAfterCommit(string $locale): void
    {
        DB::afterCommit(static function () use ($locale): void {
            Cache::forever(self::versionKey($locale), bin2hex(random_bytes(8)));
        });
    }

    private function key(FeedProduct $product, string $locale): string
    {
        return self::identity($product->feed, $product->sku, $locale);
    }

    public function hintFor(FeedProduct $product, string $locale = 'ka'): ?string
    {
        return $this->hints->forProduct($product)[$locale] ?? null;
    }

    public function georgianHint(string $category, string $source): ?string
    {
        $key = $this->hints->key($category, $source);

        return $this->hints->consensus([$key])[$key]['ka'] ?? null;
    }
}
