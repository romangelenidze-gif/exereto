<?php

namespace App\Services;

final class SupportContacts
{
    public static function telegramChannel(): ?string
    {
        $channel = ltrim(trim((string) config('services.telegram.channel')), '@');

        return app()->isLocale('ka') && preg_match('/^[a-zA-Z][a-zA-Z0-9_]{3,31}$/D', $channel)
            ? 'https://t.me/'.$channel
            : null;
    }

    /** @return array{telegram?:string, whatsapp?:string, messenger?:string} */
    public static function links(?string $productUrl = null): array
    {
        $links = [];
        $telegram = ltrim(trim((string) config('services.telegram.username')), '@');
        $phone = preg_replace('/[\s()-]+/', '', trim((string) config('services.whatsapp.phone')));
        $page = trim((string) config('services.messenger.page'));

        if (($channel = self::telegramChannel()) !== null) {
            $links['telegram'] = $channel.'?direct';
        } elseif (preg_match('/^[a-zA-Z][a-zA-Z0-9_]{3,31}$/D', $telegram) && strtolower($telegram) !== 'buyer_greece_bot') {
            $links['telegram'] = 'https://t.me/'.$telegram;
        }
        if (preg_match('/^\+?([1-9][0-9]{6,14})$/D', $phone, $matches) && $matches[1] !== '306900000000') {
            $links['whatsapp'] = 'https://wa.me/'.$matches[1];
            if ($productUrl !== null) {
                $message = __('Здравствуйте! Нужна помощь с поиском товара:').' '.preg_split('/[?#]/', $productUrl, 2)[0];
                $links['whatsapp'] .= '?text='.rawurlencode($message);
            }
        }
        if (preg_match('/^[a-zA-Z0-9][a-zA-Z0-9.]*$/D', $page) && strtolower($page) !== 'buyer.greece') {
            $links['messenger'] = 'https://m.me/'.$page;
        }

        return $links;
    }
}
