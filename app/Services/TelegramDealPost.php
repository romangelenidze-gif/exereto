<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

final class TelegramDealPost
{
    public function __construct(private CurrencyService $currency) {}

    /** @param array{price:float,previous:float,percent:int,brand:string,store?:?string} $card */
    public function caption(array $card, string $title): string
    {
        $rateDate = $this->currency->rateDate();
        $showGel = $rateDate && $rateDate >= today()->subDays(5)->toDateString() && $rateDate <= today()->toDateString();
        $price = $this->currency->format($card['price'], 'EUR');
        $previous = $this->currency->format($card['previous'], 'EUR');
        $saving = $this->currency->format($card['previous'] - $card['price'], 'EUR');
        if ($showGel) {
            $price = '≈ '.$this->currency->format($card['price'], 'GEL').' ('.$price.')';
            $previous = '≈ '.$this->currency->format($card['previous'], 'GEL').' ('.$previous.')';
            $saving = '≈ '.$this->currency->format($card['previous'] - $card['price'], 'GEL');
        }

        $brand = $card['brand'] === '' ? '' : ' | '.e(mb_strtoupper($card['brand']));
        $lines = [
            "<b>🔥 −{$card['percent']}%{$brand}</b>",
            e(mb_substr($title, 0, 300)),
            '',
            "💰 ახლა <b>{$price}</b>",
            "წინა ფასი <s>{$previous}</s>",
            "✨ დაზოგე {$saving}",
        ];

        if (! empty($card['store'])) {
            $lines[] = '🛍 მაღაზია · '.e(ucfirst($card['store']));
        }

        return implode("\n", $lines);
    }

    public function sendPrivateTest(string $caption, string $photo, string $url): bool
    {
        $chat = trim((string) config('services.telegram.admin_chat_id'));

        return preg_match('/^[1-9][0-9]*$/D', $chat) && $this->send($chat, $caption, $photo, $url);
    }

    public function sendToChannel(string $caption, string $photo, string $url): bool
    {
        $channel = trim((string) config('services.telegram_deals.channel'));

        return config('services.telegram_deals.enabled') === true
            && preg_match('/^@[a-zA-Z][a-zA-Z0-9_]{3,31}$/D', $channel)
            && $this->send($channel, $caption, $photo, $url);
    }

    private function send(string $chat, string $caption, string $photo, string $url): bool
    {
        $token = trim((string) config('services.telegram_deals.bot_token'));
        if ($token === '') {
            return false;
        }

        try {
            $response = Http::connectTimeout(4)->timeout(15)->post("https://api.telegram.org/bot{$token}/sendPhoto", [
                'chat_id' => $chat,
                'photo' => $photo,
                'caption' => $caption,
                'parse_mode' => 'HTML',
                'reply_markup' => ['inline_keyboard' => [[['text' => 'შეთავაზების ნახვა →', 'url' => $url]]]],
            ]);

            return $response->successful() && $response->json('ok') === true;
        } catch (ConnectionException) {
            return false;
        }
    }
}
