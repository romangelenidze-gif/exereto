<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\TranslationReview;
use App\Models\FeedProduct;
use App\Models\User;
use App\Services\Feeds\CatalogTitleMemory;
use App\Services\Feeds\CatalogTitleReviewQueue;
use App\Services\Feeds\FeedEntityLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class TranslationReviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->create(['role' => 'manager']));
    }

    private function product(string $sku): FeedProduct
    {
        $id = DB::table('feed_products')->insertGetId([
            'sku' => $sku, 'feed' => 'hionidis', 'name' => 'Alpha Leather Wallet', 'brand' => 'Alpha',
            'category_path' => 'Bags', 'price' => 80, 'in_stock' => true,
            'search_text' => 'test', 'deep_link' => 'https://store.example/test',
        ]);

        return FeedProduct::findOrFail($id);
    }

    public function test_manager_can_add_a_product_and_confirm_without_external_requests(): void
    {
        $this->get('/admin/translation-review')->assertOk();
        $product = $this->product('A1');
        Livewire::test(TranslationReview::class)
            ->set('merchant', 'hionidis')->set('sku', 'A1')->call('addProduct')
            ->assertSee('Добавлено вручную')->assertSee('Alpha Leather Wallet')
            ->set('draft', ' ')->call('confirm')->assertHasErrors('draft')
            ->set('draft', 'Alpha ტყავის საფულე')->call('confirm')->assertHasNoErrors()
            ->assertSee('Нет переводов на проверке')
            ->call('addProduct')->assertHasErrors('sku');
        $this->assertSame('Alpha ტყავის საფულე', app(CatalogTitleMemory::class)->published($product, 'ka'));
        $this->assertDatabaseHas('catalog_title_memories', ['editor_id' => auth()->id(), 'status' => 'confirmed']);
        Http::assertNothingSent();
    }

    public function test_skip_preserves_queue_and_stale_confirmation_is_rejected(): void
    {
        $memory = app(CatalogTitleMemory::class);
        $one = $this->product('A1');
        $id = $memory->propose($one, 'ka', 'First', ['greek']);
        $memory->propose($this->product('A2'), 'ka', 'Second', ['codes']);
        $page = Livewire::test(TranslationReview::class)->assertSee('Остался греческий текст')
            ->call('skip')->assertSet('draft', 'Second')
            ->call('skip')->assertSet('draft', 'First');
        $memory->confirm($one, 'ka', 'Already reviewed', 10, $id);
        $page->set('draft', 'Old')->call('confirm')->assertHasErrors('draft');
        $this->assertSame('Already reviewed', $memory->published($one, 'ka'));
    }

    public function test_retry_only_changes_the_draft(): void
    {
        Storage::fake('local');
        config(['services.gemini.api_key' => 'fake']);
        Http::fake(['*' => Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [
            ['text' => '[{"id":1,"title":"Alpha საფულე","review":false}]'],
        ]]]]])]);
        $product = $this->product('A1');
        $memory = app(CatalogTitleMemory::class);
        $memory->propose($product, 'ka', 'First', ['mixed']);
        Livewire::test(TranslationReview::class)->call('retryTranslation')->assertSet('draft', 'Alpha საფულე');
        Http::assertSentCount(1);
        $this->assertNull($memory->published($product, 'ka'));
        $this->assertDatabaseHas('catalog_title_memories', ['status' => 'review', 'title' => 'First']);
    }

    public function test_sync_to_review_to_storefront_keeps_edits_until_source_changes(): void
    {
        $product = $this->product('A1');
        $queue = app(CatalogTitleReviewQueue::class);
        $this->assertSame(0, $queue->afterSync(['adidas']));
        $this->artisan('translations:hionidis')->expectsOutputToContain('Added=0 pending=0')->assertSuccessful();
        $this->artisan('translations:hionidis --enqueue')->expectsOutputToContain('Added=1 pending=1')
            ->expectsOutputToContain('"current":true')->assertSuccessful();
        $this->assertSame(0, $queue->afterSync(['hionidis']));
        $localizer = app(FeedEntityLocalizer::class);
        $card = $product->toCard();
        $this->assertSame($product->name, $localizer->localizeCardTitles([$card], 'ka')[0]['title']);
        $version = CatalogTitleMemory::version('ka');
        Livewire::test(TranslationReview::class)->set('draft', 'Alpha ტყავის საფულე')
            ->call('confirm')->assertHasNoErrors();
        $this->assertNotSame($version, CatalogTitleMemory::version('ka'));
        $this->assertSame(0, $queue->afterSync(['hionidis']));
        $card['title'] = 'Already localized';
        $this->assertSame('Alpha ტყავის საფულე', $localizer->localizeCardTitles([$card], 'ka')[0]['title']);
        $this->assertSame('Already localized', $localizer->localizeCardTitles([$card], 'ru')[0]['title']);

        DB::table('feed_products')->where('id', $product->id)->update(['name' => 'Alpha Bag']);
        $this->assertSame('Alpha Bag', $localizer->localizeCardTitles([$product->refresh()->toCard()], 'ka')[0]['title']);
        $this->assertSame(1, $queue->afterSync(['hionidis']));
        Livewire::test(TranslationReview::class)->assertSee('Изменился оригинал');
        Http::assertNothingSent();
    }

    public function test_sync_limits_new_reviews_and_skips_identifiers_and_unavailable_products(): void
    {
        $this->product('X1');
        $this->product('X2');
        DB::table('feed_products')->where('sku', 'X1')->update(['name' => 'Alpha X1']);
        DB::table('feed_products')->where('sku', 'X2')->update(['in_stock' => false]);
        $queue = app(CatalogTitleReviewQueue::class);
        $this->assertSame(0, $queue->afterSync(['hionidis']));
        for ($i = 1; $i <= 51; $i++) {
            $this->product('A'.$i);
        }
        $this->assertSame(50, $queue->afterSync(['hionidis']));
        $this->assertSame(1, $queue->afterSync(['hionidis']));
        Http::assertNothingSent();
    }

    public function test_finance_cannot_access_the_queue(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'finance']));
        $this->get('/admin/translation-review')->assertForbidden();
    }
}
