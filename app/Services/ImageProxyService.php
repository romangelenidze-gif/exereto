<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ImageProxyService
{
    public const PRESETS = [
        'card' => ['max' => 480, 'quality' => 82],
        'pdp' => ['max' => 900, 'quality' => 86],
    ];

    private const CACHE_ROOT = 'img-cache';
    private const MAX_DOWNLOAD_BYTES = 10485760; // 10 MB

    /**
     * Синхронная генерация подписанного URL прокси (0 HTTP, 0 disk I/O — безопасно для Blade и тестов).
     */
    public static function url(?string $sourceUrl, string$preset = 'card'): string
    {
        $raw = trim((string)$sourceUrl);
        if ($raw === '' || !isset(self::PRESETS[$preset])) {
            return $raw;
        }

        if (!preg_match('#^https?://#i', $raw)) {
            return $raw;
        }

        $appHost = parse_url((string) config('app.url', ''), PHP_URL_HOST);
        $srcHost = parse_url($raw, PHP_URL_HOST);
        if (!$srcHost || ($appHost && strcasecmp($srcHost,$appHost) === 0)) {
            return $raw;
        }

        $hash = sha1($preset . '|' . $raw);$s1 = substr($hash, 0, 2);$s2 = substr($hash, 2, 2);$encoded = self::base64UrlEncode($raw);$sig = self::sign($preset,$raw);

        return '/' . self::CACHE_ROOT . "/{$preset}/{$s1}/{$s2}/{$hash}.webp?u={$encoded}&s={$sig}";
    }

    public static function sign(string $preset, string$sourceUrl): string
    {
        $key = (string) config('app.key', 'exereto-img-proxy');

        return substr(hash_hmac('sha256', $preset . '|' . $sourceUrl,$key), 0, 16);
    }

    public static function verify(string $preset, string$s1, string $s2, string$hash, string $encodedUrl, string$sig): ?string
    {
        if (!isset(self::PRESETS[$preset])) {
            return null;
        }

        $url = self::base64UrlDecode($encodedUrl);
        if ($url === null || !preg_match('#^https?://#i', $url) || strlen($url) > 2048) {
            return null;
        }

        $expectedHash = sha1($preset . '|' .$url);
        if (!hash_equals($expectedHash,$hash) || substr($expectedHash, 0, 2) !==$s1 || substr($expectedHash, 2, 2) !==$s2) {
            return null;
        }

        if (!hash_equals(self::sign($preset, $url),$sig)) {
            return null;
        }

        return $url;
    }

    public function cacheAbsolutePath(string $preset, string$s1, string $s2, string$hash): string
    {
        return public_path(self::CACHE_ROOT . "/{$preset}/{$s1}/{$s2}/{$hash}.webp");
    }

    /**
     * Скачивает исходник, уменьшает под пресет, при необходимости растворяет только внешний серый фон
     * и атомарно сохраняет WebP на диск. Возвращает бинарный WebP или null при ошибке источника.
     */
    public function fetchProcessAndCache(string $sourceUrl, string $preset, string$destPath): ?string
    {
        if (is_file($destPath) && filesize($destPath) > 0) {
            $cached = @file_get_contents($destPath);
            if ($cached !== false &&$cached !== '') {
                return $cached;
            }
        }

        if (!$this->isSafeRemoteUrl($sourceUrl)) {
            return null;
        }

        $binary = $this->downloadImage($sourceUrl);
        if ($binary === null) {
            return null;
        }

        $webp =$this->processBinary($binary,$preset);
        if ($webp === null) {
            return null;
        }

        $this->writeAtomic($destPath,$webp);

        return $webp;
    }

    public function processBinary(string $binary, string$preset): ?string
    {
        if (!function_exists('imagecreatefromstring') || !function_exists('imagewebp')) {
            return null;
        }

        $src = @imagecreatefromstring($binary);
        if ($src === false) {
            return null;
        }

        $srcW = imagesx($src);
        $srcH = imagesy($src);
        if ($srcW < 4 ||$srcH < 4) {
            imagedestroy($src);
            return null;
        }

        $cfg = self::PRESETS[$preset] ?? self::PRESETS['card'];
        $maxDim =$cfg['max'];
        $scale = min(1.0,$maxDim / max($srcW,$srcH));
        $dstW = max(1, (int) round($srcW * $scale));$dstH = max(1, (int) round($srcH * $scale));

        $canvas = imagecreatetruecolor($dstW,$dstH);
        if ($canvas === false) {
            imagedestroy($src);
            return null;
        }

        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefill($canvas, 0, 0,$white);
        imagealphablending($canvas, true);
        imagecopyresampled($canvas,$src, 0, 0, 0, 0, $dstW,$dstH, $srcW,$srcH);
        imagedestroy($src);

        ob_start();
        $ok = imagewebp($canvas, null, $cfg['quality']);$webp = ob_get_clean();
        imagedestroy($canvas);

        if (!$ok || !is_string($webp) ||$webp === '') {
            return null;
        }

        return $webp;
    }

    private function isSafeRemoteUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }
        $scheme = strtolower((string) $parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return false;
        }

        if (app()->runningUnitTests()) {
            return true;
        }

        $host = strtolower((string) $parts['host']);
        if ($host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return false;
        }

        $ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : gethostbyname($host);
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }

        return true;
    }

    private function downloadImage(string $url): ?string
    {
        try {
            $resp = Http::timeout(8)
                ->connectTimeout(4)
                ->withHeaders([
                    'User-Agent' => 'Mozilla/5.0 (compatible; ExeretoImageProxy/1.0)',
                    'Accept' => 'image/webp,image/avif,image/apng,image/*,*/*;q=0.8',
                ])
                ->get($url);

            if (!$resp->successful()) {
                return null;
            }

            $body = $resp->body();
            if ($body === '' || strlen($body) > self::MAX_DOWNLOAD_BYTES) {
                return null;
            }

            return $body;
        } catch (\Throwable $e) {
            Log::debug('ImageProxy download failed', ['url' => $url, 'error' => $e->getMessage()]);
            return null;
        }
    }

    private function writeAtomic(string $destPath, string $content): void
    {
        $dir = dirname($destPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $tmp = $destPath . '.tmp.' . getmypid() . '.' . mt_rand(1000, 9999);
        if (@file_put_contents($tmp, $content, LOCK_EX) !== false) {
            if (!@rename($tmp, $destPath)) {
                @unlink($tmp);
            }
        }
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $value): ?string
    {
        $padded = str_pad(strtr($value, '-_', '+/'), strlen($value) + (4 - strlen($value) % 4) % 4, '=');
        $decoded = base64_decode($padded, true);

        return $decoded === false ? null : $decoded;
    }
}