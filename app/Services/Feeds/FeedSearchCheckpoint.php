<?php

namespace App\Services\Feeds;

use App\Models\FeedProduct;
use App\Services\Catalog\CatalogIndexSyncFailed;
use Illuminate\Support\Facades\Storage;

final class FeedSearchCheckpoint
{
    private const MAX_IDS = 4000;

    /** @var array<int,string> */
    private array $previous = [];

    /** @var array<int,string> */
    private array $current = [];

    private int $verifiedAt = 0;

    private bool $validated = false;

    private readonly string $path;

    private readonly string $scope;

    public static function path(string $feed): string
    {
        return 'search-checkpoints/'.hash('sha256', $feed).'.json';
    }

    public function __construct(string $feed)
    {
        $this->path = self::path($feed);
        $this->scope = hash('sha256', serialize([
            $feed, (new FeedProduct)->searchableAs(), config('scout.meilisearch.host'),
            config('home_categories.tiles'), config('home_categories.excluded_tops'),
            array_map(static fn (string $file): string => hash_file('sha256', app_path($file)), [
                'Models/FeedProduct.php', 'Services/Catalog/ContextualFilterTaxonomy.php',
                'Services/Feeds/ColorNormalizer.php', 'Services/Feeds/FeedText.php',
                'Services/Feeds/FeedSearchCheckpoint.php',
            ]),
        ]));
        $disk = Storage::disk('local');
        if (! $disk->exists($this->path)) {
            return;
        }

        // Consume before the first write. An interrupted or failed run must retry against the full index.
        $raw = $disk->get($this->path);
        if (! $disk->delete($this->path)) {
            throw new CatalogIndexSyncFailed('Cannot invalidate search checkpoint.');
        }
        $saved = json_decode($raw ?? '', true);
        if (! is_array($saved['rows'] ?? null) || ($saved['scope'] ?? '') !== $this->scope) {
            return;
        }
        $checksum = $saved['checksum'] ?? null;
        unset($saved['checksum']);
        if ($checksum !== hash('sha256', serialize($saved))) {
            return;
        }
        $this->previous = $saved['rows'];
        $this->verifiedAt = $saved['verified_at'];
        $this->validated = $saved['validated'];
    }

    /** @param array<string,mixed> $context */
    public function remember(FeedProduct $product, array $context): void
    {
        $attributes = $product->getAttributes();
        if (! isset($attributes['color_family'])) {
            unset($attributes['color_family']);
        }
        $this->current[$product->getKey()] = hash('sha256', serialize([
            $attributes, $context['title_en'], $context['title_ru'], $context['title_ka'],
            $context['category_keywords'], $context['color_keywords'], $context['category_slugs'],
        ]));
    }

    public function expectedCount(): int
    {
        return count($this->previous);
    }

    public function canSelect(): bool
    {
        return $this->validated && $this->verifiedAt > now()->subDays(7)->timestamp
            && $this->verifiedAt <= now()->timestamp && $this->previous !== [];
    }

    /** @return list<int> */
    private function candidates(): array
    {
        return array_keys(array_diff_assoc($this->current, $this->previous) + array_diff_key($this->previous, $this->current));
    }

    /** @return list<int>|null Null requests a full comparison. */
    public function selection(): ?array
    {
        $ids = $this->candidates();

        if (count($ids) > self::MAX_IDS) {
            $this->current = [];

            return null;
        }

        return $ids;
    }

    public function skipped(): int
    {
        return count($this->current) - count(array_diff_assoc($this->current, $this->previous));
    }

    /** @param list<int> $actual
     * @return array{mode:string,candidates:int,missed:?int,saved:bool}
     */
    public function finish(array $actual, bool $selective): array
    {
        $ids = $this->candidates();
        $missed = $selective || $this->verifiedAt === 0 ? null : count(array_diff($actual, $ids));
        $state = [
            'scope' => $this->scope, 'rows' => $this->current,
            'verified_at' => $selective ? $this->verifiedAt : now()->timestamp,
            'validated' => $selective || $missed === 0,
        ];
        $state['checksum'] = hash('sha256', serialize($state));
        $saved = Storage::disk('local')->put($this->path, json_encode($state, JSON_THROW_ON_ERROR));

        return [
            'mode' => $selective ? 'delta' : ($missed === null ? 'baseline' : 'verify'),
            'candidates' => count($ids), 'missed' => $missed, 'saved' => $saved,
        ];
    }
}
