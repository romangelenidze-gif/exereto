<?php

namespace Tests\Feature;

use App\Models\EntityTranslation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TranslationQualityAuditTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $sku, string $title, string $feed = 'demo', bool $available = true): void
    {
        DB::table('feed_products')->insert([
            'sku' => $sku, 'feed' => $feed, 'name' => $title, 'brand' => 'Example',
            'model_code' => 'Alpha', 'price' => 80, 'in_stock' => $available,
            'search_text' => 'test', 'deep_link' => 'https://store.example/test',
        ]);
    }

    public function test_audit_separates_signals_deduplicates_across_feeds_and_never_calls_ai(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        $this->product('A1', 'Example Alpha მაისური');
        $this->product('A2', 'Example ლურჯი Heart Logo Sweatshirt');
        $this->product('A3', 'Example ლურჯი Heart Logo Sweatshirt', 'second');
        $this->product('A4', 'Wireless Speaker');
        $this->product('A5', 'Excluded', available: false);
        EntityTranslation::create([
            'entity_type' => 'title_prefix', 'source_text' => 'Wireless Speaker',
            'source_hash' => EntityTranslation::hash('Wireless Speaker'), 'text_ka' => 'უსადენო დინამიკი',
        ]);
        $this->artisan('translations:audit')
            ->expectsOutputToContain('search: უსადენო დინამიკი')
            ->expectsOutputToContain('TOTAL | products=4 greek=0 missing_script=1 mixed=2 search_diff=1 review=3')
            ->expectsOutputToContain('Unique review inputs=2')
            ->assertSuccessful();
        $this->assertDatabaseCount('entity_translations', 1);
        $this->assertDatabaseHas('feed_products', ['sku' => 'A4', 'name' => 'Wireless Speaker']);
        Queue::assertNothingPushed();
    }

    public function test_filters_and_invalid_options(): void
    {
        $this->product('RU', 'Example Alpha брюки');
        $this->product('EN', 'Example Alpha trousers', 'second');
        $this->artisan('translations:audit --feed=demo --locale=ru --examples=0')
            ->expectsOutputToContain('TOTAL | products=1 greek=0 missing_script=0 mixed=0 search_diff=0 review=0')
            ->assertSuccessful();
        $this->artisan('translations:audit --feed=unknown')->assertFailed();
        $this->artisan('translations:audit --locale=xx')->assertExitCode(2);
        $this->artisan('translations:audit --examples=6')->assertExitCode(2);
    }
}
