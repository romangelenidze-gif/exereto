<?php

namespace App\Http\Controllers;

use App\Services\FavoriteService;
use App\Services\ImageProxyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class FavoriteController extends Controller
{
    public function __construct(
        private readonly FavoriteService $favorites,
    ) {}

    public function index(): View
    {
        $user = Auth::user();
        $items = $user ? $this->proxyItemImages($this->favorites->getUserFavorites($user->id)) : [];

        return view('public.favorites', [
            'user' => $user,
            'favoriteItems' => $items,
        ]);
    }

    public function resolve(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'items' => ['required', 'array', 'max:100'],
            'items.*.k' => ['required', 'string', 'max:191'],
            'items.*.f' => ['nullable', 'string', 'max:32'],
            'items.*.s' => ['nullable', 'string', 'max:120'],
            'items.*.sz' => ['nullable', 'string', 'max:40'],
            'items.*.p' => ['nullable', 'numeric', 'min:0'],
        ]);

        return response()->json([
            'items' => $this->proxyItemImages($this->favorites->hydrateGuestItems($validated['items'])),
        ]);
    }

    public function toggle(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'price_key' => ['required', 'string', 'max:191'],
            'feed' => ['nullable', 'string', 'max:32'],
            'sku' => ['nullable', 'string', 'max:120'],
            'selected_size' => ['nullable', 'string', 'max:40'],
            'price' => ['nullable', 'numeric', 'min:0'],
            'mode' => ['nullable', 'in:favorite,alert'],
        ]);

        $result = $this->favorites->toggle(
            userId: (int) $request->user()->id,
            rawPriceKey: (string) $validated['price_key'],
            rawFeed: (string) ($validated['feed'] ?? ''),
            rawSku: (string) ($validated['sku'] ?? ''),
            selectedSize: $validated['selected_size'] ?? null,
            fallbackPrice: isset($validated['price']) ? (float) $validated['price'] : null,
            mode: (string) ($validated['mode'] ?? 'favorite'),
        );

        return response()->json($result);
    }

    public function updateSize(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'price_key' => ['required', 'string', 'max:191'],
            'selected_size' => ['nullable', 'string', 'max:40'],
        ]);

        $result = $this->favorites->updateSize(
            userId: (int) $request->user()->id,
            priceKey: (string) $validated['price_key'],
            selectedSize: $validated['selected_size'] ?? null,
        );

        if ($result === null) {
            return response()->json(['ok' => false], 404);
        }

        return response()->json($result);
    }

    public function sync(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'items' => ['nullable', 'array', 'max:100'],
            'items.*.k' => ['required', 'string', 'max:191'],
            'items.*.f' => ['nullable', 'string', 'max:32'],
            'items.*.s' => ['nullable', 'string', 'max:120'],
            'items.*.sz' => ['nullable', 'string', 'max:40'],
            'items.*.p' => ['nullable', 'numeric', 'min:0'],
            'pending_alert' => ['nullable', 'array'],
            'pending_alert.k' => ['required_with:pending_alert', 'string', 'max:191'],
            'pending_alert.f' => ['nullable', 'string', 'max:32'],
            'pending_alert.s' => ['nullable', 'string', 'max:120'],
            'pending_alert.sz' => ['nullable', 'string', 'max:40'],
            'include_items' => ['nullable', 'boolean'],
        ]);

        $payload = $this->favorites->sync(
            userId: (int) $request->user()->id,
            incoming: (array) ($validated['items'] ?? []),
            pendingAlert: $validated['pending_alert'] ?? null,
            includeItems: $request->boolean('include_items'),
        );

        if (isset($payload['items']) && is_array($payload['items'])) {
            $payload['items'] = $this->proxyItemImages($payload['items']);
        }

        return response()->json($payload);
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function proxyItemImages(array $items): array
    {
        return array_map(static function (array $item): array {
            if (!empty($item['image_url']) && is_string($item['image_url'])) {
                $item['image_url'] = ImageProxyService::url($item['image_url'], 'card');
            }

            return $item;
        }, $items);
    }
}