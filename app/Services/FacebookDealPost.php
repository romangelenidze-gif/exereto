<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

final class FacebookDealPost
{
    private function client(): PendingRequest
    {
        return Http::baseUrl('https://graph.facebook.com/'.config('services.facebook_deals.version'))
            ->withToken(trim((string) config('services.facebook_deals.token')))
            ->withoutRedirecting()->connectTimeout(4)->timeout(15);
    }

    public function check(): string
    {
        $id = (string) config('services.facebook_deals.page_id');
        if (! preg_match('/^[1-9]\d+$/D', $id) || ! preg_match('/^v\d+\.\d+$/D', (string) config('services.facebook_deals.version'))
            || blank(config('services.facebook_deals.token'))) {
            return 'Проверьте Page ID, токен и версию Graph API.';
        }

        try {
            $response = $this->client()->get('me', ['fields' => 'id,name']);
        } catch (ConnectionException) {
            return 'Нет соединения с Graph API.';
        }
        if (! $response->successful() || ! $response->json('id')) {
            return sprintf('HTTP %d, код Meta %d', $response->status(), (int) $response->json('error.code'));
        }

        return (string) $response->json('id') === $id ? '' : 'Токен не соответствует Page ID.';
    }

    public function sendToChannel(string $caption, string $photo, string $url): bool
    {
        if (config('services.facebook_deals.enabled') !== true || $this->check() !== '') {
            return false;
        }
        $text = html_entity_decode(strip_tags($caption), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        try {
            $response = $this->client()->asForm()->post(config('services.facebook_deals.page_id').'/photos', [
                'url' => $photo,
                'caption' => $text."\n\n👉 შეთავაზების ნახვა → ".$url,
            ]);

            return $response->successful() && filled($response->json('id'));
        } catch (ConnectionException) {
            return false;
        }
    }
}
