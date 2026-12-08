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
        $encodedUrl = (string) $request->query('u', '');
        $sig = (string) $request->query('s', '');

        $sourceUrl = ImageProxyService::verify($preset, $s1, $s2, $hash, $encodedUrl, $sig);
        if ($sourceUrl === null) {
            abort(403);
        }

        $destPath = $proxy->cacheAbsolutePath($preset, $s1, $s2, $hash);
        $webp = $proxy->fetchProcessAndCache($sourceUrl, $preset, $destPath);

        if ($webp === null) {
            return redirect()->away($sourceUrl, 302, [
                'Cache-Control' => 'no-store, private',
            ]);
        }

        return response($webp, 200, [
            'Content-Type' => 'image/webp',
            'Cache-Control' => 'public, max-age=2592000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}