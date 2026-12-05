<?php

namespace App\View\Composers;

use App\Models\ShowcaseProduct;
use App\Models\UserAlertPreference;
use App\Models\UserFavorite;
use App\Models\UserPushSubscription;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class PublicUiComposer
{
    public function composeFavoritesStore(View $view): void
    {
        $isAuth = Auth::check();
        $initialFavorites = [];
        $initialAlerts = [];

        if ($isAuth) {
            try {
                $rows = UserFavorite::query()
                    ->where('user_id', Auth::id())
                    ->get(['price_key', 'notify_price_drop']);

                foreach ($rows as $row) {
                    $k = (string) $row->price_key;
                    $initialFavorites[] = $k;
                    if ($row->notify_price_drop) {
                        $initialAlerts[] = $k;
                    }
                }
            } catch (\Throwable) {
                // Safe fallback before migration
            }
        }

        $currentUrl = url()->current();

        $view->with([
            'favConfig' => [
                'isAuth' => $isAuth,
                'initialFavorites' => $initialFavorites,
                'initialAlerts' => $initialAlerts,
                'toggleUrl' => $isAuth ? route('api.favorites.toggle') : '',
                'syncUrl' => $isAuth ? route('api.favorites.sync') : '',
                'sizeUrl' => $isAuth ? route('api.favorites.size') : '',
                'resolveUrl' => route('api.favorites.resolve'),
                'loginUrl' => route('login', ['next' => $currentUrl]),
                'registerUrl' => route('register', ['next' => $currentUrl]),
            ],
            'favLoginNextUrl' => route('login', ['next' => $currentUrl]),
            'favRegisterNextUrl' => route('register', ['next' => $currentUrl]),
        ]);
    }

    public function composeAlertChannelsCard(View $view): void
    {
        $user = Auth::user();
        $pref = null;
        $pushCount = 0;

        if ($user) {
            try {
                if (Schema::hasTable('user_alert_preferences')) {
                    $pref = UserAlertPreference::forUser($user);
                }
                if (Schema::hasTable('user_push_subscriptions')) {
                    $pushCount = UserPushSubscription::where('user_id', $user->id)->count();
                }
            } catch (\Throwable) {
                $pref = null;
            }
        }

        $view->with([
            'alertPref' => $pref,
            'alertPushCount' => $pushCount,
            'alertVapidPublicKey' => trim((string) config('services.webpush.public_key', '')),
            'alertTgConfigured' => trim((string) config('services.telegram.bot_username', '')) !== '',
        ]);
    }

    public function composeSearchSheet(View $view): void
    {
        $quickQueries = Cache::remember(
            'search.quick_queries.v1',
            now()->addMinutes(30),
            static function (): array {
                try {
                    $rows = DB::table('learned_autocomplete')
                        ->orderByDesc('hits')
                        ->limit(8)
                        ->pluck('query')
                        ->filter(static fn ($q): bool => is_string($q) && trim($q) !== '')
                        ->values()
                        ->all();

                    if ($rows !== []) {
                        return $rows;
                    }
                } catch (\Throwable) {
                }

                return ['adidas', 'New Balance', 'Guess', 'Ray-Ban', 'Samsonite', 'LEGO'];
            }
        );

        $view->with('quickQueries', $quickQueries);
    }

    public function composeShowcaseSlider(View $view): void
    {
        $existing = $view->getData()['products'] ?? null;
        if ($existing !== null) {
            return;
        }

        try {
            $products = ShowcaseProduct::where('is_published', true)
                ->orderBy('sort_order')
                ->get();
        } catch (\Throwable) {
            $products = collect();
        }

        $view->with('products', $products);
    }
}
