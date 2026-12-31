<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Response;

class SyncAuthCookie
{
    public const COOKIE_NAME = 'exereto_logged_in';

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->attributes->has('storefront_matched')) {
            $request->attributes->set('storefront_web', hrtime(true));
        }
        $partial = $request->header('X-Catalog-Partial') === '1' && $request->ajax()
            && $request->query('_catalog') === '1' && ! $request->expectsJson()
            && $request->routeIs('feed-category.show', '*.feed-category.show', 'brand.show', '*.brand.show', 'product-search', '*.product-search', 'trending', '*.trending');
        if ($partial) {
            $request->query->remove('_catalog');
            $request->attributes->set('catalog_partial', true);
        }

        $response = $next($request);
        if ($partial) {
            $response->headers->set('Cache-Control', 'private, no-store');
            $response->headers->set('X-Catalog-Partial', '1');
        }

        $isAuth = Auth::check();
        $hasCookie = $request->cookies->get(self::COOKIE_NAME) === '1';

        if ($partial || $isAuth || $hasCookie || $request->headers->has('Authorization')
            || $request->cookies->has(config('session.cookie'))
            || $request->cookies->has(Auth::guard('web')->getRecallerName())) {
            $response->headers->set('X-Accel-Expires', '0');
        }

        if ($isAuth && ! $hasCookie) {
            $response->headers->setCookie(
                Cookie::make(
                    self::COOKIE_NAME,
                    '1',
                    60 * 24 * 30,
                    '/',
                    null,
                    $request->isSecure(),
                    true,
                    false,
                    'lax'
                )
            );
        } elseif (! $isAuth && $request->cookies->has(self::COOKIE_NAME)) {
            $response->headers->setCookie(
                Cookie::forget(self::COOKIE_NAME, '/')
            );
        }

        return $response;
    }
}
