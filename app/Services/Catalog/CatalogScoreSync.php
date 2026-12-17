<?php

namespace App\Services\Catalog;

use Meilisearch\Contracts\DocumentsQuery;
use Meilisearch\Exceptions\ExceptionInterface;
use Psr\Http\Client\ClientExceptionInterface;

final class CatalogScoreSync
{
    private const BATCH_SIZE = 5000;

    public function __construct(private readonly CatalogIndex $index) {}

    /** @return array{changed:int, read_ms:int, write_ms:int} */
    public function reconcile(CatalogScores $scores, bool $preview = false): array
    {
        $started = hrtime(true);
        try {
            $changes = $this->differences($scores);
            $read = hrtime(true);
            if (! $preview && $changes !== []) {
                $this->publish($changes);
            }

            return [
                'changed' => count($changes),
                'read_ms' => (int) round(($read - $started) / 1e6),
                'write_ms' => (int) round((hrtime(true) - $read) / 1e6),
            ];
        } catch (ExceptionInterface|ClientExceptionInterface $e) {
            // SDK messages may contain the request body or connection details.
            throw new CatalogIndexSyncFailed('Meilisearch score sync failed: '.$e::class);
        }
    }

    /**
     * Compare against the index itself, including retries after SQL already committed.
     * Finish validating all pages before sending partial documents, which are upserts.
     *
     * @return array<int, int>
     */
    private function differences(CatalogScores $scores): array
    {
        $remaining = $scores->byId();
        $changes = [];
        $query = (new DocumentsQuery)->setFields(['id', 'group_key', 'catalog_score'])->setLimit(self::BATCH_SIZE);
        foreach ($this->index->documents($query, $scores->count()) as $offset => $doc) {
            $id = $doc['id'] ?? null;
            if ((! is_int($id) && ! is_string($id)) || ! isset($remaining[$id]) || empty($doc['group_key'])) {
                throw new CatalogIndexSyncFailed("Unexpected, duplicate or incomplete Meilisearch document at offset {$offset}.");
            }
            if (($doc['catalog_score'] ?? null) !== $remaining[$id]) {
                $changes[$id] = $remaining[$id];
            }
            unset($remaining[$id]);
        }

        return $changes;
    }

    /** @param array<int, int> $changes */
    private function publish(array $changes): void
    {
        $uids = [];
        $batch = [];
        foreach ($changes as $id => $score) {
            $batch[] = ['id' => $id, 'catalog_score' => $score];
            if (count($batch) === self::BATCH_SIZE) {
                $uids[] = $this->index->update($batch);
                $batch = [];
            }
        }
        if ($batch !== []) {
            $uids[] = $this->index->update($batch);
        }

        foreach ($uids as $uid) {
            $this->index->waitForSuccess($uid, timeoutSeconds: 600);
        }
    }
}
