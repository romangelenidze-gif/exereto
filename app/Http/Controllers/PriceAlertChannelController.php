<?php

namespace App\Http\Controllers;

use App\Models\UserAlertPreference;
use App\Models\UserPushSubscription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\View\View;

class PriceAlertChannelController extends Controller
{
    public function updatePreferences(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email_enabled' => ['nullable', 'boolean'],
            'telegram_enabled' => ['nullable', 'boolean'],
            'push_enabled' => ['nullable', 'boolean'],
            'min_drop_percent' => ['nullable', 'integer', 'in:5,10,15,20,30,40,50'],
        ]);

        $pref = UserAlertPreference::forUser($request->user());
        if (array_key_exists('email_enabled', $validated)) {
            $pref->email_enabled = (bool) $validated['email_enabled'];
        }
        if (array_key_exists('telegram_enabled', $validated)) {
            $pref->telegram_enabled = (bool) $validated['telegram_enabled'] && !empty($pref->telegram_chat_id);
        }
        if (array_key_exists('push_enabled', $validated)) {
            $pref->push_enabled = (bool) $validated['push_enabled'];
        }
        if (array_key_exists('min_drop_percent', $validated)) {
            $pct = $validated['min_drop_percent'];
            $pref->min_drop_percent = ($pct === null || (int) $pct <= 5) ? null : (int) $pct;
        }
        if (in_array(app()->getLocale(), ['en', 'ru', 'ka'], true)) {
            $pref->preferred_locale = app()->getLocale();
        }
        $pref->save();

        return response()->json([
            'ok' => true,
            'email_enabled' => $pref->email_enabled,
            'telegram_enabled' => $pref->telegram_enabled,
            'push_enabled' => $pref->push_enabled,
            'min_drop_percent' => $pref->min_drop_percent ?? 5,
        ]);
    }

    public function saveCategoryAlert(Request $request, \App\Services\CurrencyService $currency): JsonResponse
    {
        $validated = $request->validate([
            'category_slug' => ['required', 'string', 'max:120', 'regex:/^[a-z0-9\-]+$/i'],
            'category_name' => ['nullable', 'string', 'max:180'],
            'min_drop_percent' => ['required', 'integer', 'in:15,20,30,40,50'],
            'max_price' => ['nullable', 'numeric', 'min:1', 'max:100000'],
            'in_stock_only' => ['nullable', 'boolean'],
        ]);

        $user = $request->user();
        $slug = mb_strtolower(trim((string) $validated['category_slug']));
        $maxPriceEur = isset($validated['max_price']) && $validated['max_price'] !== null
            ? round($currency->toEur((float) $validated['max_price']), 2)
            : null;

        $alert = \App\Models\UserCategoryAlert::updateOrCreate(
            ['user_id' => $user->id, 'category_slug' => $slug],
            [
                'category_name' => trim((string) ($validated['category_name'] ?? '')) ?: null,
                'min_drop_percent' => (int) $validated['min_drop_percent'],
                'max_price_eur' => $maxPriceEur,
                'in_stock_only' => array_key_exists('in_stock_only', $validated) ? (bool) $validated['in_stock_only'] : true,
            ]
        );

        $pref = UserAlertPreference::forUser($user);
        if (in_array(app()->getLocale(), ['en', 'ru', 'ka'], true)) {
            $pref->preferred_locale = app()->getLocale();
            $pref->save();
        }

        $anyChannel = $pref->email_enabled
            || ($pref->telegram_enabled && !empty($pref->telegram_chat_id))
            || $pref->push_enabled;

        return response()->json([
            'ok' => true,
            'alert' => [
                'category_slug' => $alert->category_slug,
                'min_drop_percent' => $alert->min_drop_percent,
                'max_price_eur' => $alert->max_price_eur,
                'in_stock_only' => $alert->in_stock_only,
            ],
            'channels_disabled' => !$anyChannel,
        ]);
    }

    public function deleteCategoryAlert(Request $request, string $slug): JsonResponse
    {
        $cleanSlug = mb_strtolower(trim($slug));
        \App\Models\UserCategoryAlert::query()
            ->where('user_id', $request->user()->id)
            ->where('category_slug', $cleanSlug)
            ->delete();

        return response()->json(['ok' => true]);
    }

    public function createTelegramLink(Request $request): JsonResponse
    {
        $botUsername = ltrim(trim((string) config('services.telegram.bot_username', '')), '@');
        if ($botUsername === '') {
            return response()->json(['ok' => false, 'message' => 'Telegram bot is not configured.'], 422);
        }

        $pref = UserAlertPreference::forUser($request->user());
        $token = Str::random(32);
        $pref->telegram_link_token = $token;
        $pref->telegram_link_expires_at = now()->addMinutes(30);
        if (in_array(app()->getLocale(), ['en', 'ru', 'ka'], true)) {
            $pref->preferred_locale = app()->getLocale();
        }
        $pref->save();

        return response()->json([
            'ok' => true,
            'url' => "https://t.me/{$botUsername}?start={$token}",
        ]);
    }

    public function disconnectTelegram(Request $request): JsonResponse
    {
        $pref = UserAlertPreference::forUser($request->user());
        $pref->telegram_enabled = false;
        $pref->telegram_chat_id = null;
        $pref->telegram_username = null;
        $pref->telegram_link_token = null;
        $pref->telegram_link_expires_at = null;
        $pref->save();

        return response()->json(['ok' => true]);
    }

    public function subscribePush(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'endpoint' => ['required', 'url', 'max:2000'],
            'keys.p256dh' => ['required', 'string', 'max:255'],
            'keys.auth' => ['required', 'string', 'max:255'],
            'content_encoding' => ['nullable', 'string', 'max:32'],
        ]);

        $user = $request->user();
        $endpoint = (string) $validated['endpoint'];
        $hash = hash('sha256', $endpoint);

        UserPushSubscription::updateOrCreate(
            ['user_id' => $user->id, 'endpoint_hash' => $hash],
            [
                'endpoint' => $endpoint,
                'public_key' => (string) $validated['keys']['p256dh'],
                'auth_token' => (string) $validated['keys']['auth'],
                'content_encoding' => (string) ($validated['content_encoding'] ?? 'aes128gcm'),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
            ]
        );

        $pref = UserAlertPreference::forUser($user);
        $pref->push_enabled = true;
        if (in_array(app()->getLocale(), ['en', 'ru', 'ka'], true)) {
            $pref->preferred_locale = app()->getLocale();
        }
        $pref->save();

        return response()->json(['ok' => true, 'push_enabled' => true]);
    }

    public function unsubscribePush(Request $request): JsonResponse
    {
        $user = $request->user();
        $endpoint = trim((string) $request->input('endpoint', ''));

        if ($endpoint !== '') {
            UserPushSubscription::where('user_id', $user->id)
                ->where('endpoint_hash', hash('sha256', $endpoint))
                ->delete();
        } else {
            UserPushSubscription::where('user_id', $user->id)->delete();
        }

        $remaining = UserPushSubscription::where('user_id', $user->id)->count();
        $pref = UserAlertPreference::forUser($user);
        if ($remaining === 0) {
            $pref->push_enabled = false;
            $pref->save();
        }

        return response()->json(['ok' => true, 'push_enabled' => $pref->push_enabled]);
    }

    /**
     * 1-клик GDPR отписка от email-дайджеста без входа.
     */
    public function unsubscribe(string $token): View
    {
        $pref = UserAlertPreference::where('unsubscribe_token', $token)->first();
        $found = false;

        if ($pref) {
            $pref->email_enabled = false;
            $pref->save();
            $found = true;
        }

        return view('public.alert-unsubscribed', ['found' => $found]);
    }

    /**
     * Telegram Bot Webhook: привязка /start <token> и отписка /stop.
     */
    public function telegramWebhook(Request $request, string $secret): Response
    {
        $expected = (string) config('services.telegram.webhook_secret', '');
        if ($expected === '' || !hash_equals($expected, $secret)) {
            return response('Forbidden', 403);
        }

        $message = $request->input('message');
        if (!is_array($message)) {
            return response('OK', 200);
        }

        $chatId = (string) ($message['chat']['id'] ?? '');
        $text = trim((string) ($message['text'] ?? ''));
        $username = isset($message['from']['username']) ? (string) $message['from']['username'] : null;

        if ($chatId === '' || $text === '') {
            return response('OK', 200);
        }

        if (preg_match('/^\/start\s+([A-Za-z0-9]{16,64})$/', $text, $m)) {
            $token = $m[1];
            $pref = UserAlertPreference::where('telegram_link_token', $token)
                ->where(function ($q): void {
                    $q->whereNull('telegram_link_expires_at')
                        ->orWhere('telegram_link_expires_at', '>=', now());
                })
                ->first();

            if ($pref) {
                $pref->telegram_chat_id = $chatId;
                $pref->telegram_username = $username;
                $pref->telegram_enabled = true;
                $pref->telegram_link_token = null;
                $pref->telegram_link_expires_at = null;
                $pref->save();

                $reply = match ($pref->preferred_locale) {
                    'en' => "✅ Telegram connected to Exereto!\nWe will notify you here when tracked products drop in price.\nSend /stop anytime to unsubscribe.",
                    'ka' => "✅ Telegram დაუკავშირდა Exereto-ს!\nაქ მიიღებთ შეტყობინებას, როცა რჩეულ პროდუქტებზე ფასი დაიკლებს.\nგამოსართავად გამოგზავნეთ /stop.",
                    default => "✅ Telegram подключён к Exereto!\nМы пришлём уведомление сюда, как только снизится цена на отслеживаемые товары.\nДля отключения отправьте /stop.",
                };
                $this->replyTelegram($chatId, $reply);
            } else {
                $this->replyTelegram($chatId, 'Ссылка устарела. Откройте Избранное на exereto.com и нажмите «Подключить Telegram» ещё раз.');
            }
        } elseif (str_starts_with(mb_strtolower($text), '/stop')) {
            UserAlertPreference::where('telegram_chat_id', $chatId)->update([
                'telegram_enabled' => false,
                'telegram_chat_id' => null,
            ]);
            $this->replyTelegram($chatId, '🔕 Уведомления Exereto отключены. Вы всегда можете включить их снова на exereto.com.');
        }

        return response('OK', 200);
    }

    private function replyTelegram(string $chatId, string $text): void
    {
        $token = (string) config('services.telegram.bot_token');
        if ($token === '') {
            return;
        }
        try {
            Http::timeout(8)->post("https://api.telegram.org/bot{$token}/sendMessage", [
                'chat_id' => $chatId,
                'text' => $text,
            ]);
        } catch (\Throwable) {
            // Silent ignore on webhook reply failure
        }
    }
}
