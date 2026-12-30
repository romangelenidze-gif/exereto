<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

final class MessengerReviewAccess
{
    public static function issue(string $page): ?string
    {
        $phrase = 'REVIEW-'.bin2hex(random_bytes(16));

        return Cache::add('messenger.review.'.$page, hash('sha256', $phrase), now()->addDays(14)) ? $phrase : null;
    }

    public static function revoke(string $page): void
    {
        Cache::forget('messenger.review.'.$page);
    }

    public static function authorize(string $page, string $sender, ?string $phrase = null): bool
    {
        if (config('services.messenger.mode') !== 'test') {
            return false;
        }
        $digest = Cache::get('messenger.review.'.$page);
        if (! is_string($digest)) {
            return false;
        }
        $session = 'messenger.review.session.'.hash('sha256', $digest.':'.$page.':'.$sender);
        if ($phrase === null) {
            return Cache::has($session);
        }

        return hash_equals($digest, hash('sha256', $phrase)) && Cache::put($session, true, 3600);
    }
}
