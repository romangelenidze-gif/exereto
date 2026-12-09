<?php

namespace App\Http\Controllers;

use App\Services\ImageProxyService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ImageProxyController extends Controller
{
    public function show(
        Request $request,
        ImageProxyService $proxy,
        string $preset,
        string $s1,
        string $s2,
        string $hash
    ): Response {
        $destPath = $proxy->cacheAbsolutePath($preset, $s1, $s2, $hash);

        if (is_file($destPath) && (@filesize($destPath) ?: 0) > 0) {
            $cached = @file_get_contents($destPath);
            if ($cached !== false && $cached !== '') {
                return response($cached, 200, [
                    'Content-Type' => 'image/webp',
                    'Cache-Control' => 'public, max-age=2592000, immutable',
                    'X-Content-Type-Options' => 'nosniff',
                ]);
            }
        }

        $encodedUrl = (string) $request->query('u', '');
        $sig = (string) $request->query('s', '');

        $sourceUrl = ImageProxyService::verify($preset, $s1, $s2, $hash, $encodedUrl, $sig);
        if ($sourceUrl === null) {
            abort(403);
        }

        if (app()->runningUnitTests()) {
            $webp = $proxy->fetchProcessAndCache($sourceUrl, $preset, $destPath);
            if ($webp !== null) {
                return response($webp, 200, [
                    'Content-Type' => 'image/webp',
                    'Cache-Control' => 'public, max-age=2592000, immutable',
                    'X-Content-Type-Options' => 'nosniff',
                ]);
            }
        } else {
            ImageProxyService::enqueueForWarming($preset, $sourceUrl, $hash);
        }

        return redirect()->away($sourceUrl, 302, [
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
