<?php

namespace Tests\Feature;

use App\Models\FeedProduct;
use App\Services\Feeds\AwinFeedImporter;
use App\Services\Feeds\FeedCsvReader;
use App\Services\Feeds\FeedEntityLocalizer;
use App\Services\Feeds\FeedSource;
use App\Services\SystemMonitorService;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

class FeedCsvReaderTest extends TestCase
{
    use RefreshDatabase;

    private const LINK = 'https://go.linkwi.se/z/123/?subid=abc%2B1&lnkurl=https%3A%2F%2Fstore.example%2Fitem%3Fx%3D1%26y%3D2';

    private const URL = 'https://feed.example/products?key=private';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['scout.driver' => 'null', 'feeds.feeds.notos.enabled' => true]);
    }

    private function csv(string $separator = ';'): string
    {
        $header = ['"tracking_url"', 'product_name', 'price', 'sku', 'image_url', 'brand_name'];
        $row = [self::LINK, "\"Adidas \"\"Samba\"\"\nSport\"", '79.90', 'PRODUCT1', 'https://store.example/img.jpg', 'Adidas'];

        return "\xEF\xBB\xBF".implode($separator, $header)."\r\n\r\n".implode($separator, $row)."\r\n";
    }

    public function test_local_csv_and_gzip_keep_quoted_fields_and_original_file(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'test_feed_');
        try {
            foreach ([',', ';', '|', "\t"] as $separator) {
                $csv = $this->csv($separator);
                foreach ([$csv, gzencode($csv)] as $data) {
                    file_put_contents($path, $data);
                    $rows = app(FeedSource::class)->withFile($path, fn ($file) => iterator_to_array(
                        app(FeedCsvReader::class)->rows($file, 'linkwise')
                    ));
                    $this->assertSame($data, file_get_contents($path));
                    $this->assertCount(1, $rows);
                    $this->assertSame(self::LINK, $rows[0]['tracking_url']);
                    $this->assertSame("Adidas \"Samba\"\nSport", $rows[0]['product_name']);
                }
            }
        } finally {
            unlink($path);
        }
    }

    public function test_concatenated_gzip_members_are_read_as_one_csv(): void
    {
        $csv = $this->csv();
        $data = gzencode(substr($csv, 0, 40)).gzencode(substr($csv, 40));
        Http::fake(['feed.example/*' => Http::response($data)]);
        $result = app(AwinFeedImporter::class)->import('notos', self::URL);
        $this->assertSame(1, $result['imported']);
    }

    public function test_invalid_header_does_not_echo_response_contents(): void
    {
        Http::fake(['feed.example/*' => Http::response('private;product_name;sku;price;image_url')]);
        try {
            app(AwinFeedImporter::class)->import('notos', self::URL);
            $this->fail('Missing tracking column was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('tracking_url', $exception->getMessage());
            $this->assertStringNotContainsString('private', $exception->getMessage());
        }
    }

    public function test_remote_gzip_import_keeps_the_tracking_url(): void
    {
        $gzip = gzencode($this->csv());
        Http::fake(['feed.example/*' => Http::response($gzip)]);
        $stats = app(AwinFeedImporter::class)->import('notos', self::URL);
        $this->assertSame(1, $stats['imported']);
        $this->assertSame(strlen($gzip), $stats['timings']['source_bytes']);
        foreach (['download_ms', 'count_ms', 'csv_ms', 'mapping_ms', 'merge_ms', 'upsert_ms', 'deactivate_ms'] as $metric) {
            $this->assertGreaterThanOrEqual(0, $stats['timings'][$metric]);
        }
        $this->assertStringNotContainsString('private', json_encode($stats['timings']));
        $this->assertSame(self::LINK, FeedProduct::query()->sole()->outboundUrl());
    }

    public function test_import_records_numeric_metrics_only_on_its_own_stage(): void
    {
        Http::fake(['feed.example/*' => Http::response($this->csv())]);
        $this->mock(FeedEntityLocalizer::class)->shouldReceive('dispatchMissingTranslations')->once()->andReturn(0);
        $input = new ArrayInput([]);
        $output = new BufferedOutput;
        event(new CommandStarting('feeds:sync-all', $input, $output));
        SystemMonitorService::measureFeedStage('feeds:import', function (): void {
            $this->artisan('feeds:import', ['feed' => 'notos', '--source' => self::URL, '--no-warm' => true])->assertSuccessful();
        }, 'notos');
        SystemMonitorService::measureFeedStage('meilisearch', static fn (): int => 0, 'notos');
        event(new CommandFinished('feeds:sync-all', $input, $output, 0));
        $meta = DB::table('system_task_runs')->where('command', 'feeds:sync-all')->value('meta');
        $stages = json_decode($meta, true)['stages'];
        $this->assertSame(1, $stages[0]['timings']['upsert_rows']);
        $this->assertSame(1, $stages[0]['timings']['products']);
        $this->assertArrayHasKey('classification_ms', $stages[0]['timings']);
        $this->assertContainsOnlyInt($stages[0]['timings']);
        $this->assertArrayNotHasKey('timings', $stages[1]);
    }

    public function test_truncated_archive_is_rejected_before_yielding_any_rows(): void
    {
        $content = $this->csv().random_bytes(24000);
        Http::fake(['feed.example/*' => Http::response(substr(gzencode($content), 0, -5))]);
        $temporary = null;
        try {
            app(FeedSource::class)->withFile(self::URL, function ($path) use (&$temporary): array {
                $temporary = $path;
                foreach (app(FeedCsvReader::class)->rows($path, 'linkwise') as $row) {
                    $this->fail('A truncated archive yielded a row.');
                }

                return [];
            });
            $this->fail('A truncated archive was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('GZIP', $exception->getMessage());
        }

        $this->assertFileDoesNotExist($temporary);
    }

    public function test_partial_http_response_cannot_trigger_deactivation_or_expose_the_source_url(): void
    {
        Http::fake(['feed.example/*' => Http::response($this->csv(), 206)]);
        try {
            app(AwinFeedImporter::class)->import('notos', self::URL, 0, true);
            $this->fail('A partial response was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('HTTP 206', $exception->getMessage());
            $this->assertStringNotContainsString('private', $exception->getMessage());
        }
        $this->assertDatabaseCount('feed_products', 0);
    }
}
