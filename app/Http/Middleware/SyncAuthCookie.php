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
        $response = $next($request);

        $isAuth = Auth::check();
        $hasCookie = $request->cookies->get(self::COOKIE_NAME) === '1';

        if ($isAuth || $hasCookie || $request->headers->has('Authorization')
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
