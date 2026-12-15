<?php

namespace App\Services\Monitoring;

use App\Services\DiagnosticPrivacy;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

final class TelegramNotifier
{
    private function token(): string
    {
        return trim((string) config('services.telegram.bot_token', ''));
    }

    private function chatId(): string
    {
        return trim((string) config('services.telegram.admin_chat_id', ''));
    }

    public function configured(): bool
    {
        return $this->token() !== '' && $this->chatId() !== '';
    }

    public static function dashboardLink(): string
    {
        $url = rtrim((string) config('app.url', 'https://exereto.com'), '/').'/admin/system-command-center';

        return '<a href="'.e($url).'">Открыть Командный пункт →</a>';
    }

    public function alert(string $dedupKey, string $title, string $body, int $cooldownMinutes = 60): bool
    {
        if (! $this->configured()) {
            return false;
        }

        $lockKey = 'sysmon:alert:'.md5($dedupKey);
        $expires = now()->addMinutes($cooldownMinutes);
        try {
            $store = Cache::store();
            $acquired = $store->add($lockKey, 1, $expires);
        } catch (\Throwable) {
            // On this single VPS a local cooldown keeps alerts working during a Redis outage.
            $store = Cache::store('file');
            $acquired = rescue(fn () => $store->add($lockKey, 1, $expires), false);
        }
        if (! $acquired) {
            return false;
        }

        $msg = '🚨 <b>Exereto Alert: '.e($title)."</b>\n\n{$body}\n\n".self::dashboardLink();

        $res = $this->send($msg);
        if (! $res['ok']) {
            rescue(fn () => $store->forget($lockKey), false, report: false);

            return false;
        }

        return true;
    }

    /**
     * @return array{ok: bool, error: ?string}
     */
    public function send(string $htmlMessage): array
    {
        if (! $this->configured()) {
            return ['ok' => false, 'error' => 'Не задан TELEGRAM_BOT_TOKEN или TELEGRAM_ADMIN_CHAT_ID в .env'];
        }

        $token = $this->token();
        try {
            $res = Http::connectTimeout(4)
                ->timeout(10)
                ->post("https://api.telegram.org/bot{$token}/sendMessage", [
                    'chat_id' => $this->chatId(),
                    'text' => $htmlMessage,
                    'parse_mode' => 'HTML',
                    'disable_web_page_preview' => true,
                ]);

            if ($res->successful() && $res->json('ok') === true) {
                return ['ok' => true, 'error' => null];
            }

            return ['ok' => false, 'error' => $res->successful() ? 'Telegram did not confirm delivery' : 'HTTP '.$res->status()];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => mb_substr(DiagnosticPrivacy::message($e->getMessage()), 0, 180)];
        }
    }
}
