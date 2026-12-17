<?php

namespace Tests\Feature;

use App\Models\FeedProduct;
use App\Services\Catalog\CatalogIndexSyncFailed;
use App\Services\Catalog\CatalogRankerService;
use App\Services\Catalog\CatalogScores;
use App\Services\Catalog\CatalogScoreSync;
use App\Services\HomeShowcaseService;
use App\Services\HomeTrendSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Meilisearch\Client;
use Meilisearch\Contracts\DocumentsQuery;
use Meilisearch\Contracts\DocumentsResults;
use Meilisearch\Contracts\TasksResults;
use Meilisearch\Endpoints\Indexes;
use Meilisearch\Exceptions\CommunicationException;
use Meilisearch\Exceptions\TimeOutException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CatalogScoreSyncTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private Indexes $index;

    protected function setUp(): void
    {
        parent::setUp();
        config(['scout.driver' => 'meilisearch', 'scout.prefix' => 'test_']);
        $this->index = $this->createMock(Indexes::class);
        $this->client = $this->createMock(Client::class);
        $this->client->method('index')->with((new FeedProduct)->searchableAs())->willReturn($this->index);
        $this->app->instance(Client::class, $this->client);
    }

    private function product(): void
    {
        DB::table('feed_products')->insert([
            'id' => 42, 'feed' => 'demo', 'sku' => 'test', 'name' => 'Sample', 'price' => 10,
            'deep_link' => 'https://example.test', 'search_text' => 'sample', 'in_stock' => false,
        ]);
    }

    private function page(array $rows, int $offset = 0, ?int $total = null): DocumentsResults
    {
        return new DocumentsResults([
            'offset' => $offset, 'limit' => 5000, 'total' => $total ?? count($rows), 'results' => $rows,
        ]);
    }

    public function test_preview_compares_without_publishing_or_changing_sql(): void
    {
        $this->product();
        $this->mock(HomeShowcaseService::class)->shouldNotReceive('rebuild');
        $this->index->expects($this->once())->method('getDocuments')
            ->willReturn($this->page([['id' => 42, 'group_key' => 'demo:test', 'catalog_score' => 100000]]));
        $this->index->expects($this->never())->method('updateDocuments');
        $this->artisan('showcase:rebuild --check-meili')->assertExitCode(2);
        $this->artisan('showcase:rebuild --preview-rank --check-meili')
            ->expectsOutputToContain('Meilisearch: checked=1 would_update=1 read_ms=')
            ->assertSuccessful();
        $this->assertSame(100000, DB::table('feed_products')->value('catalog_score'));
    }

    public function test_slow_ranking_waits_for_the_same_task_and_reports_a_safe_timeout(): void
    {
        $this->product();
        $this->mock(HomeShowcaseService::class)->shouldNotReceive('rebuild');
        $this->index->method('getDocuments')->willReturn($this->page([['id' => 42, 'group_key' => 'demo:test']]));
        $this->index->expects($this->once())->method('updateDocuments')->willReturn(['taskUid' => 14868]);
        $this->client->expects($this->once())->method('waitForTask')->with(14868, 600000, 500)
            ->willThrowException(new TimeOutException('sensitive request'));
        $this->artisan('showcase:rebuild')->expectsOutputToContain('task 14868: timeout after 600s')
            ->doesntExpectOutputToContain('sensitive request')->assertFailed();
        $this->assertTrue(CatalogRankerService::rankingDue());
    }

    public function test_retry_repairs_failed_index_write_even_after_sql_commit(): void
    {
        $this->product();
        $this->mock(HomeShowcaseService::class)->shouldNotReceive('rebuild');
        $this->index->method('getDocuments')->willReturn($this->page([['id' => 42, 'group_key' => 'demo:test']]));
        $this->index->expects($this->exactly(2))->method('updateDocuments')->with($this->callback(
            static fn (array $docs): bool => $docs === [['id' => 42, 'catalog_score' => DB::table('feed_products')->value('catalog_score')]]
        ), 'id')->willReturn(['taskUid' => 0], ['taskUid' => 1]);
        $this->client->expects($this->exactly(2))->method('waitForTask')
            ->willReturn(['status' => 'failed'], ['status' => 'succeeded']);

        Cache::put(CatalogRankerService::ALT_CANDIDATES_CACHE_KEY, ['previous']);
        $this->artisan('showcase:rebuild --no-warm')->expectsOutputToContain('task 0 did not succeed')->assertFailed();
        $this->assertTrue(CatalogRankerService::rankingDue());
        $this->assertSame(['previous'], Cache::get(CatalogRankerService::ALT_CANDIDATES_CACHE_KEY));
        $this->assertNotSame(100000, DB::table('feed_products')->value('catalog_score'));
        $result = app(CatalogRankerService::class)->recomputeAndSync();
        $this->assertSame(0, $result['updated_db']);
        $this->assertSame(1, $result['updated_meili']);
        $this->assertFalse(CatalogRankerService::rankingDue());
    }

    public function test_ranking_is_reused_until_the_next_trend_period_unless_alternatives_are_lost(): void
    {
        config(['scout.driver' => 'null']);
        $this->product();
        $ranker = app(CatalogRankerService::class);
        $this->travelTo('2026-12-01 05:00:00 UTC');
        $this->assertTrue(CatalogRankerService::rankingDue());
        $ranker->recomputeAndSync();
        $this->travelTo('2026-12-14 23:59:59 UTC');
        $this->assertFalse(CatalogRankerService::rankingDue());
        $this->travelTo('2026-12-15 00:00:00 UTC');
        $this->assertTrue(CatalogRankerService::rankingDue());
        $ranker->recomputeAndSync();
        $this->travelTo('2026-12-31 23:59:59 UTC');
        $this->assertFalse(CatalogRankerService::rankingDue());
        $this->travelTo('2027-01-01 00:00:00 UTC');
        $this->assertTrue(CatalogRankerService::rankingDue());
        $ranker->recomputeAndSync();
        Cache::forget(CatalogRankerService::ALT_CANDIDATES_CACHE_KEY);
        $this->assertTrue(CatalogRankerService::rankingDue());
    }

    public function test_only_different_scores_are_sent_and_matching_index_gets_no_writes(): void
    {
        $scores = new CatalogScores;
        $scores->add(3, 10, 11, 0, null);
        $scores->add(91, 12, 12, 0, null);
        $first = ['id' => 3, 'group_key' => 'same', 'catalog_score' => 11];
        $second = ['id' => '91', 'group_key' => 'same', 'catalog_score' => 12];
        $this->index->method('getDocuments')->willReturn(
            $this->page([['catalog_score' => 0] + $second, $first]),
            $this->page([$first, $second])
        );
        $this->index->expects($this->once())->method('updateDocuments')
            ->with([['id' => 91, 'catalog_score' => 12]], 'id')->willReturn(['taskUid' => 55]);
        $this->client->expects($this->once())->method('waitForTask')->with(55)->willReturn(['status' => 'succeeded']);
        $sync = app(CatalogScoreSync::class);
        $this->assertSame(1, $sync->reconcile($scores)['changed']);
        $this->assertSame(0, $sync->reconcile($scores)['changed']);
    }

    public function test_reads_all_pages_before_writing_and_checks_earlier_tasks(): void
    {
        $scores = new CatalogScores;
        $rows = [];
        foreach (range(1, 5001) as $id) {
            $scores->add($id, 1, 2, 0, null);
            $rows[] = ['id' => $id, 'group_key' => 'demo:'.$id, 'catalog_score' => 1];
        }
        $offset = 0;
        $this->index->expects($this->exactly(2))->method('getDocuments')->willReturnCallback(
            function (DocumentsQuery $query) use ($rows, &$offset): DocumentsResults {
                $this->assertSame($offset, $query->toArray()['offset']);
                $this->assertSame(['id', 'group_key', 'catalog_score'], $query->toArray()['fields']);
                $batch = array_slice($rows, $offset, $query->toArray()['limit']);
                $page = $this->page($batch, $offset, count($rows));
                $offset += count($batch);

                return $page;
            }
        );
        $this->index->expects($this->exactly(2))->method('updateDocuments')->willReturnCallback(
            function (array $docs) use (&$offset): array {
                $this->assertSame(5001, $offset);

                return ['taskUid' => $docs[0]['id']];
            }
        );
        $this->client->expects($this->once())->method('waitForTask')->with(1)->willReturn(['status' => 'canceled']);
        $this->expectException(CatalogIndexSyncFailed::class);
        $this->expectExceptionMessage('task 1 did not succeed');
        app(CatalogScoreSync::class)->reconcile($scores);
    }

    public static function invalidDocuments(): array
    {
        $doc = ['id' => 1, 'group_key' => 'demo:1'];

        return [
            'missing' => [[$doc], 1],
            'substituted' => [[$doc, ['id' => 3, 'group_key' => 'demo:3']], 2],
            'duplicate' => [[$doc, $doc], 2],
            'incomplete' => [[$doc, ['id' => 2]], 2],
            'empty page' => [[], 2],
        ];
    }

    #[DataProvider('invalidDocuments')]
    public function test_invalid_index_aborts_before_partial_upserts(array $rows, int $total): void
    {
        $scores = new CatalogScores;
        $scores->add(1, 0, 100, 0, null);
        $scores->add(2, 0, 200, 0, null);
        $this->index->method('getDocuments')->willReturn($this->page($rows, 0, $total));
        $this->index->expects($this->never())->method('updateDocuments');
        $this->expectException(CatalogIndexSyncFailed::class);
        app(CatalogScoreSync::class)->reconcile($scores);
    }

    public function test_concurrent_index_writes_invalidate_the_scan(): void
    {
        $this->product();
        $this->index->method('getTasks')->willReturn(
            new TasksResults(['results' => [['uid' => 5, 'status' => 'processing']]]),
            new TasksResults(['results' => [['uid' => 6, 'status' => 'enqueued']]])
        );
        $this->client->expects($this->once())->method('waitForTask')->with(5)->willReturn(['status' => 'succeeded']);
        $this->index->method('getDocuments')->willReturn($this->page([['id' => 42, 'group_key' => 'demo:test']]));
        $this->index->expects($this->never())->method('updateDocuments');
        $this->artisan('showcase:rebuild')->expectsOutputToContain('index changed')->assertFailed();
    }

    public function test_trend_sync_propagates_missing_task_uid_failure(): void
    {
        $this->product();
        $this->mock(HomeTrendSyncService::class)->shouldReceive('sync')->with(false)->andReturn([
            'ok' => true, 'provider' => 'demo', 'count' => 2,
        ]);
        $this->index->method('getDocuments')->willReturn($this->page([['id' => 42, 'group_key' => 'demo:test']]));
        $this->index->method('updateDocuments')->willReturn([]);
        $this->client->expects($this->never())->method('waitForTask');
        $this->artisan('showcase:sync-trends')->assertFailed();
    }

    public function test_sdk_error_does_not_expose_request_details(): void
    {
        $this->product();
        $this->index->method('getDocuments')->willThrowException(new CommunicationException('private data'));
        $this->artisan('showcase:rebuild --preview-rank --check-meili')
            ->expectsOutputToContain('CommunicationException')->doesntExpectOutputToContain('private data')->assertFailed();
    }
}
