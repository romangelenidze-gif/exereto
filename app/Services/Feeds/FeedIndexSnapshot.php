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

    public function __construct(
        private readonly string $feed,
        CatalogIndex $index,
        private readonly ?FeedSearchDifferences $differences = null,
    ) {
        $query = (new DocumentsQuery)->setLimit(500)
            ->setFilter(['feed = '.CatalogIndexQuery::meiliQuote($feed)]);

        foreach ($index->documents($query) as $offset => $document) {
            $id = $document['id'] ?? null;
            if ((! is_int($id) && ! is_string($id)) || (int) $id < 1 || (string) (int) $id !== (string) $id
                || ($document['feed'] ?? null) !== $feed || isset($this->remaining[$id])) {
                throw new CatalogIndexSyncFailed("Invalid Meilisearch document for feed {$feed} at offset {$offset}.");
            }

            $this->remaining[$id] = self::fingerprint($document);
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

        $changed = $previous !== self::fingerprint($document);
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

    private static function fingerprint(array $document): string
    {
        // Field order is not significant. Keep list order, scalar types and nulls.
        ksort($document);

        return hash('sha256', json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), true);
    }
}
