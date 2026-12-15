<?php

namespace Tests\Feature;

use App\Services\DiagnosticPrivacy;
use App\Services\SystemMonitorService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use RuntimeException;
use Tests\TestCase;

class DiagnosticPrivacyTest extends TestCase
{
    use RefreshDatabase;

    public function test_recording_a_slow_request_does_not_change_its_signature_or_tracking_parameters(): void
    {
        $tracking = 'https://go.linkwi.se/z/123/CD456/?lnkurl=https%3A%2F%2Fexample.org%2F%3Fx%3D1%26y%3D2';
        $url = URL::signedRoute('ru.feed-product.show', [
            'feed' => 'notos', 'sku' => 'SKU-42', 'next' => $tracking, 'q' => 'private',
        ]);
        $request = $this->matchedRequest($url);

        SystemMonitorService::recordSlowRequest($request, 200, 2010);

        $this->assertDatabaseHas('system_slow_events', [
            'type' => 'request', 'signature' => 'GET /ru/product/notos/SKU-42',
            'duration_ms' => 2010, 'context' => 'HTTP 200',
        ]);
        $this->assertTrue($request->hasValidSignature());
        $this->assertSame($tracking, $request->query('next'));
        $this->assertSame($url, $request->fullUrl());
    }

    public function test_diagnostic_paths_omit_tokens_query_strings_and_unknown_paths(): void
    {
        foreach ([
            '/ru/reset-password/secret?email=private@example.org' => '/ru/reset-password/{token}',
            '/alerts/unsubscribe/secret' => '/alerts/unsubscribe/{token}',
            '/email/verify/14/secret?signature=private' => '/email/verify/{id}/{hash}',
            '/ka/category/dresses?brands[]=private' => '/ka/category/dresses',
            '/product-search?q=private' => '/product-search',
            '/en/reset-password/secret' => '/en/{any?}',
        ] as $url => $expected) {
            $this->assertSame($expected, DiagnosticPrivacy::requestPath($this->matchedRequest($url)));
        }

        $webhook = $this->matchedRequest('/api/telegram/webhook/secret', 'POST');
        $this->assertSame('/api/telegram/webhook/{secret}', DiagnosticPrivacy::requestPath($webhook));
        $this->assertSame('/[unmatched]', DiagnosticPrivacy::requestPath(Request::create('/private')));
    }

    public function test_sql_and_console_diagnostics_exclude_values_and_arguments(): void
    {
        $this->assertSame('feeds:sync-all', DiagnosticPrivacy::commandName(['artisan', 'feeds:sync-all', '--token=secret']));
        $this->assertSame('artisan', DiagnosticPrivacy::commandName(['artisan', '--token=secret']));
        $this->assertSame('select * from users where name = ? and email = ? and id = ?',
            DiagnosticPrivacy::sql("select *\n from users where name = 'O''Neil' and email = \"private@example.org\" and id = ?"));
        $this->assertSame('select ?', DiagnosticPrivacy::sql("select 'truncated secret"));

        $event = new QueryExecuted("select 'private' where id = ?", ['private binding'], 900, DB::connection());
        event($event);
        $this->assertDatabaseHas('system_slow_events', [
            'type' => 'sql', 'signature' => '[cli] select ? where id = ?', 'duration_ms' => 900,
        ]);
        $this->assertSame("select 'private' where id = ?", $event->sql);
        $this->assertSame(['private binding'], $event->bindings);
    }

    public function test_file_log_filters_nested_context_and_exceptions_without_modifying_input(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'log-test-');
        $url = 'https://example.org/botPrivateKey/sendMessage?token=private';
        $context = [
            'query' => 'private search',
            'status' => 503,
            'exception' => new RuntimeException("Failed at {$url}"),
            'nested' => ['password' => 'private password', 'api_key' => 'private key'],
        ];

        try {
            $logger = Log::build(['path' => $path] + config('logging.channels.single'));
            $logger->error('Feed unavailable for private@example.org Bearer private-token /product-search?term=private', $context);
            $logger->getLogger()->close();
            $text = file_get_contents($path);
            $this->assertStringNotContainsStringIgnoringCase('private', $text);
            $this->assertStringContainsString('Feed unavailable', $text);
            $this->assertStringContainsString('RuntimeException', $text);
            $this->assertStringContainsString('"status":503', $text);
            $this->assertSame("Failed at {$url}", $context['exception']->getMessage());
        } finally {
            unlink($path);
        }
    }

    private function matchedRequest(string $url, string $method = 'GET'): Request
    {
        $request = Request::create($url, $method);
        $route = app('router')->getRoutes()->match($request);
        $request->setRouteResolver(fn () => $route);

        return $request;
    }
}
