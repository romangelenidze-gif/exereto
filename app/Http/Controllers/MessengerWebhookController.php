<?php

namespace App\Http\Controllers;

use App\Jobs\SendMessengerReply;
use App\Services\MessengerDiagnostics;
use App\Services\MessengerFaq;
use App\Services\MessengerPairing;
use App\Services\MessengerReviewAccess;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;

final class MessengerWebhookController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $config = config('services.messenger');
        if (! $request->isMethod('POST') && ! $request->isMethod('GET')) {
            return response('', 405);
        }
        if (! in_array($config['mode'], ['test', 'live'], true)) {
            return response('', 404);
        }
        if ($request->isMethod('GET')) {
            $token = (string) $config['verify_token'];
            $challenge = $request->query('hub_challenge');
            $given = $request->query('hub_verify_token');
            if ($request->query('hub_mode') !== 'subscribe' || strlen($token) < 32 || ! is_string($given)
                || ! hash_equals($token, $given) || ! is_string($challenge) || ! preg_match('/^\d{1,100}$/D', $challenge)) {
                return response('', 403);
            }

            return response($challenge, 200, ['Content-Type' => 'text/plain', 'Cache-Control' => 'no-store', 'X-Accel-Expires' => '0']);
        }

        $body = $request->getContent();
        if (strlen($body) > 1048576) {
            return response('', 413);
        }
        $secret = (string) $config['secret'];
        if (strlen($secret) < 32 || ! hash_equals('sha256='.hash_hmac('sha256', $body, $secret), (string) $request->header('X-Hub-Signature-256'))) {
            return response('', 403);
        }
        $payload = json_decode($body, true, 32);
        if (($payload['object'] ?? null) !== 'page' || ! is_array($payload['entry'] ?? null)) {
            return response('', 400);
        }

        $page = (string) $config['page_id'];
        MessengerDiagnostics::record('webhook', 'signed');
        foreach ($payload['entry'] as $entry) {
            if (($entry['id'] ?? null) !== $page || ! is_array($entry['messaging'] ?? null)) {
                MessengerDiagnostics::record('webhook', 'other_page_or_no_messaging');

                continue;
            }
            foreach ($entry['messaging'] as $event) {
                if (is_array($event)) {
                    $this->receive($page, $event);
                }
            }
        }

        return response('OK');
    }

    /** @param array<string,mixed> $event */
    private function receive(string $page, array $event): void
    {
        $message = $event['message'] ?? null;
        $sender = $event['sender']['id'] ?? null;
        $time = $event['timestamp'] ?? null;
        if (! is_array($message) || ! is_string($sender) || ! is_int($time)
            || ! is_string($message['mid'] ?? null) || $message['mid'] === '' || ! empty($message['is_echo'])
            || ($event['recipient']['id'] ?? null) !== $page) {
            return;
        }

        $text = $message['text'] ?? '';
        $payload = $message['quick_reply']['payload'] ?? null;
        if (! is_string($text) || ($payload !== null && ! is_string($payload))) {
            return;
        }
        if (preg_match('/^EX-[a-f0-9]{24}$/D', trim($text))) {
            if (config('services.messenger.mode') === 'test' && blank(config('services.messenger.test_sender'))
                && SendMessengerReply::validEvent($page, $sender, $time)) {
                MessengerPairing::capture($page, $sender, trim($text));
            }

            return;
        }
        if (str_starts_with(trim($text), 'REVIEW-')) {
            if ($payload !== null || ! SendMessengerReply::validEvent($page, $sender, $time)
                || ! MessengerReviewAccess::authorize($page, $sender, trim($text))) {
                return;
            }
            $text = 'menu';
        }
        if (! SendMessengerReply::allowed($page, $sender, $time)) {
            MessengerDiagnostics::record('filter', SendMessengerReply::validEvent($page, $sender, $time) ? 'tester_mismatch' : 'invalid_id_or_timestamp');

            return;
        }
        $topic = MessengerFaq::topic($text, $payload);
        $key = SendMessengerReply::conversation($page, $sender);
        if ($topic === null) {
            if ($payload !== null || ! empty($message['attachments']) || trim($text) === '' || str_contains($text, '://')) {
                return;
            }
            $topic = 'fallback';
        }
        $hash = hash('sha256', $message['mid']);
        if (Cache::has($key.'.paused')) {
            MessengerDiagnostics::record('filter', 'operator_pause');

            return;
        }
        if (Cache::has($key.'.'.$hash)) {
            MessengerDiagnostics::record('filter', 'duplicate');

            return;
        }
        MessengerDiagnostics::record('filter', 'allowed');
        SendMessengerReply::dispatch($page, $sender, $time, $hash, $topic);
        MessengerDiagnostics::record('dispatch', 'dispatched');
    }
}
