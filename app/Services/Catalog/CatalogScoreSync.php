<?php

namespace App\Services\Catalog;

use App\Models\FeedProduct;
use Meilisearch\Client;
use Meilisearch\Contracts\DocumentsQuery;
use Meilisearch\Contracts\TasksQuery;
use Meilisearch\Endpoints\Indexes;
use Meilisearch\Exceptions\ExceptionInterface;
use Psr\Http\Client\ClientExceptionInterface;

final class CatalogScoreSync
{
    private const BATCH_SIZE = 5000;

    public function __construct(private readonly Client $client) {}

    /** @return array{changed:int, read_ms:int, write_ms:int} */
    public function reconcile(CatalogScores $scores, bool $preview = false): array
    {
        $started = hrtime(true);
        try {
            $index = $this->client->index((new FeedProduct)->searchableAs());
            $changes = $this->differences($index, $scores);
            $read = hrtime(true);
            if (! $preview && $changes !== []) {
                $this->publish($index, $changes);
            }

            return [
                'changed' => count($changes),
                'read_ms' => (int) round(($read - $started) / 1e6),
                'write_ms' => (int) round((hrtime(true) - $read) / 1e6),
            ];
        } catch (ExceptionInterface|ClientExceptionInterface $e) {
            // SDK messages may contain the request body or connection details.
            throw new CatalogScoreSyncFailed('Meilisearch score sync failed: '.$e::class);
        }
    }

    /**
     * Compare against the index itself, including retries after SQL already committed.
     * Finish validating all pages before sending partial documents, which are upserts.
     *
     * @return array<int, int>
     */
    private function differences(Indexes $index, CatalogScores $scores): array
    {
        $lastTask = $this->latestTask($index);
        if (in_array($lastTask['status'] ?? null, ['enqueued', 'processing'], true)) {
            $this->waitForSuccess($this->taskUid($lastTask['uid'] ?? null));
        }

        $remaining = $scores->byId();
        $changes = [];
        $offset = 0;
        $query = (new DocumentsQuery)->setFields(['id', 'group_key', 'catalog_score'])->setLimit(self::BATCH_SIZE);
        do {
            $page = $index->getDocuments($query->setOffset($offset));
            if ($page->getTotal() !== $scores->count()) {
                throw new CatalogScoreSyncFailed("Catalog size mismatch: SQL={$scores->count()} Meilisearch={$page->getTotal()}.");
            }
            if ($page->getOffset() !== $offset || ($page->count() === 0 && $remaining !== [])) {
                throw new CatalogScoreSyncFailed("Incomplete Meilisearch page at offset {$offset}.");
            }

            foreach ($page->getResults() as $doc) {
                $id = $doc['id'] ?? null;
                if ((! is_int($id) && ! is_string($id)) || ! isset($remaining[$id]) || empty($doc['group_key'])) {
                    throw new CatalogScoreSyncFailed("Unexpected, duplicate or incomplete Meilisearch document at offset {$offset}.");
                }
                if (($doc['catalog_score'] ?? null) !== $remaining[$id]) {
                    $changes[$id] = $remaining[$id];
                }
                unset($remaining[$id]);
                $offset++;
            }
            unset($page);
        } while ($offset < $scores->count());

        if (($this->latestTask($index)['uid'] ?? null) !== ($lastTask['uid'] ?? null)) {
            throw new CatalogScoreSyncFailed('Meilisearch index changed during score comparison.');
        }

        return $changes;
    }

    /** @return array{uid?:int, status?:string} */
    private function latestTask(Indexes $index): array
    {
        return $index->getTasks((new TasksQuery)->setLimit(1))->getResults()[0] ?? [];
    }

    /** @param array<int, int> $changes */
    private function publish(Indexes $index, array $changes): void
    {
        $uids = [];
        $batch = [];
        foreach ($changes as $id => $score) {
            $batch[] = ['id' => $id, 'catalog_score' => $score];
            if (count($batch) === self::BATCH_SIZE) {
                $uids[] = $this->taskUid($index->updateDocuments($batch, 'id')['taskUid'] ?? null);
                $batch = [];
            }
        }
        if ($batch !== []) {
            $uids[] = $this->taskUid($index->updateDocuments($batch, 'id')['taskUid'] ?? null);
        }

        foreach ($uids as $uid) {
            $this->waitForSuccess($uid);
        }
    }

    private function taskUid(mixed $uid): int
    {
        if (! is_int($uid) || $uid < 0) {
            throw new CatalogScoreSyncFailed('Missing Meilisearch task UID.');
        }

        return $uid;
    }

    private function waitForSuccess(int $uid): void
    {
        $result = $this->client->waitForTask($uid, 180000, 500);
        if (($result['status'] ?? null) !== 'succeeded') {
            throw new CatalogScoreSyncFailed("Meilisearch task {$uid} did not succeed.");
        }
    }
}
