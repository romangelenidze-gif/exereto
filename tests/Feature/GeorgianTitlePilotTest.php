<?php

namespace Tests\Feature;

use App\Services\Feeds\GeorgianTitlePilot;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class GeorgianTitlePilotTest extends TestCase
{
    private const SAMPLE = 'translations/ka-v2/sample.json';

    private const RUN = 'translations:pilot-v4 --run-free --batches=19';

    private string|false $originalKey;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalKey = getenv('GEMINI_FREE_API_KEY');
        putenv('GEMINI_FREE_API_KEY=free-test');
        config(['services.gemini.pilot_daily_limit' => 350]);
        Storage::fake('local');
        Http::preventStrayRequests();
        Sleep::fake(true, true);
    }

    protected function tearDown(): void
    {
        Sleep::fake(false);
        putenv($this->originalKey === false ? 'GEMINI_FREE_API_KEY' : 'GEMINI_FREE_API_KEY='.$this->originalKey);
        parent::tearDown();
    }

    private function sample(int $feeds = 19): string
    {
        $rows = [];
        foreach (range(1, 200) as $i) {
            $rows[] = [
                'feed' => sprintf('feed-%02d', ($i - 1) % $feeds),
                'input' => [
                    'id' => $i, 'source' => "Hoodie A{$i}", 'brand' => 'AbsentBrand',
                    'model' => 'HiddenCode', 'category' => 'Clothing',
                ],
                'current' => ['title' => 'Old title'],
            ];
        }
        $duplicate = $rows[0];
        $duplicate['input']['id'] = 501;
        $duplicate['input']['model'] = 'AnotherCode';
        $rows[] = $duplicate;
        $json = json_encode($rows, JSON_THROW_ON_ERROR);
        Storage::disk('local')->put(self::SAMPLE, $json);

        return $json;
    }

    private function response(array $items): array
    {
        $out = [];
        foreach (array_reverse($items) as $item) {
            $out[] = ['id' => $item['id'], 'title' => str_replace('Hoodie', 'ჰუდი', $item['source']), 'review' => false];
        }

        return ['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($out, JSON_THROW_ON_ERROR)]]]]]];
    }

    public function test_same_distinct_inputs_across_sizes_are_matched_and_resume_offline(): void
    {
        $original = $this->sample();
        $this->artisan('translations:pilot-v4')->expectsOutputToContain('Sample=200 feeds=19')->assertSuccessful();
        Http::assertNothingSent();
        $sent = [];
        Http::fake(function (Request $request) use (&$sent) {
            $items = json_decode($request['contents'][0]['parts'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(['id', 'source', 'category', 'terminology'], array_keys($items[0]));
            $this->assertSame('ჰუდი', $items[0]['terminology']['hoodie']);
            $sent[count($items)][] = array_column($items, 'source');

            return Http::response($this->response($items));
        });

        $this->artisan('translations:pilot-v4 --run-free --batches=3')->expectsOutputToContain('Requests=3 matched=20')->assertSuccessful();
        $this->artisan(self::RUN)->expectsOutputToContain('Requests=16 matched=200 different=0')->assertSuccessful();
        $this->artisan(self::RUN)->expectsOutputToContain('Requests=0 matched=200')->assertSuccessful();
        Http::assertSentCount(19);
        $expected = array_map(static fn (int $id): string => "Hoodie A{$id}", range(1, 200));
        foreach ([20, 40, 50] as $size) {
            $this->assertSame($expected, array_merge(...$sent[$size]));
        }
        $disk = Storage::disk('local');
        $this->assertSame($original, $disk->get(self::SAMPLE));
        $root = $disk->directories('translations/ka-v4')[0];
        $report = $disk->json($root.'/comparison.json');
        $this->assertSame('ჰუდი A200', $report['report'][199]['variants'][40]['title']);
        $this->assertSame(19, $disk->json('translations/ka-v2/quota.json')['attempts']);
    }

    public function test_quota_stops_every_size_and_keeps_saved_results(): void
    {
        $this->sample();
        $calls = 0;
        Http::fake(function (Request $request) use (&$calls) {
            if (++$calls === 2) {
                return Http::response([], 429, ['Retry-After' => '600']);
            }

            return Http::response($this->response(json_decode($request['contents'][0]['parts'][0]['text'], true)));
        });
        $this->artisan(self::RUN)->expectsOutputToContain('HTTP 429')->assertFailed();
        $this->assertSame(1, Artisan::call(self::RUN.' --no-interaction'));
        $this->assertStringContainsString('cooldown', Artisan::output());
        Http::assertSentCount(2);
        $disk = Storage::disk('local');
        $root = $disk->directories('translations/ka-v4')[0];
        $disk->assertExists($root.'/20-0.json');
        $disk->assertMissing($root.'/40-0.json');
    }

    public function test_unchanged_common_term_and_changed_code_are_flagged_even_with_matching_numbers(): void
    {
        $this->sample();
        Http::fake(function (Request $request) {
            $items = json_decode($request['contents'][0]['parts'][0]['text'], true);
            $response = $this->response($items);
            $part = &$response['candidates'][0]['content']['parts'][0];
            $rows = json_decode($part['text'], true);
            $rows[0]['title'] = 'Hoodie B20';
            $part['text'] = json_encode($rows);

            return Http::response($response);
        });
        $this->artisan('translations:pilot-v4 --run-free')->assertSuccessful();
        $disk = Storage::disk('local');
        $root = $disk->directories('translations/ka-v4')[0];
        $summary = $disk->json($root.'/comparison.json')['summary'][20];
        $this->assertSame(1, $summary['review']);
        $this->assertSame(1, $summary['flags']['codes']);
        $this->assertSame(1, $summary['flags']['untranslated_term']);
    }

    public function test_known_colour_is_restored_only_in_an_isolated_field(): void
    {
        $pilot = app(GeorgianTitlePilot::class);
        $item = ['source' => 'Παντελόνι | ΜΑΡΕΝ', 'brand' => '', 'model' => '', 'terms' => []];
        $raw = ['title' => 'შარვალი | MAREN', 'flags' => ['mixed', 'ambiguous']];
        $fixed = $pilot->localizeColour($item, $raw);
        $this->assertSame('შარვალი | მუქი ლურჯი', $fixed['title']);
        $this->assertSame(['ambiguous'], $fixed['flags']);
        $extra = ['title' => 'შარვალი | MAREN XL', 'flags' => []];
        $this->assertSame($extra, $pilot->localizeColour($item, $extra));
        $item['source'] = 'Παντελόνι | ΑΓΝΩΣΤΟ';
        $this->assertSame($raw, $pilot->localizeColour($item, $raw));
    }

    public function test_partial_sample_and_incomplete_batches_do_not_create_false_comparisons(): void
    {
        $this->sample(1);
        $this->artisan(self::RUN)->assertFailed();
        Http::assertNothingSent();
        $this->sample();
        Http::fake(['*' => Http::response($this->response([]))]);
        $this->artisan(self::RUN)->expectsOutputToContain('matched=0')->assertFailed();
        Http::assertSentCount(1);
        $disk = Storage::disk('local');
        $root = $disk->directories('translations/ka-v4')[0];
        $disk->assertMissing($root.'/20-0.json');
    }
}
