<?php

namespace App\Http\Controllers;

use App\Models\FeedProduct;
use App\Models\UserFavorite;
use App\Services\CurrencyService;
use App\Services\Feeds\FeedEntityLocalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class FavoriteController extends Controller
{
    public function index(FeedEntityLocalizer $localizer, CurrencyService $currency): View
    {
        $user = Auth::user();
        $items = [];

        if ($user) {
            $rows = UserFavorite::query()
                ->where('user_id', $user->id)
                ->orderByDesc('created_at')
                ->limit(120)
                ->get();

            $items = $this->hydrateFavoriteRows($rows->all(), $localizer, $currency);
        }

        return view('public.favorites', [
            'user' => $user,
            'favoriteItems' => $items,
        ]);
    }

    /**
     * Гидрирует гостевой список из localStorage для отображения на /favorites.
     */
    public function resolve(Request $request, FeedEntityLocalizer $localizer, CurrencyService $currency): JsonResponse
    {
        $validated = $request->validate([
            'items' => ['required', 'array', 'max:100'],
            'items.*.k' => ['required', 'string', 'max:191'],
            'items.*.f' => ['nullable', 'string', 'max:32'],
            'items.*.s' => ['nullable', 'string', 'max:120'],
            'items.*.p' => ['nullable', 'numeric', 'min:0'],
        ]);

        $pseudoRows = [];
        foreach ($validated['items'] as $entry) {
            $obj = new \stdClass();
            $obj->price_key = trim((string) $entry['k']);
            $obj->feed = trim((string) ($entry['f'] ?? ''));
            $obj->sku = trim((string) ($entry['s'] ?? ''));
            $obj->saved_price = isset($entry['p']) && is_numeric($entry['p']) ? (float) $entry['p'] : null;
            $obj->notify_price_drop = false;
            $pseudoRows[] = $obj;
        }

        $hydrated = $this->hydrateFavoriteRows($pseudoRows, $localizer, $currency);

        return response()->json(['items' => $hydrated]);
    }

    /**
     * Переключает сердечко (mode=favorite) или колокольчик (mode=alert) для авторизованного пользователя.
     */
    public function toggle(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'price_key' => ['required', 'string', 'max:191'],
            'feed' => ['nullable', 'string', 'max:32'],
            'sku' => ['nullable', 'string', 'max:120'],
            'mode' => ['nullable', 'in:favorite,alert'],
        ]);

        $user = $request->user();
        $mode = (string) ($validated['mode'] ?? 'favorite');
        $product = $this->resolveProduct(
            (string) $validated['price_key'],
            (string) ($validated['feed'] ?? ''),
            (string) ($validated['sku'] ?? '')
        );

        $authoritativeKey = $product
            ? $product->priceKey()
            : mb_substr(trim((string) $validated['price_key']), 0, 191);
        $feed = $product ? (string) $product->feed : mb_substr(trim((string) ($validated['feed'] ?? '')), 0, 32);
        $sku = $product ? (string) $product->sku : mb_substr(trim((string) ($validated['sku'] ?? '')), 0, 120);
        $bestPrice = $product ? round((float) ($product->offer_min_price ?: $product->price), 2) : null;

        $existing = UserFavorite::query()
            ->where('user_id', $user->id)
            ->whereIn('price_key', array_unique([$authoritativeKey, trim((string) $validated['price_key'])]))
            ->first();

        if ($mode === 'alert') {
            if ($existing) {
                $existing->notify_price_drop = !$existing->notify_price_drop;
                if ($bestPrice !== null && $existing->saved_price === null) {
                    $existing->saved_price = $bestPrice;
                }
                $existing->save();
                $favorited = true;
                $alerted = (bool) $existing->notify_price_drop;
            } else {
                UserFavorite::create([
                    'user_id' => $user->id,
                    'price_key' => $authoritativeKey,
                    'feed' => $feed ?: 'unknown',
                    'sku' => $sku ?: 'unknown',
                    'saved_price' => $bestPrice,
                    'notify_price_drop' => true,
                ]);
                $favorited = true;
                $alerted = true;
            }
        } else {
            if ($existing) {
                $existing->delete();
                $favorited = false;
                $alerted = false;
            } else {
                UserFavorite::create([
                    'user_id' => $user->id,
                    'price_key' => $authoritativeKey,
                    'feed' => $feed ?: 'unknown',
                    'sku' => $sku ?: 'unknown',
                    'saved_price' => $bestPrice,
                    'notify_price_drop' => false,
                ]);
                $favorited = true;
                $alerted = false;
            }
        }

        return response()->json([
            'price_key' => $authoritativeKey,
            'favorited' => $favorited,
            'alerted' => $alerted,
            'state' => $this->buildUserState($user->id),
        ]);
    }

    /**
     * Переносит гостевое избранное из localStorage и отложенный колокольчик после входа/регистрации.
     */
    public function sync(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'items' => ['nullable', 'array', 'max:100'],
            'items.*.k' => ['required', 'string', 'max:191'],
            'items.*.f' => ['nullable', 'string', 'max:32'],
            'items.*.s' => ['nullable', 'string', 'max:120'],
            'items.*.p' => ['nullable', 'numeric', 'min:0'],
            'pending_alert' => ['nullable', 'array'],
            'pending_alert.k' => ['required_with:pending_alert', 'string', 'max:191'],
            'pending_alert.f' => ['nullable', 'string', 'max:32'],
            'pending_alert.s' => ['nullable', 'string', 'max:120'],
        ]);

        $user = $request->user();
        $incoming = (array) ($validated['items'] ?? []);
        $pendingAlert = $validated['pending_alert'] ?? null;

        if (is_array($pendingAlert) && !empty($pendingAlert['k'])) {
            $incoming[] = [
                'k' => (string) $pendingAlert['k'],
                'f' => (string) ($pendingAlert['f'] ?? ''),
                's' => (string) ($pendingAlert['s'] ?? ''),
                'alert' => true,
            ];
        }

        foreach ($incoming as $entry) {
            $rawKey = trim((string) ($entry['k'] ?? ''));
            if ($rawKey === '') {
                continue;
            }

            $feed = trim((string) ($entry['f'] ?? ''));
            $sku = trim((string) ($entry['s'] ?? ''));
            $product = $this->resolveProduct($rawKey, $feed, $sku);

            $key = $product ? $product->priceKey() : mb_substr($rawKey, 0, 191);
            $resolvedFeed = $product ? (string) $product->feed : mb_substr($feed ?: 'unknown', 0, 32);
            $resolvedSku = $product ? (string) $product->sku : mb_substr($sku ?: 'unknown', 0, 120);
            $price = $product
                ? round((float) ($product->offer_min_price ?: $product->price), 2)
                : (isset($entry['p']) && is_numeric($entry['p']) ? round((float) $entry['p'], 2) : null);

            $existing = UserFavorite::query()
                ->where('user_id', $user->id)
                ->where('price_key', $key)
                ->first();

            if ($existing) {
                if (!empty($entry['alert']) && !$existing->notify_price_drop) {
                    $existing->notify_price_drop = true;
                    $existing->save();
                }
            } else {
                UserFavorite::create([
                    'user_id' => $user->id,
                    'price_key' => $key,
                    'feed' => $resolvedFeed,
                    'sku' => $resolvedSku,
                    'saved_price' => $price,
                    'notify_price_drop' => !empty($entry['alert']),
                ]);
            }
        }

        return response()->json([
            'state' => $this->buildUserState($user->id),
        ]);
    }

    /**
     * @return array{favorites: string[], alerts: string[]}
     */
    private function buildUserState(int $userId): array
    {
        $rows = UserFavorite::query()
            ->where('user_id', $userId)
            ->get(['price_key', 'notify_price_drop']);

        $favorites = [];
        $alerts = [];
        foreach ($rows as $r) {
            $k = (string) $r->price_key;
            $favorites[] = $k;
            if ($r->notify_price_drop) {
                $alerts[] = $k;
            }
        }

        return [
            'favorites' => $favorites,
            'alerts' => $alerts,
        ];
    }

    private function resolveProduct(string $priceKey, string $feed, string $sku): ?FeedProduct
    {
        if (str_starts_with($priceKey, 'g:')) {
            $groupKey = substr($priceKey, 2);
            if ($groupKey !== '') {
                $leader = FeedProduct::query()
                    ->where('offer_group_key', $groupKey)
                    ->where('is_active', true)
                    ->orderByDesc('in_stock')
                    ->orderBy('cascade_hidden')
                    ->orderBy('price')
                    ->first();
                if ($leader) {
                    return $leader;
                }
            }
        }

        if ($feed === '' || $sku === '') {
            if (str_starts_with($priceKey, 'p:')) {
                $parts = explode(':', substr($priceKey, 2), 2);
                $feed = $parts[0] ?? '';
                $sku = $parts[1] ?? '';
            }
        }

        if ($feed !== '' && $sku !== '') {
            return FeedProduct::query()
                ->where('feed', $feed)
                ->where('sku', $sku)
                ->first();
        }

        return null;
    }

    /**
     * @param array<int, object> $rows
     * @return array<int, array<string, mixed>>
     */
    private function hydrateFavoriteRows(array $rows, FeedEntityLocalizer $localizer, CurrencyService $currency): array
    {
        if ($rows === []) {
            return [];
        }

        $groupKeys = [];
        $feeds = [];
        $skus = [];

        foreach ($rows as $row) {
            $pk = (string) $row->price_key;
            if (str_starts_with($pk, 'g:')) {
                $groupKeys[] = substr($pk, 2);
            }
            $f = (string) ($row->feed ?? '');
            $s = (string) ($row->sku ?? '');
            if (($f === '' || $s === '') && str_starts_with($pk, 'p:')) {
                $parts = explode(':', substr($pk, 2), 2);
                $f = $parts[0] ?? '';
                $s = $parts[1] ?? '';
            }
            if ($f !== '' && $s !== '') {
                $feeds[$f] = true;
                $skus[$s] = true;
            }
        }

        $byGroup = [];
        if ($groupKeys !== []) {
            $models = FeedProduct::query()
                ->whereIn('offer_group_key', array_values(array_unique($groupKeys)))
                ->where('is_active', true)
                ->orderByDesc('in_stock')
                ->orderBy('cascade_hidden')
                ->orderBy('price')
                ->get();

            foreach ($models as $m) {
                $gk = mb_strtolower(trim((string) $m->offer_group_key));
                if ($gk !== '' && !isset($byGroup[$gk])) {
                    $byGroup[$gk] = $m;
                }
            }
        }

        $byFeedSku = [];
        if ($feeds !== [] && $skus !== []) {
            $models = FeedProduct::query()
                ->whereIn('feed', array_keys($feeds))
                ->whereIn('sku', array_keys($skus))
                ->get();

            foreach ($models as $m) {
                $byFeedSku[$m->feed . '|' . $m->sku] = $m;
            }
        }

        $locale = app()->getLocale();
        $rawCards = [];
        $meta = [];

        foreach ($rows as $row) {
            $pk = (string) $row->price_key;
            $product = null;

            if (str_starts_with($pk, 'g:')) {
                $gk = mb_strtolower(trim(substr($pk, 2)));
                $product = $byGroup[$gk] ?? null;
            }

            if (!$product) {
                $f = (string) ($row->feed ?? '');
                $s = (string) ($row->sku ?? '');
                if (($f === '' || $s === '') && str_starts_with($pk, 'p:')) {
                    $parts = explode(':', substr($pk, 2), 2);
                    $f = $parts[0] ?? '';
                    $s = $parts[1] ?? '';
                }
                if ($f !== '' && $s !== '') {
                    $product = $byFeedSku[$f . '|' . $s] ?? null;
                }
            }

            if (!$product) {
                continue;
            }

            $idx = count($rawCards);
            $rawCards[] = $product->toCard();

            $currentBest = round((float) ($product->offer_min_price ?: $product->price), 2);
            $savedPrice = $row->saved_price !== null ? round((float) $row->saved_price, 2) : null;
            $dropped = $savedPrice !== null && $currentBest > 0 && ($savedPrice - $currentBest) >= 0.50;

            $meta[$idx] = [
                'price_key' => $pk,
                'feed' => (string) $product->feed,
                'sku' => (string) $product->sku,
                'notify_price_drop' => (bool) ($row->notify_price_drop ?? false),
                'in_stock' => (bool) ($product->is_active && $product->in_stock),
                'current_price_eur' => $currentBest,
                'current_price_formatted' => $currency->format($currentBest),
                'saved_price_eur' => $savedPrice,
                'saved_price_formatted' => $savedPrice !== null ? $currency->format($savedPrice) : null,
                'price_dropped' => $dropped,
                'drop_formatted' => $dropped ? $currency->format($savedPrice - $currentBest) : null,
            ];
        }

        if ($rawCards === []) {
            return [];
        }

        $localized = $localizer->localizeCardTitles($rawCards, $locale);
        $out = [];
        foreach ($localized as $idx => $card) {
            $out[] = array_merge($card, $meta[$idx]);
        }

        return $out;
    }
}
