<?php

namespace App\Services\Feeds;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use RuntimeException;

class TranslationPilotQuota
{
    public const INTERVAL_SECONDS = 10;

    public const RETRYABLE = 1001;

    public static function dailyLimit(): int
    {
        return max(0, (int) config('services.gemini.pilot_daily_limit'));
    }

    private const STATE = 'translations/ka-v2/quota.json';

    private const TIMEZONE = 'America/Los_Angeles';

    /** @return array{used:?int,limit:int,blocked_until:?string} */
    public function usage(): array
    {
        $limit = self::dailyLimit();
        try {
            $state = $this->read();
            $now = now(self::TIMEZONE);

            return [
                'used' => $state['day'] === $now->toDateString() ? $state['attempts'] : 0,
                'limit' => $limit,
                'blocked_until' => $state['blocked_until'] > $now->timestamp
                    ? gmdate('Y-m-d H:i:s', $state['blocked_until']).' UTC' : null,
            ];
        } catch (\Throwable) {
            return ['used' => null, 'limit' => $limit, 'blocked_until' => null];
        }
    }

    /** Called under the pilot command lock, before each outgoing attempt. */
    public function reserve(int $interval = self::INTERVAL_SECONDS): void
    {
        $state = $this->read();
        $now = now(self::TIMEZONE);
        if ($state['blocked_until'] > $now->timestamp) {
            throw new RuntimeException('Gemini cooldown until '.gmdate('Y-m-d H:i:s', $state['blocked_until']).' UTC.');
        }
        $limit = self::dailyLimit();
        if ($limit === 0) {
            throw new RuntimeException('Pilot requests disabled.');
        }
        if ($state['day'] === $now->toDateString() && $state['attempts'] >= $limit) {
            throw new RuntimeException('Pilot daily limit reached. Next reset '.$now->copy()->addDay()->startOfDay()->utc()->toDateTimeString().' UTC.');
        }
        $delay = $state['next_at'] - $now->timestamp;
        if ($delay > 0) {
            Sleep::sleep($delay);
        }

        $now = now(self::TIMEZONE);
        $state['attempts'] = $state['day'] === $now->toDateString() ? $state['attempts'] + 1 : 1;
        $state['day'] = $now->toDateString();
        $state['next_at'] = $now->timestamp + max(self::INTERVAL_SECONDS, $interval);
        $this->save($state);
    }

    public function block(?Response $response, int $attempt = 1): never
    {
        $now = now(self::TIMEZONE);
        $reason = $response === null ? 'Gemini connection failed' : 'Gemini HTTP '.$response->status();
        $header = trim((string) $response?->header('Retry-After'));
        $seconds = ctype_digit($header) ? (int) $header : (strtotime($header) ?: 0) - $now->timestamp;
        foreach ((array) $response?->json('error.details', []) as $detail) {
            if (preg_match('/^(\d+(?:\.\d+)?)s$/', (string) ($detail['retryDelay'] ?? ''), $matches)) {
                $seconds = max($seconds, (int) ceil((float) $matches[1]));
            }
        }
        if (preg_match('/per[_ -]?day|daily|requests_per_day/i', (string) $response?->body())) {
            $seconds = max($seconds, $now->copy()->addDay()->startOfDay()->timestamp - $now->timestamp);
        }

        $state = $this->read();
        if ($response?->status() !== 429) {
            $seconds = max($seconds, 15 * (2 ** min(2, $attempt - 1)));
            if ($seconds <= 60) {
                $state['next_at'] = $now->timestamp + $seconds;
                $this->save($state);
                if ($response === null) {
                    throw new GeminiConnectionFailure("{$reason}. Wait {$seconds}s before another attempt.", self::RETRYABLE);
                }
                throw new RuntimeException("{$reason}. Wait {$seconds}s before another attempt.", self::RETRYABLE);
            }
        }
        $state['blocked_until'] = $now->timestamp + max(300, $seconds);
        $this->save($state);
        throw new RuntimeException($reason.'. Cooldown until '.gmdate('Y-m-d H:i:s', $state['blocked_until']).' UTC.');
    }

    /** @return array{day:string,attempts:int,next_at:int,blocked_until:int} */
    private function read(): array
    {
        $disk = Storage::disk('local');
        if (! $disk->exists(self::STATE)) {
            $today = now(self::TIMEZONE)->startOfDay();
            $attempts = $latest = 0;
            foreach ($disk->allFiles(dirname(self::STATE)) as $path) {
                if (preg_match('~/batch-\d+\.json$~', $path)) {
                    $modified = $disk->lastModified($path);
                    $attempts += (int) ($modified >= $today->timestamp);
                    $latest = max($latest, $modified);
                }
            }

            return ['day' => $today->toDateString(), 'attempts' => $attempts, 'next_at' => min(now()->timestamp, $latest) + self::INTERVAL_SECONDS, 'blocked_until' => 0];
        }

        return json_decode($disk->get(self::STATE), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param array{day:string,attempts:int,next_at:int,blocked_until:int} $state */
    private function save(array $state): void
    {
        if (! Storage::disk('local')->put(self::STATE, json_encode($state, JSON_THROW_ON_ERROR))) {
            throw new RuntimeException('Cannot persist pilot quota.');
        }
    }
}
