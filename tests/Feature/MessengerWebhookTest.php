<?php

namespace Tests\Feature;

use App\Jobs\SendMessengerReply;
use App\Services\MessengerFaq;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class MessengerWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/messenger/webhook';

    private bool $rejectReply = false;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.messenger' => [
            'mode' => 'test', 'page_id' => '123', 'test_sender' => '456', 'version' => 'v27.0',
            'secret' => str_repeat('s', 32), 'verify_token' => str_repeat('v', 32), 'token' => 'fake-token',
        ], 'queue.default' => 'sync', 'cache.default' => 'array']);
        Http::preventStrayRequests();
        Http::fake(['https://graph.facebook.com/*' => fn () => $this->rejectReply
            ? Http::response(['error' => ['code' => 190, 'error_subcode' => 463, 'message' => 'private']], 400)
            : Http::response(['message_id' => 'sent'])]);
    }

    private function webhook(array $message, array $event = [], bool $valid = true): TestResponse
    {
        $body = json_encode(['object' => 'page', 'entry' => [['id' => '123', 'messaging' => [$event + [
            'sender' => ['id' => '456'], 'recipient' => ['id' => '123'],
            'timestamp' => now()->getTimestampMs(), 'message' => $message + ['mid' => 'mid-1'],
        ]]]]], JSON_THROW_ON_ERROR);
        $signature = hash_hmac('sha256', $body, $valid ? config('services.messenger.secret') : 'wrong');

        return $this->call('POST', self::URL, [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.$signature,
        ], $body);
    }

    public function test_verification_requires_a_configured_secret_and_is_off_by_default(): void
    {
        $url = self::URL.'?hub.mode=subscribe&hub.challenge=12345&hub.verify_token=';
        $this->get($url.'wrong')->assertForbidden();
        $this->get($url.str_repeat('v', 32))->assertOk()->assertContent('12345');
        $this->webhook(['text' => 'hello'], valid: false)->assertForbidden();
        $this->postJson(self::URL, [])->assertForbidden();
        config(['services.messenger.mode' => 'off']);
        $this->get($url.str_repeat('v', 32))->assertNotFound();
        $this->webhook(['text' => 'hello'])->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_ignores_echoes_wrong_recipient_unlisted_sender_old_events_and_photos(): void
    {
        Queue::fake();
        $this->webhook(['is_echo' => true, 'text' => 'Hi'])->assertOk();
        $this->webhook(['text' => 'Hi'], ['recipient' => ['id' => '777']])->assertOk();
        $this->webhook(['text' => 'Hi'], ['sender' => ['id' => '777']])->assertOk();
        $this->webhook(['text' => 'Hi'], ['timestamp' => now()->subHour()->getTimestampMs()])->assertOk();
        $this->webhook(['attachments' => [['type' => 'image']]])->assertOk();
        $this->webhook(['quick_reply' => ['payload' => 'faq:fake']])->assertOk();
        Queue::assertNothingPushed();
    }

    public function test_signed_menu_is_sent_once_and_uses_a_bearer_token(): void
    {
        $this->webhook(['text' => 'გამარჯობა'])->assertOk();
        $this->webhook(['text' => 'გამარჯობა'])->assertOk();
        Http::assertSentCount(1);
        Artisan::call('messenger:pair --status');
        $this->assertStringContainsString('UTC accepted', Artisan::output());
        Http::assertSent(static fn (Request $request): bool => $request->url() === 'https://graph.facebook.com/v27.0/123/messages'
            && $request->hasHeader('Authorization', 'Bearer fake-token') && $request['recipient']['id'] === '456'
            && count($request['message']['quick_replies']) === 10 && $request['messaging_type'] === 'RESPONSE');
    }

    public function test_test_mode_status_reports_only_safe_stages_and_expires(): void
    {
        $this->webhook(['text' => 'private'], ['sender' => ['id' => '999999999']])->assertOk();
        Artisan::call('messenger:pair --status');
        $this->assertStringContainsString('tester_mismatch', Artisan::output());
        $this->assertStringNotContainsString('999999999', Artisan::output());
        $this->rejectReply = true;
        $this->webhook(['text' => 'მენიუ'])->assertOk();
        $this->assertSame(0, Artisan::call('messenger:pair --status'));
        $output = Artisan::output();
        foreach (['signed', 'allowed', 'dispatched', 'sending', 'rejected HTTP=400 code=190 subcode=463'] as $value) {
            $this->assertStringContainsString($value, $output);
        }
        foreach (['private', 'მენიუ', 'fake-token', 'mid-1'] as $value) {
            $this->assertStringNotContainsString($value, $output);
        }
        $this->travel(16)->minutes();
        Artisan::call('messenger:pair --status');
        $this->assertStringContainsString('graph -', Artisan::output());
        config(['services.messenger.mode' => 'live']);
        $this->artisan('messenger:pair --status')->assertFailed();
    }

    public function test_custom_answer_and_operator_pause_apply_only_to_the_requesting_user(): void
    {
        config(['services.messenger.mode' => 'live']);
        DB::table('page_contents')->insert(['key' => 'messenger.cost', 'page_slug' => 'messenger', 'value' => 'Custom reply']);
        $this->webhook(['text' => 'რა ღირს ტრანსპორტირება?'])->assertOk();
        Http::assertSent(static fn (Request $request): bool => $request['message']['text'] === 'Custom reply');
        $this->webhook(['mid' => 'two', 'quick_reply' => ['payload' => 'faq:operator']])->assertOk();
        $this->webhook(['mid' => 'three', 'text' => 'hello'])->assertOk();
        Http::assertSentCount(2);
        $this->webhook(['mid' => 'four', 'text' => 'hello'], ['sender' => ['id' => '789']])->assertOk();
        Http::assertSentCount(3);
    }

    public function test_all_questions_and_buttons_resolve_and_unknown_messages_do_not_repeat_the_menu(): void
    {
        foreach (MessengerFaq::TOPICS as $key => [, $question]) {
            $this->assertSame($key, MessengerFaq::topic($question, null));
            $this->assertSame($key, MessengerFaq::topic('', 'faq:'.$key));
        }
        $this->webhook(['text' => 'unknown'])->assertOk();
        $this->webhook(['mid' => 'two', 'text' => 'other'])->assertOk();
        Http::assertSentCount(1);
    }

    public function test_only_a_fresh_signed_code_can_identify_a_single_tester_without_sending(): void
    {
        Queue::fake();
        $this->artisan('messenger:pair')->assertFailed();
        config(['services.messenger.test_sender' => '']);
        $this->assertSame(0, Artisan::call('messenger:pair'));
        $this->assertSame(1, preg_match('/EX-[a-f0-9]{24}/', Artisan::output(), $matches));
        $message = ['text' => $matches[0]];
        $this->webhook($message, valid: false)->assertForbidden();
        $this->webhook($message, ['recipient' => ['id' => '999']])->assertOk();
        $this->webhook(['text' => 'hello'])->assertOk();
        $this->artisan('messenger:pair --result')->assertFailed();
        $this->webhook($message)->assertOk();
        $this->webhook($message, ['sender' => ['id' => '789']])->assertOk();
        $this->artisan('messenger:pair --result')->expectsOutput('MESSENGER_TEST_PSID=456')->assertSuccessful();
        $this->webhook($message)->assertOk();
        $this->artisan('messenger:pair --result')->assertFailed();
        $this->assertSame(0, Artisan::call('messenger:pair'));
        preg_match('/EX-[a-f0-9]{24}/', Artisan::output(), $matches);
        $this->travel(6)->minutes();
        $this->webhook(['text' => $matches[0]])->assertOk();
        $this->artisan('messenger:pair --result')->assertFailed();
        Queue::assertNothingPushed();
    }

    public function test_review_phrase_is_temporary_sender_scoped_and_revocable(): void
    {
        $reviewer = ['sender' => ['id' => '789']];
        $this->assertSame(0, Artisan::call('messenger:review'));
        $this->assertSame(1, preg_match('/REVIEW-[a-f0-9]{32}/', Artisan::output(), $matches));
        $phrase = ['text' => $matches[0]];
        $this->artisan('messenger:review')->assertFailed();
        $this->webhook($phrase, $reviewer, false)->assertForbidden();
        $this->webhook($phrase, $reviewer + ['timestamp' => now()->subHour()->getTimestampMs()]);
        $this->webhook(['text' => 'REVIEW-wrong'], $reviewer);
        $this->webhook(['text' => 'hello'], $reviewer);
        Http::assertNothingSent();
        $this->webhook($phrase, $reviewer);
        Http::assertSent(static fn (Request $request): bool => count($request['message']['quick_replies']) === 10
            && ! str_contains($request->body(), 'REVIEW-'));
        $this->webhook(['mid' => 'button', 'quick_reply' => ['payload' => 'faq:buy']], $reviewer);
        $this->webhook(['text' => 'menu'], ['sender' => ['id' => '888']]);
        Http::assertSentCount(2);
        $this->travel(61)->minutes();
        $this->webhook(['mid' => 'expired', 'text' => 'menu'], $reviewer);
        Http::assertSentCount(2);
        Queue::fake();
        $this->webhook($phrase + ['mid' => 'renew'], $reviewer);
        $this->artisan('messenger:review --revoke')->assertSuccessful();
        $this->webhook($phrase + ['mid' => 'revoked'], $reviewer);
        Queue::assertPushed(SendMessengerReply::class, 1);
        Queue::assertPushed(SendMessengerReply::class, static function (SendMessengerReply $job): bool {
            $job->handle();

            return true;
        });
        Http::assertSentCount(2);
        $this->artisan('messenger:review')->assertSuccessful();
        $this->webhook(['mid' => 'old-session', 'text' => 'menu'], $reviewer);
        $this->travel(15)->days();
        $this->artisan('messenger:review')->assertSuccessful();
        Queue::assertPushed(SendMessengerReply::class, 1);
        config(['services.messenger.mode' => 'live']);
        $this->artisan('messenger:review --revoke')->assertSuccessful();
        $this->artisan('messenger:review')->assertFailed();
    }

    public function test_disabling_the_bot_also_stops_pending_jobs(): void
    {
        Queue::fake();
        $this->webhook(['text' => 'Hi'])->assertOk();
        config(['services.messenger.mode' => 'off']);
        Queue::assertPushed(SendMessengerReply::class, static function (SendMessengerReply $job): bool {
            $job->handle();

            return true;
        });
        Http::assertNothingSent();
    }
}
