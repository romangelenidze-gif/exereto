<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

final class MessengerPairing
{
    private static function key(string $page): string
    {
        return 'messenger.pair.'.$page;
    }

    public static function start(string $page): string
    {
        $code = 'EX-'.bin2hex(random_bytes(12));
        Cache::put(self::key($page), hash('sha256', $code), 300);

        return $code;
    }

    public static function capture(string $page, string $sender, string $text): void
    {
        $hash = hash('sha256', $text);
        if (hash_equals((string) Cache::get(self::key($page)), $hash)) {
            Cache::add(self::key($page).'.'.$hash, encrypt($sender), 300);
        }
    }

    public static function result(string $page): ?string
    {
        $key = self::key($page);
        $hash = Cache::get($key);
        $value = $hash ? Cache::get($key.'.'.$hash) : null;
        if ($value === null) {
            return null;
        }
        Cache::forget($key);
        Cache::forget($key.'.'.$hash);

        return decrypt($value);
    }
}
