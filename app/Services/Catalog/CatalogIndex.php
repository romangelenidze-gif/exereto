<?php

namespace App\Services\Catalog;

use App\Models\FeedProduct;
use Generator;
use Meilisearch\Client;
use Meilisearch\Contracts\DocumentsQuery;
use Meilisearch\Contracts\TasksQuery;
use Meilisearch\Endpoints\Indexes;
use Meilisearch\Exceptions\TimeOutException;

final class CatalogIndex
{
    private readonly Indexes $index;

    public function __construct(private readonly Client $client)
    {
        $this->index = $client->index((new FeedProduct)->searchableAs());
    }

    public function feedCount(string $feed): int
    {
        $query = (new DocumentsQuery)->setFilter(['feed = '.CatalogIndexQuery::meiliQuote($feed)])
            ->setFields(['id'])->setLimit(1);

        return $this->index->getDocuments($query)->getTotal();
    }

    /**
     * Read raw documents without search ranking or distinct grouping. Callers must
     * consume the whole scan before writing, as mutations can shift page offsets.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function documents(DocumentsQuery $query, ?int $expectedTotal = null): Generator
    {
        $lastTask = $this->latestTask();
        if (in_array($lastTask['status'] ?? null, ['enqueued', 'processing'], true)) {
            $this->waitForSuccess($this->taskUid($lastTask['uid'] ?? null));
        }

        $offset = 0;
        do {
            $page = $this->index->getDocuments($query->setOffset($offset));
            $expectedTotal ??= $page->getTotal();
            if ($page->getTotal() !== $expectedTotal) {
                throw new CatalogIndexSyncFailed("Catalog size mismatch: expected={$expectedTotal} Meilisearch={$page->getTotal()}.");
            }
            if ($page->getOffset() !== $offset || $offset + $page->count() > $expectedTotal
                || ($page->count() === 0 && $offset < $expectedTotal)) {
                throw new CatalogIndexSyncFailed("Incomplete Meilisearch page at offset {$offset}.");
            }

            foreach ($page->getResults() as $doc) {
                yield $offset++ => $doc;
            }
            unset($page);
        } while ($offset < $expectedTotal);

        if (($this->latestTask()['uid'] ?? null) !== ($lastTask['uid'] ?? null)) {
            throw new CatalogIndexSyncFailed('Meilisearch index changed during comparison.');
        }
    }

    /** @return array{uid?:int, status?:string} */
    private function latestTask(): array
    {
        return $this->index->getTasks((new TasksQuery)->setLimit(1))->getResults()[0] ?? [];
    }

    public function replace(array $documents): int
    {
        return $this->taskUid($this->index->addDocuments($documents, 'id')['taskUid'] ?? null);
    }

    public function update(array $documents): int
    {
        return $this->taskUid($this->index->updateDocuments($documents, 'id')['taskUid'] ?? null);
    }

    /** @param list<int> $ids */
    public function delete(array $ids): int
    {
        return $this->taskUid($this->index->deleteDocuments($ids)['taskUid'] ?? null);
    }

    private function taskUid(mixed $uid): int
    {
        if (! is_int($uid) || $uid < 0) {
            throw new CatalogIndexSyncFailed('Missing Meilisearch task UID.');
        }

        return $uid;
    }

    public function waitForSuccess(int $uid, int $timeoutSeconds = 180): void
    {
        try {
            $result = $this->client->waitForTask($uid, $timeoutSeconds * 1000, 500);
        } catch (TimeOutException) {
            throw new CatalogIndexSyncFailed("Meilisearch task {$uid}: timeout after {$timeoutSeconds}s, status unknown.");
        }
        if (($result['status'] ?? null) !== 'succeeded') {
            throw new CatalogIndexSyncFailed("Meilisearch task {$uid} did not succeed.");
        }
    }
}
