<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\TranslationReview;
use App\Models\FeedProduct;
use App\Models\User;
use App\Services\Feeds\CatalogTitleApprovals;
use App\Services\Feeds\CatalogTitleInputs;
use App\Services\Feeds\CatalogTitleMemory;
use App\Services\Feeds\CatalogTitleReviewQueue;
use App\Services\Feeds\FeedEntityLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class TranslationReviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_paused_georgian_titles_use_english_memory_and_show_both_active_languages(): void
    {
        config(['services.gemini.georgian_titles' => false]);
        $product = $this->product('A1');
        $memory = app(CatalogTitleMemory::class);
        $memory->confirm($product, 'en', 'English wallet', 1, null);
        $memory->propose($product, 'ka', 'Previous', ['mixed']);
        $this->assertSame('English wallet', app(FeedEntityLocalizer::class)->localizeCardTitles([$product->toCard()], 'ka')[0]['title']);
        Livewire::test(TranslationReview::class)->assertSee('Нет переводов на проверке')->assertSee('Добавить RU');
        $memory->propose($product, 'ru', 'Кошелёк', ['mixed']);
        Livewire::test(TranslationReview::class)->assertSee('Русский')->assertSee('Английский')->assertSee('Добавить EN')->assertDontSee('Грузинский');
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.gemini.georgian_titles' => true]);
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

    public function test_unchanged_approval_releases_only_matching_current_drafts_in_the_same_language(): void
    {
        config(['services.gemini.georgian_titles' => false]);
        $memory = app(CatalogTitleMemory::class);
        $anchor = $this->product('A1');
        $memory->propose($anchor, 'ru', 'Alpha кожаное портмоне', ['term:leather wallet']);
        $other = $this->product('A2');
        DB::table('feed_products')->where('sku', 'A2')->update(['brand' => 'Bravo', 'name' => 'Bravo Leather Wallet', 'feed' => 'second']);
        $other->refresh();
        $memory->propose($other, 'ru', 'Bravo кожаное портмоне', ['term:leather wallet']);
        $memory->propose($other, 'en', 'Bravo Leather Wallet', ['ambiguous']);
        foreach (['manual', 'ambiguous', 'codes', 'stale', 'different', 'other_category', 'inactive'] as $case) {
            $product = $this->product($case);
            $memory->propose($product, 'ru', $case === 'different' ? 'Alpha красное портмоне' : 'Alpha кожаное портмоне',
                [in_array($case, ['manual', 'codes'], true) ? $case : 'ambiguous']);
        }
        DB::table('feed_products')->where('sku', 'stale')->update(['name' => 'Alpha Bag']);
        DB::table('feed_products')->where('sku', 'other_category')->update(['category_path' => 'Books']);
        DB::table('feed_products')->where('sku', 'inactive')->update(['in_stock' => false]);
        Livewire::test(TranslationReview::class)->call('confirm', 'ru')->assertHasNoErrors();
        $this->assertSame('Bravo кожаное портмоне', $memory->published($other, 'ru'));
        $this->assertDatabaseHas('catalog_title_memories', ['sku' => 'ambiguous', 'status' => 'automatic']);
        $this->assertSame(2, DB::table('catalog_title_memories')->where('status', 'automatic')->count());
        $this->assertDatabaseHas('catalog_title_memories', ['sku' => 'A2', 'locale' => 'en', 'status' => 'review', 'current_key' => CatalogTitleMemory::identity('second', 'A2', 'en')]);
        $this->assertSame(1, DB::table('catalog_title_memories')->whereNotNull('approval_key')->count());
        Http::assertNothingSent();
    }

    public function test_english_approval_preserves_each_quantity_and_stops_working_when_editor_changes_it(): void
    {
        config(['services.gemini.georgian_titles' => false]);
        $memory = app(CatalogTitleMemory::class);
        foreach ([1 => '20 ml', 2 => '40 ml', 3 => '15 ml', 4 => '40 mg'] as $i => $measure) {
            $product = $this->product('Q'.$i);
            DB::table('feed_products')->where('id', $product->id)->update(['name' => 'Alpha Κρέμα '.($i === 1 ? '20' : '40').' ml']);
            $memory->propose($product->refresh(), 'en', 'Alpha Cream '.$measure, ['ambiguous']);
        }
        Livewire::test(TranslationReview::class)->call('confirm', 'en')->assertHasNoErrors();
        $this->assertDatabaseHas('catalog_title_memories', ['sku' => 'Q2', 'status' => 'automatic', 'title' => 'Alpha Cream 40 ml']);
        $this->assertSame(1, DB::table('catalog_title_memories')->where('status', 'automatic')->count());
        $approvals = app(CatalogTitleApprovals::class);
        $input = CatalogTitleInputs::fromProduct($product);
        $result = ['title' => 'Alpha Cream 40 ml', 'flags' => ['ambiguous']];
        $this->assertTrue($approvals->matches($input, 'en', $result));
        $revision = DB::table('catalog_title_memories')->where('status', 'confirmed')->first();
        $memory->confirm(FeedProduct::where('sku', 'Q1')->firstOrFail(), 'en', 'Alpha Lotion 20 ml', 1, $revision->id);
        $this->assertFalse($approvals->matches($input, 'en', $result));
        Http::assertNothingSent();
    }

    public function test_next_rotation_uses_approved_pattern_without_a_second_gemini_request(): void
    {
        config(['services.gemini.georgian_titles' => false, 'services.gemini.api_key' => 'fake', 'services.gemini.pilot_daily_limit' => 10]);
        Storage::fake('local');
        $this->artisan('translations:import-terms --apply')->assertSuccessful();
        $memory = app(CatalogTitleMemory::class);
        $first = $this->product('A1');
        DB::table('feed_products')->where('sku', 'A1')->update(['name' => 'Alpha Σακίδιο Vaduz']);
        $memory->propose($first->refresh(), 'ru', 'Alpha рюкзак Vaduz', ['ambiguous']);
        $memory->confirm($first, 'en', 'Alpha Vaduz backpack', 1, null);
        Livewire::test(TranslationReview::class)->assertSee('по всем фидам')->call('confirm', 'ru')->assertHasNoErrors();
        $next = $this->product('A2');
        DB::table('feed_products')->where('sku', 'A2')->update(['name' => 'Alpha Σακίδιο Canberra']);
        Http::fake(function (Request $request) {
            $payload = json_decode($request['contents'][0]['parts'][0]['text'], true);
            $this->assertSame(['ru', 'en'], $payload[0]['locales']);
            $rows = [['id' => 1, 'ru' => 'Alpha рюкзак Canberra', 'review_ru' => true, 'en' => 'Alpha Canberra backpack', 'review_en' => false]];

            return Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($rows)]]]]]]);
        });
        $this->artisan('translations:preview-gemini hionidis --window --run-free --process-next --second-pass')->assertSuccessful();
        $this->assertSame('Alpha рюкзак Canberra', $memory->published($next->refresh(), 'ru'));
        Http::assertSentCount(1);
    }

    public function test_an_edit_only_confirms_the_selected_product(): void
    {
        config(['services.gemini.georgian_titles' => false]);
        $memory = app(CatalogTitleMemory::class);
        foreach (['A1', 'A2'] as $sku) {
            $memory->propose($this->product($sku), 'ru', 'Alpha портмоне', ['ambiguous']);
        }
        Livewire::test(TranslationReview::class)->set('drafts.ru', 'Alpha кожаное портмоне')->call('confirm', 'ru')->assertHasNoErrors();
        $this->assertDatabaseHas('catalog_title_memories', ['sku' => 'A1', 'status' => 'confirmed', 'approval_key' => null]);
        $this->assertNull($memory->published(FeedProduct::where('sku', 'A2')->firstOrFail(), 'ru'));
        Http::assertNothingSent();
    }

    public function test_manager_can_add_a_product_and_confirm_without_external_requests(): void
    {
        $this->get('/admin/translation-review')->assertOk();
        $product = $this->product('A1');
        Livewire::test(TranslationReview::class)
            ->set('merchant', 'hionidis')->set('sku', 'A1')->call('addProduct')
            ->assertSee('Добавлено вручную')->assertSee('Alpha Leather Wallet')
            ->set('drafts.ka', ' ')->call('confirm', 'ka')->assertHasErrors('drafts.ka')
            ->set('drafts.ka', 'Alpha ტყავის საფულე')->call('confirm', 'ka')->assertHasNoErrors()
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
            ->call('skip')->assertSet('drafts.ka', 'Second')
            ->call('skip')->assertSet('drafts.ka', 'First');
        $memory->confirm($one, 'ka', 'Already reviewed', 10, $id);
        $page->set('drafts.ka', 'Old')->call('confirm', 'ka')->assertHasErrors('drafts.ka');
        $this->assertSame('Already reviewed', $memory->published($one, 'ka'));
    }

    public function test_retry_only_changes_the_draft(): void
    {
        Storage::fake('local');
        config(['services.gemini.api_key' => 'fake']);
        Http::fake(['*' => Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [
            ['text' => '[{"id":1,"ka":"Alpha საფულე","review":false}]'],
        ]]]]])]);
        $product = $this->product('A1');
        $memory = app(CatalogTitleMemory::class);
        $memory->propose($product, 'ka', 'First', ['mixed']);
        $memory->confirm($product, 'ru', 'Alpha кошелёк', 1, null);
        Livewire::test(TranslationReview::class)->call('retryTranslation')->assertSet('drafts.ka', 'Alpha საფულე');
        Http::assertSent(fn ($request) => json_decode($request['contents'][0]['parts'][0]['text'], true)[0]['source'] === 'Alpha кошелёк');
        Http::assertSentCount(1);
        $this->assertNull($memory->published($product, 'ka'));
        $this->assertDatabaseHas('catalog_title_memories', ['status' => 'review', 'title' => 'First']);
    }

    public function test_reusing_a_hint_requires_confirmation_and_a_conflict_disables_the_open_suggestion(): void
    {
        Http::fake();
        $memory = app(CatalogTitleMemory::class);
        foreach (['Beta', 'Gamma', 'Delta'] as $brand) {
            $product = $this->product($brand);
            DB::table('feed_products')->where('id', $product->id)->update(['name' => "$brand Leather Wallet", 'brand' => $brand]);
            $id = $memory->confirm($product->refresh(), 'ru', "$brand кожаный кошелёк", 1, null);
        }
        $target = $this->product('Target');
        $memory->propose($target, 'ru', 'Alpha Leather Wallet', ['mixed']);
        $page = Livewire::test(TranslationReview::class)
            ->assertSee('Вставить в черновик')->assertSee('Alpha кожаный кошелёк')
            ->set('drafts.ka', 'Unsaved')->call('useSuggestion', 'ru')->assertHasNoErrors()
            ->assertSet('drafts.ka', 'Unsaved')->assertSet('drafts.ru', 'Alpha кожаный кошелёк');
        $this->assertNull($memory->published($target, 'ru'));
        $memory->confirm($product, 'ru', 'Delta кошелёк из кожи', 2, $id);
        $page->set('drafts.ru', 'Unsaved')->call('useSuggestion', 'ru')->assertHasErrors('drafts.ru')
            ->assertSet('drafts.ru', 'Unsaved')->assertDontSee('Вставить в черновик');
        Http::assertNothingSent();
    }

    public function test_russian_retry_without_memory_preserves_unsaved_ka_and_requires_confirmation(): void
    {
        Storage::fake('local');
        config(['services.gemini.api_key' => 'fake']);
        Http::fake(['*' => Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [
            ['text' => '[{"id":1,"title":"Alpha кожаный кошелёк","review":false}]'],
        ]]]]])]);
        $product = $this->product('A1');
        $memory = app(CatalogTitleMemory::class);
        $memory->propose($product, 'ka', 'First', ['mixed']);
        Livewire::test(TranslationReview::class)->set('drafts.ka', 'Unsaved')->call('retryTranslation', 'ru')
            ->assertSet('drafts.ka', 'Unsaved')->assertSet('drafts.ru', 'Alpha кожаный кошелёк');
        Http::assertSent(fn ($request) => str_contains($request['systemInstruction']['parts'][0]['text'], 'Russian'));
        $this->assertNull($memory->published($product, 'ru'));
    }

    public function test_editor_can_confirm_both_languages_without_losing_the_other_draft(): void
    {
        $product = $this->product('A1');
        $memory = app(CatalogTitleMemory::class);
        $memory->propose($product, 'ka', 'First', ['mixed']);
        $memory->propose($product, 'ru', 'Second', ['numbers']);
        Livewire::test(TranslationReview::class)
            ->assertSee('Товаров на проверке · 1')->assertSee('Грузинский')->assertSee('Русский')
            ->assertSet('drafts.ka', 'First')->assertSet('drafts.ru', 'Second')
            ->set('drafts.ru', 'Alpha кошелёк')->set('drafts.ka', 'Alpha საფულე')
            ->call('confirm', 'ka')->assertHasNoErrors()->assertSet('drafts.ru', 'Alpha кошелёк')
            ->call('confirm', 'ru')->assertHasNoErrors()->assertSee('Нет переводов на проверке');
        $this->assertSame('Alpha кошелёк', $memory->published($product, 'ru'));
        $this->assertSame('Alpha საფულე', $memory->published($product, 'ka'));
        Http::assertNothingSent();
    }

    public function test_only_ru_pending_also_opens_ka_and_guards_against_concurrent_edits(): void
    {
        $product = $this->product('A1');
        $memory = app(CatalogTitleMemory::class);
        $memory->propose($product, 'ru', 'Second', ['manual']);
        $page = Livewire::test(TranslationReview::class)->assertSet('drafts.ru', 'Second')
            ->set('drafts.ka', 'Alpha საფულე')->call('confirm', 'ru')->assertSet('drafts.ka', 'Alpha საფულე');
        $memory->confirm($product, 'ka', 'Other editor', auth()->id(), null);
        $page->call('confirm', 'ka')->assertHasErrors('drafts.ka');
        $this->assertSame('Other editor', $memory->published($product, 'ka'));
    }

    public function test_sync_preserves_editor_history_and_keeps_source_available(): void
    {
        $product = $this->product('A1');
        $queue = app(CatalogTitleReviewQueue::class);
        $this->assertSame(0, $queue->afterSync(['adidas']));
        $this->artisan('translations:hionidis')->expectsOutputToContain('Published=0 pending=0')->assertSuccessful();
        $memory = app(CatalogTitleMemory::class);
        $memory->propose($product, 'ka', $product->name, ['manual']);
        $localizer = app(FeedEntityLocalizer::class);
        $card = $product->toCard();
        $this->assertSame($product->name, $localizer->localizeCardTitles([$card], 'ka')[0]['title']);
        $version = CatalogTitleMemory::version('ka');
        Livewire::test(TranslationReview::class)->set('drafts.ka', 'Alpha ტყავის საფულე')
            ->call('confirm', 'ka')->assertHasNoErrors();
        $this->assertNotSame($version, CatalogTitleMemory::version('ka'));
        $this->assertSame(0, $queue->afterSync(['hionidis']));
        $card['title'] = 'Already localized';
        $this->assertSame('Alpha ტყავის საფულე', $localizer->localizeCardTitles([$card], 'ka')[0]['title']);
        $this->assertSame('Already localized', $localizer->localizeCardTitles([$card], 'ru')[0]['title']);

        DB::table('feed_products')->where('id', $product->id)->update(['name' => 'Alpha Bag']);
        $this->assertSame('Alpha Bag', $localizer->localizeCardTitles([$product->refresh()->toCard()], 'ka')[0]['title']);
        $this->assertSame(0, $queue->afterSync(['hionidis']));
        $this->assertDatabaseHas('catalog_title_memories', ['status' => 'confirmed', 'current_key' => null]);
        Http::assertNothingSent();
    }

    public function test_sync_publishes_only_safe_dictionary_matches_without_filling_the_queue(): void
    {
        $this->artisan('translations:import-terms --apply')->assertSuccessful();
        $this->product('X1');
        $this->product('X2');
        $this->product('X3');
        DB::table('feed_products')->where('sku', 'X1')->update(['name' => 'Alpha Unknown Item']);
        DB::table('feed_products')->where('sku', 'X2')->update(['in_stock' => false]);
        $this->artisan('translations:hionidis --apply-terms')->expectsOutput('Published=2 pending=0')->assertSuccessful();
        $this->assertSame(0, app(CatalogTitleReviewQueue::class)->afterSync(['hionidis']));
        $this->assertDatabaseCount('catalog_title_memories', 2);
        foreach (['ka', 'ru'] as $locale) {
            $this->assertDatabaseHas('catalog_title_memories', ['sku' => 'X3', 'locale' => $locale, 'status' => 'automatic']);
        }
        Http::assertNothingSent();
    }

    public function test_finance_cannot_access_the_queue(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'finance']));
        $this->get('/admin/translation-review')->assertForbidden();
    }
}
