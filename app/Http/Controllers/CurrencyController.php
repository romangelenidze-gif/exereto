<?php

namespace App\Http\Controllers;

use App\Services\CurrencyService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class CurrencyController extends Controller
{
    public function switch(Request $request, string $code): RedirectResponse
    {
        $normalized = strtoupper($code);
        if (!in_array($normalized, ['EUR', 'GEL'], true)) {
            abort(404);
        }

        $previous = url()->previous();
        $appHost = parse_url((string) config('app.url'), PHP_URL_HOST) ?: $request->getHost();
        $prevHost = parse_url($previous, PHP_URL_HOST);

        if (!$previous || ($prevHost && strcasecmp($prevHost, $appHost) !== 0)) {
            $targetUrl = url('/');
        } else {
            $parts = parse_url($previous);
            $path = $parts['path'] ?? '/';
            $query = [];
            if (!empty($parts['query'])) {
                parse_str($parts['query'], $query);
                unset($query['min_price'], $query['max_price'], $query['page']);
            }
            $qs = http_build_query($query);
            $targetUrl = ($parts['scheme'] ?? $request->getScheme())
                . '://' . ($parts['host'] ?? $request->getHost())
                . (isset($parts['port']) ? ':' . $parts['port'] : '')
                . $path
                . ($qs !== '' ? '?' . $qs : '');
        }

        return redirect()
            ->to($targetUrl)
            ->cookie(
                CurrencyService::COOKIE_NAME,
                $normalized,
                60 * 24 * 365,
                '/',
                null,
                $request->isSecure(),
                true,
                false,
                'lax'
            );
    }
}