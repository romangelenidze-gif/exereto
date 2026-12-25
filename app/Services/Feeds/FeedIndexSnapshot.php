<?php

namespace App\Services\Feeds;

use App\Models\FeedProduct;
use App\Services\Catalog\CatalogIndex;
use App\Services\Catalog\CatalogIndexQuery;
use App\Services\Catalog\CatalogIndexSyncFailed;
use Illuminate\Database\Eloquent\Builder;
use Meilisearch\Contracts\DocumentsQuery;

final class FeedIndexSnapshot
{
    /** @var array<int, string> Only binary fingerprints survive each page. */
    private array $remaining = [];

    private int $sizeOrderOnly = 0;

    /** @param list<int>|null $ids */
    public function __construct(
        private readonly string $feed,
        CatalogIndex $index,
        private readonly ?FeedSearchDifferences $differences = null,
        ?array $ids = null,
    ) {
        if ($ids === []) {
            return;
        }
        $filters = ['feed = '.CatalogIndexQuery::meiliQuote($feed)];
        $allowed = null;
        if ($ids !== null) {
            $filters[] = 'id IN ['.implode(',', $ids).']';
            $allowed = array_fill_keys($ids, true);
        }
        $query = (new DocumentsQuery)->setLimit(500)->setFilter($filters);

        foreach ($index->documents($query) as $offset => $document) {
            $id = $document['id'] ?? null;
            if ((! is_int($id) && ! is_string($id)) || (int) $id < 1 || (string) (int) $id !== (string) $id
                || ($document['feed'] ?? null) !== $feed || isset($this->remaining[$id])
                || ($allowed !== null && ! isset($allowed[$id]))) {
                throw new CatalogIndexSyncFailed("Invalid Meilisearch document for feed {$feed} at offset {$offset}.");
            }

            $order = self::normalizeSizeOrder($document);
            $this->remaining[$id] = self::fingerprint($document).$order;
            $this->differences?->remember($document);
        }
    }

    /** @return 'created'|'changed'|'unchanged' */
    public function compare(array $document): string
    {
        $id = $document['id'];
        $previous = $this->remaining[$id] ?? null;
        if ($previous === null) {
            return 'created';
        }
        unset($this->remaining[$id]);

        $order = self::normalizeSizeOrder($document);
        $fingerprint = self::fingerprint($document);
        $changed = ! str_starts_with($previous, $fingerprint);
        if (! $changed && $previous !== $fingerprint.$order) {
            $this->sizeOrderOnly++;
        }
        $this->differences?->compare($document, $changed);

        return $changed ? 'changed' : 'unchanged';
    }

    /** @return list<int> Only confirmed inactive or hidden rows of this feed may be removed. */
    public function removalIds(): array
    {
        $ids = array_keys($this->remaining);
        foreach (array_chunk($ids, 1000) as $batch) {
            $confirmed = FeedProduct::query()->where('feed', $this->feed)->whereKey($batch)
                ->where(static fn (Builder $query) => $query->where('is_active', false)->orWhere('cascade_hidden', true))
                ->count();
            if ($confirmed !== count($batch)) {
                throw new CatalogIndexSyncFailed("Unconfirmed Meilisearch removals for feed {$this->feed}.");
            }
        }

        return $ids;
    }

    public function sizeOrderOnly(): int
    {
        return $this->sizeOrderOnly;
    }

    /** Normalize only the comparison copy. The original order digest is for diagnostics. */
    private static function normalizeSizeOrder(array &$document): string
    {
        $sizes = $document['sizes_list'] ?? null;
        if (! is_array($sizes) || ! array_is_list($sizes) || count($sizes) < 2) {
            return '';
        }

        sort($document['sizes_list'], SORT_STRING);

        return $sizes === $document['sizes_list'] ? '' : hash('xxh3', json_encode($sizes, JSON_THROW_ON_ERROR), true);
    }

    private static function fingerprint(array $document): string
    {
        // Field order is not significant. Keep list order, scalar types and nulls.
        ksort($document);

        return hash('sha256', json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), true);
    }
}
