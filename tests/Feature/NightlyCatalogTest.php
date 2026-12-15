<?php

namespace Tests\Feature;

use App\Console\Commands\SyncAllFeedsCommand;
use App\Services\FeedCategoryTiles;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

class NightlyCatalogTest extends TestCase
{
    use RefreshDatabase;

    private function task(string $command): Event
    {
        return collect(app(Schedule::class)->events())->sole(
            fn (Event $event): bool => str_contains((string) $event->command, $command)
        );
    }

    private function at(string $time): void
    {
        $this->travelTo(now('UTC')->setTimeFromTimeString($time));
    }

    public function test_early_import_respects_both_original_times_and_prevents_repeated_dispatch(): void
    {
        $this->at('05:00');
        $this->task('feeds:sync-all')->finish($this->app, 0);
        $sitemap = $this->task('sitemap:generate');
        $notify = $this->task('prices:notify-drops');
        $this->assertFalse($sitemap->filtersPass($this->app));
        $this->assertFalse($notify->filtersPass($this->app));

        $this->at('05:30');
        $this->assertTrue($sitemap->filtersPass($this->app));
        $sitemap->callBeforeCallbacks($this->app);
        $sitemap->finish($this->app, 0);
        $this->assertFalse($notify->filtersPass($this->app));

        $this->at('06:00');
        $this->assertTrue($notify->filtersPass($this->app));
        $notify->callBeforeCallbacks($this->app);
        $notify->finish($this->app, 1);
        $this->at('06:05');
        $this->assertFalse($sitemap->filtersPass($this->app));
        $this->assertFalse($notify->filtersPass($this->app));
    }

    public function test_slow_import_blocks_hourly_warm_and_releases_follow_ups_on_the_next_tick(): void
    {
        $this->at('05:15');
        $import = $this->task('feeds:sync-all');
        $warm = $this->task('site:warm --keep-existing');
        $this->assertTrue($import->mutex->create($import));
        $this->assertFalse($warm->filtersPass($this->app));

        $this->at('06:00');
        $sitemap = $this->task('sitemap:generate');
        $notify = $this->task('prices:notify-drops');
        $this->assertFalse($sitemap->filtersPass($this->app));
        $this->assertFalse($notify->filtersPass($this->app));
        $this->at('06:03');
        $import->finish($this->app, 0);
        $this->at('06:05');
        foreach ([$sitemap, $notify] as $task) {
            $this->assertTrue($task->isDue($this->app));
            $this->assertTrue($task->filtersPass($this->app));
        }
        $this->at('06:15');
        $this->assertTrue($warm->filtersPass($this->app));
        $this->travel(1)->day();
        $this->assertFalse($notify->filtersPass($this->app));
    }

    public function test_failed_import_does_not_release_either_task(): void
    {
        $this->at('07:00');
        $this->task('feeds:sync-all')->finish($this->app, 1);
        $this->assertFalse($this->task('prices:notify-drops')->filtersPass($this->app));
        $this->assertFalse($this->task('sitemap:generate')->filtersPass($this->app));
    }

    public static function stages(): array
    {
        return [
            'all successful' => [null, 0],
            'import' => ['feeds:import', 1],
            'grouping' => ['feeds:group-variants', 1],
            'deduplication exception' => ['feeds:deduplicate', 1],
            'snapshot' => ['prices:snapshot', 1],
            'audit' => ['feeds:audit', 1],
            'showcase' => ['showcase:rebuild', 1],
        ];
    }

    #[DataProvider('stages')]
    public function test_import_exit_code_reflects_embedded_commands(?string $failure, int $expected): void
    {
        config(['feeds.feeds' => ['demo' => ['enabled' => true, 'url' => 'https://example.test']], 'scout.driver' => 'null']);
        $this->mock(FeedCategoryTiles::class)->shouldReceive('warmAll')->once();
        $sync = $this->getMockBuilder(SyncAllFeedsCommand::class)->onlyMethods(['call'])->getMock();
        $sync->setLaravel($this->app);
        $sync->method('call')->willReturnCallback(static function (string $command) use ($failure): int {
            if ($failure !== $command) {
                return 0;
            }
            if ($command === 'feeds:deduplicate') {
                throw new \RuntimeException('Test failure');
            }

            return 1;
        });
        config(['services.telegram.bot_token' => 'fake', 'services.telegram.admin_chat_id' => '123']);
        Http::fake(['*' => Http::response(['ok' => true])]);
        $input = new ArrayInput([]);
        $output = new BufferedOutput;
        event(new CommandStarting('feeds:sync-all', $input, $output));
        $exit = $sync->run($input, $output);
        event(new CommandFinished('feeds:sync-all', $input, $output, $exit));
        $this->assertSame($expected, $exit);
        $stages = json_decode(DB::table('system_task_runs')->where('command', 'feeds:sync-all')->value('meta'), true)['stages'];
        $this->assertSame('feeds:import', $stages[0]['stage']);
        $this->assertSame('demo', $stages[0]['feed']);
        $this->assertGreaterThan(0, $stages[0]['php_peak_mib']);
        $this->assertContains($failure ?? 'feeds:audit', array_column($stages, 'stage'));
        if ($failure !== null) {
            $this->assertDatabaseHas('system_task_runs', ['command' => 'feeds:sync-all', 'status' => 'failed']);
            Http::assertSent(fn ($request) => str_contains($request['text'], $failure));
        } else {
            Http::assertNothingSent();
        }
    }
}
