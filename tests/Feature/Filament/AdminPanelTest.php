<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\ManageSiteContent;
use App\Models\PageContent;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Tests\TestCase;

class AdminPanelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
    }

    public function test_retired_resources_have_no_admin_routes(): void
    {
        $retired = ['orders', 'quotes', 'payments', 'incoming-packages', 'shipments'];
        foreach (Route::getRoutes() as $route) {
            $segments = explode('/', $route->uri());
            if ($segments[0] === 'admin' && isset($segments[1])) {
                $this->assertNotContains($segments[1], $retired, $route->uri());
            }
        }

        foreach ($retired as $path) {
            $this->get("/admin/{$path}")->assertNotFound();
            $this->get("/admin/{$path}/create")->assertNotFound();
        }
    }

    public function test_dashboard_and_widgets_do_not_query_the_legacy_crm(): void
    {
        $legacyQueries = [];
        DB::listen(function (QueryExecuted $query) use (&$legacyQueries): void {
            if (preg_match('/\b(orders|order_items|quotes|incoming_packages|shipments|payments)\b/i', $query->sql)) {
                $legacyQueries[] = $query->sql;
            }
        });

        $this->get('/admin')->assertOk()->assertSee('Командный пункт');
        foreach (Filament::getPanel('admin')->getWidgets() as $widget) {
            Livewire::test($widget)->assertSuccessful();
        }

        $this->assertSame([], $legacyQueries);
    }

    public function test_active_admin_pages_are_still_accessible(): void
    {
        foreach (['system-command-center', 'customers', 'audit-logs', 'showcase-products', 'manage-category-covers', 'manage-site-content'] as $path) {
            $this->get('/admin/'.$path)->assertOk();
        }
    }

    public function test_command_center_shows_the_storefront_breakdown_and_partial_day_in_tbilisi(): void
    {
        $this->travelTo(now('Asia/Tbilisi')->setDate(2026, 12, 31)->setTime(1, 0));
        Cache::put('storefront.views.report', [
            'updated' => '2026-12-31 00:45', 'first' => '2026-12-30 03:54',
            'breakdown' => [
                '2026-12-31' => ['likely' => 31, 'suspicious' => 1200, 'unknown' => 16, 'robots' => 8],
                '2026-12-30' => ['likely' => 49, 'suspicious' => 2300, 'unknown' => 54, 'robots' => 11],
            ],
        ]);

        $this->get('/admin/system-command-center')->assertOk()->assertSeeTextInOrder([
            'Просмотры витрины', 'Сегодня', 'Вчера', 'с 03:54', 'Всего с роботами', '1 255', '2 414',
            'Вероятно, люди', '31', '49', 'Подозрительные просмотры', '1 200', '2 300',
            'Не определено', '16', '54', 'Роботы по User-Agent', '8', '11',
        ]);
    }

    public function test_editor_ignores_retired_content_and_preserves_its_saved_value(): void
    {
        PageContent::create(['key' => 'forwarding.rules', 'page_slug' => 'forwarding', 'value' => 'Old rules']);

        Livewire::test(ManageSiteContent::class)
            ->assertDontSee('Форвардинг')
            ->assertSet('data.forwarding', null)
            ->assertSee('Messenger · KA')
            ->set('data.messenger.buy', 'Approved answer')
            ->set('data.help.title', 'New help title')
            ->set('data.forwarding.rules', 'Unexpected change')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('page_contents', ['key' => 'forwarding.rules', 'value' => 'Old rules']);
        $this->assertDatabaseHas('page_contents', ['key' => 'messenger.buy', 'page_slug' => 'messenger', 'value' => 'Approved answer']);
        $this->assertDatabaseHas('page_contents', ['key' => 'help.title', 'value' => 'New help title']);
    }
}
