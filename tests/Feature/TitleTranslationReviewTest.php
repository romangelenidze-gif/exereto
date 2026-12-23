<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TitleTranslationReviewTest extends TestCase
{
    private const ROOT = 'translations/ka-v2';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Http::preventStrayRequests();
        config(['services.gemini.api_key' => 'fake']);
    }

    public function test_blind_review_is_keyed_by_slot_and_resumes_without_rewriting_translations(): void
    {
        $disk = Storage::disk('local');
        $path = self::ROOT.'/revision-2/batch-0.json';
        $original = json_encode([
            ['feed' => 'a', 'input' => ['source' => 'BOSS Μπουφάν', 'category' => 'Women'], 'candidate' => ['title' => 'BOSS ქალის ქურთუკი', 'flags' => ['mixed']]],
            ['feed' => 'b', 'input' => ['source' => 'Astro Bot'], 'candidate' => ['title' => 'Astro Bot']],
        ], JSON_THROW_ON_ERROR);
        $disk->put($path, $original);
        $this->artisan('translations:review')->expectsOutputToContain('Requests=0 reviewed=0 remaining=2')->assertSuccessful();
        Http::assertNothingSent();
        Http::fake(function (Request $request) {
            $pairs = json_decode($request['contents'][0]['parts'][0]['text'], true);
            $this->assertSame(['id' => 1, 'source' => 'BOSS Μπουφάν', 'candidate' => 'BOSS ქალის ქურთუკი'], $pairs[0]);
            $rows = [
                ['id' => 2, 'issue' => 'ok', 'reason' => '', 'suggestion' => ''],
                ['id' => 1, 'issue' => 'addition', 'reason' => 'Пол не указан', 'suggestion' => 'BOSS ქურთუკი'],
            ];

            return Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($rows)]]]]]]);
        });
        $this->artisan('translations:review --run-free')->expectsOutputToContain('Requests=1 reviewed=2 remaining=0')->assertSuccessful();
        $this->artisan('translations:review --run-free --show')->expectsOutputToContain('Requests=0 reviewed=2')->assertSuccessful();
        $saved = $disk->json($disk->files(self::ROOT.'/reviews-v1')[0]);
        $this->assertSame('addition', $saved[0]['issue']);
        $this->assertSame('ok', $saved[1]['issue']);
        $this->assertSame($original, $disk->get($path));
        $disk->put($path, str_replace('Astro Bot', 'Another game', $original));
        $this->artisan('translations:review')->expectsOutputToContain('reviewed=0 remaining=2')->assertSuccessful();
        Http::assertSentCount(1);
    }

    public function test_gemma_reviews_the_same_pair_independently_and_resumes_from_its_own_cache(): void
    {
        $disk = Storage::disk('local');
        $disk->put(self::ROOT.'/export.json', json_encode([['feed' => 'a', 'source' => 'Game', 'after' => 'Game']]));
        $this->freezeTime();
        Http::fake(function (Request $request) {
            $gemma = str_contains($request->url(), '/gemma-4-31b-it:');
            $this->assertSame(! $gemma, isset($request['generationConfig']['responseJsonSchema']));
            $parts = $request['contents'][0]['parts'];
            $this->assertSame([['id' => 1, 'source' => 'Game', 'candidate' => 'Game']], json_decode($parts[$gemma ? 1 : 0]['text'], true));
            $json = json_encode([['id' => 1, 'issue' => 'ok', 'reason' => '', 'suggestion' => '']]);

            return Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [
                ['thought' => true, 'text' => 'ignored'],
                ['text' => $gemma ? "```json\n{$json}\n```" : $json],
            ]]]]]);
        });
        $command = 'translations:review --export-input --run-free';
        $this->artisan($command)->assertSuccessful();
        $this->travel(20)->seconds();
        $this->artisan($command.' --gemma')->expectsOutputToContain('Requests=1 reviewed=1')->assertSuccessful();
        $this->artisan($command.' --gemma')->expectsOutputToContain('Requests=0 reviewed=1')->assertSuccessful();
        $this->assertCount(1, $disk->files(self::ROOT.'/reviews-gemma-31b-v1'));
        $this->assertCount(1, $disk->files(self::ROOT.'/reviews-v1'));
        Http::assertSentCount(2);
    }

    public function test_contradictory_verdict_is_quarantined_without_a_suggestion(): void
    {
        $disk = Storage::disk('local');
        $disk->put(self::ROOT.'/export.json', json_encode([['feed' => 'a', 'source' => 'Game', 'after' => 'Game']]));
        $rows = [['id' => 1, 'issue' => 'ok', 'reason' => '', 'suggestion' => 'invented change']];
        Http::fake(['*' => Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($rows)]]]]]])]);
        $this->artisan('translations:review --export-input --run-free')->expectsOutputToContain('"uncertain":1')->assertSuccessful();
        $row = $disk->json($disk->files(self::ROOT.'/reviews-v1')[0])[0];
        $this->assertSame('', $row['suggestion']);
        $this->assertSame('Game', $row['after']);
    }
}
