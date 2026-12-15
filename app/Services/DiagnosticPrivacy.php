<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;

final class DiagnosticPrivacy
{
    /** Only for diagnostic copies. Never use to build navigation or partner URLs. */
    public static function requestPath(Request $request): string
    {
        $route = $request->route();
        if (! $route instanceof Route) {
            return '/[unmatched]';
        }

        // These public routes constrain every parameter to catalog identifiers.
        if ($route->named('feed-product.show', '*.feed-product.show', 'feed-category.show', '*.feed-category.show')) {
            return '/'.ltrim($request->decodedPath(), '/');
        }

        return '/'.ltrim($route->uri(), '/');
    }

    public static function commandName(array $argv): string
    {
        $command = $argv[1] ?? '';

        return is_string($command) && preg_match('/^[a-z][a-z0-9_-]*:[a-z0-9:_-]+$/D', $command)
            ? $command : 'artisan';
    }

    public static function sql(string $sql): string
    {
        // Bound values are never interpolated. Hide inline string literals as well.
        $sql = preg_replace(<<<'REGEX'
~'(?:[^'\\]++|\\.|'')*+(?:'|$)|"(?:[^"\\]++|\\.|"")*+(?:"|$)~s
REGEX, '?', $sql);

        return $sql === null ? '[redacted]' : (preg_replace('/\s+/', ' ', trim($sql)) ?? '[redacted]');
    }

    public static function message(string $message): string
    {
        return preg_replace([
            '~https?://[^\s<>"\']+~i',
            '~/(?:reset-password|alerts/unsubscribe|email/verify|telegram/webhook)/[^\s<>"\']+~i',
            '~\?[^\s<>"\']*=[^\s<>"\']*~',
            '~\bBearer\s+[^\s,"\']+~i',
            '~\b(?:password|remember_token|access_token|token|key|api[_-]?key|secret|signature|q|query)=[^\s&"\']+~i',
            '~(?<![^\s@<>"\'])[^\s@<>"\']++@[^\s@<>"\']++~',
        ], '[redacted]', $message) ?? '[redacted]';
    }
}
