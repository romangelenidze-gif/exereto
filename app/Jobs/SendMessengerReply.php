<?php

namespace App\Jobs;

use App\Services\MessengerFaq;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

final class SendMessengerReply implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(
        private string $page,
        private string $sender,
        private int $time,
        private string $messageHash,
        private string $topic,
    ) {}

    public static function allowed(string $page, string $sender, int $time): bool
    {
        $config = config('services.messenger');

        return self::validEvent($page, $sender, $time)
            && ($config['mode'] === 'live' || ($config['mode'] === 'test' && $sender === (string) $config['test_sender']));
    }

    public static function validEvent(string $page, string $sender, int $time): bool
    {
        $age = now()->getTimestampMs() - $time;

        return $age >= -60000 && $age <= 600000
            && preg_match('/^[1-9]\d{0,24}$/D', $page) && preg_match('/^[1-9]\d{0,24}$/D', $sender)
            && $page !== $sender && $page === (string) config('services.messenger.page_id');
    }

    public static function conversation(string $page, string $sender): string
    {
        return 'messenger.'.hash('sha256', $page.':'.$sender);
    }

    public function handle(): void
    {
        $config = config('services.messenger');
        $version = $config['version'];
        $key = self::conversation($this->page, $this->sender);
        if (! self::allowed($this->page, $this->sender, $this->time) || empty($config['token'])
            || ! preg_match('/^v\d+\.\d+$/D', $version) || Cache::has($key.'.paused')) {
            return;
        }

        $message = MessengerFaq::message($this->topic);
        if (! Cache::add($key.'.'.$this->messageHash, true, 86400)) {
            return;
        }
        if ($this->topic === 'operator') {
            Cache::put($key.'.paused', true, 86400);
        }
        if ($this->topic === 'fallback' && ! Cache::add($key.'.fallback', true, 86400)) {
            return;
        }
        if ($this->topic !== 'fallback') {
            Cache::put($key.'.fallback', true, 86400);
        }
        RateLimiter::attempt($key.'.replies', 8, function () use ($version, $config, $message): void {
            try {
                $response = Http::withToken($config['token'])->withoutRedirecting()->connectTimeout(2)->timeout(5)
                    ->post("https://graph.facebook.com/{$version}/{$this->page}/messages", [
                        'recipient' => ['id' => $this->sender],
                        'messaging_type' => 'RESPONSE',
                        'message' => $message,
                    ]);
                if (! $response->successful() || ! $response->json('message_id')) {
                    Log::warning('Messenger reply rejected', ['status' => $response->status()]);
                }
            } catch (\Throwable) {
                Log::warning('Messenger reply transport failed');
            }
        });
    }
}
