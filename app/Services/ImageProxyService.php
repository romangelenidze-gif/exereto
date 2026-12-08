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

        // Растворяем исключительно внешний связный студийно-серый фон от краёв кадра
        $this->floodFillStudioGreyExterior($canvas);

        ob_start();
        $ok = imagewebp($canvas, null, $cfg['quality']);$webp = ob_get_clean();
        imagedestroy($canvas);

        if (!$ok || !is_string($webp) ||$webp === '') {
            return null;
        }

        return $webp;
    }

    /**
     * Автодетект однородного светло-серого студийного фона по краям и BFS-заливка
     * только внешней связной области в #ffffff + мягкое 1px сглаживание границы.
     */
    private function floodFillStudioGreyExterior(\GdImage $img): void
    {
        $w = imagesx($img);
        $h = imagesy($img);
        if ($w < 24 || $h < 24) {
            return;
        }

        // 6 контрольных точек (верхние углы обязательны; бока + нижние углы учитывают модельные фото)
        $probes = [
            [2, 2],
            [$w - 3, 2],
            [2, intdiv($h, 2)],
            [$w - 3, intdiv($h, 2)],
            [2, $h - 3],
            [$w - 3, $h - 3],
        ];

        $greySamples = [];
        foreach ($probes as $idx => [$px, $py]) {
            $rgb = imagecolorat($img, $px, $py);
            $r = ($rgb >> 16) & 0xFF;
            $g = ($rgb >> 8) & 0xFF;
            $b = $rgb & 0xFF;
            $min = min($r, $g, $b);
            $max = max($r, $g, $b);

            $isStudioGrey = ($min >= 205 && $max <= 251 && ($max - $min) <= 14);
            if (!$isStudioGrey) {
                // Оба верхних угла обязаны быть студийно-серыми (отсекаем уже белые и лайфстайл-фото)
                if ($idx < 2) {
                    return;
                }
                continue;
            }
            $greySamples[] = [$r, $g, $b];
        }

        if (count($greySamples) < 4) {
            return;
        }

        $rs = array_column($greySamples, 0);
        $gs = array_column($greySamples, 1);
        $bs = array_column($greySamples, 2);
        sort($rs);
        sort($gs);
        sort($bs);
        $mid = intdiv(count($greySamples), 2);
        $bgR = $rs[$mid];
        $bgG = $gs[$mid];
        $bgB = $bs[$mid];
        $bgMax = max($bgR, $bgG, $bgB);

        // Проверяем однородность фона между контрольными точками
        foreach ($greySamples as [$sr, $sg, $sb]) {
            if (abs($sr - $bgR) > 16 || abs($sg - $bgG) > 16 || abs($sb - $bgB) > 16) {
                return;
            }
        }

        $total = $w * $h;
        $visited = str_repeat("\0", $total);
        $queue = new \SplFixedArray($total);
        $qHead = 0;
        $qTail = 0;

        $isBgSeed = static function (int $rgb) use ($bgR, $bgG, $bgB, $bgMax): bool {
            $r = ($rgb >> 16) & 0xFF;
            $g = ($rgb >> 8) & 0xFF;
            $b = $rgb & 0xFF;
            $min = min($r, $g, $b);
            $max = max($r, $g, $b);

            return ($max - $min) <= 15
                && $max <= ($bgMax + 9)
                && abs($r - $bgR) <= 16
                && abs($g - $bgG) <= 16
                && abs($b - $bgB) <= 16;
        };

        // Засеваем очередь всеми подходящими пикселями по периметру кадра
        for ($x = 0; $x < $w; $x++) {
            foreach ([0, $h - 1] as $y) {
                $pos = $y * $w + $x;
                if ($visited[$pos] === "\0" && $isBgSeed(imagecolorat($img, $x, $y))) {
                    $visited[$pos] = "\1";
                    $queue[$qTail++] = $pos;
                }
            }
        }
        for ($y = 1; $y < $h - 1; $y++) {
            foreach ([0, $w - 1] as $x) {
                $pos = $y * $w + $x;
                if ($visited[$pos] === "\0" && $isBgSeed(imagecolorat($img, $x, $y))) {
                    $visited[$pos] = "\1";
                    $queue[$qTail++] = $pos;
                }
            }
        }

        if ($qTail === 0) {
            return;
        }

        // BFS по 4-связным соседям с проверкой нейтральности, потолка яркости и локального градиента (edge-stop)
        $filled = $qTail;
        $maxAllowed = $bgMax + 9;
        $wMinus1 = $w - 1;
        $hMinus1 = $h - 1;

        while ($qHead < $qTail) {
            $cur = $queue[$qHead++];
            $cx = $cur % $w;
            $cy = intdiv($cur, $w);

            $cRgb = imagecolorat($img, $cx, $cy);
            $cr = ($cRgb >> 16) & 0xFF;
            $cg = ($cRgb >> 8) & 0xFF;
            $cb = $cRgb & 0xFF;

            // Left
            if ($cx > 0) {
                $npos = $cur - 1;
                if ($visited[$npos] === "\0") {
                    $nRgb = imagecolorat($img, $cx - 1, $cy);
                    $nr = ($nRgb >> 16) & 0xFF;
                    $ng = ($nRgb >> 8) & 0xFF;
                    $nb = $nRgb & 0xFF;
                    $nMax = $nr > $ng ? ($nr > $nb ? $nr : $nb) : ($ng > $nb ? $ng : $nb);
                    $nMin = $nr < $ng ? ($nr < $nb ? $nr : $nb) : ($ng < $nb ? $ng : $nb);
                    if (
                        ($nMax - $nMin) <= 15
                        && $nMax <= $maxAllowed
                        && abs($nr - $bgR) <= 18
                        && abs($ng - $bgG) <= 18
                        && abs($nb - $bgB) <= 18
                        && (abs($nr - $cr) + abs($ng - $cg) + abs($nb - $cb)) <= 20
                    ) {
                        $visited[$npos] = "\1";
                        $queue[$qTail++] = $npos;
                        $filled++;
                    } else {
                        $visited[$npos] = "\2";
                    }
                }
            }
            // Right
            if ($cx < $wMinus1) {
                $npos = $cur + 1;
                if ($visited[$npos] === "\0") {
                    $nRgb = imagecolorat($img, $cx + 1, $cy);
                    $nr = ($nRgb >> 16) & 0xFF;
                    $ng = ($nRgb >> 8) & 0xFF;
                    $nb = $nRgb & 0xFF;
                    $nMax = $nr > $ng ? ($nr > $nb ? $nr : $nb) : ($ng > $nb ? $ng : $nb);
                    $nMin = $nr < $ng ? ($nr < $nb ? $nr : $nb) : ($ng < $nb ? $ng : $nb);
                    if (
                        ($nMax - $nMin) <= 15
                        && $nMax <= $maxAllowed
                        && abs($nr - $bgR) <= 18
                        && abs($ng - $bgG) <= 18
                        && abs($nb - $bgB) <= 18
                        && (abs($nr - $cr) + abs($ng - $cg) + abs($nb - $cb)) <= 20
                    ) {
                        $visited[$npos] = "\1";
                        $queue[$qTail++] = $npos;
                        $filled++;
                    } else {
                        $visited[$npos] = "\2";
                    }
                }
            }
            // Up
            if ($cy > 0) {
                $npos = $cur - $w;
                if ($visited[$npos] === "\0") {
                    $nRgb = imagecolorat($img, $cx, $cy - 1);
                    $nr = ($nRgb >> 16) & 0xFF;
                    $ng = ($nRgb >> 8) & 0xFF;
                    $nb = $nRgb & 0xFF;
                    $nMax = $nr > $ng ? ($nr > $nb ? $nr : $nb) : ($ng > $nb ? $ng : $nb);
                    $nMin = $nr < $ng ? ($nr < $nb ? $nr : $nb) : ($ng < $nb ? $ng : $nb);
                    if (
                        ($nMax - $nMin) <= 15
                        && $nMax <= $maxAllowed
                        && abs($nr - $bgR) <= 18
                        && abs($ng - $bgG) <= 18
                        && abs($nb - $bgB) <= 18
                        && (abs($nr - $cr) + abs($ng - $cg) + abs($nb - $cb)) <= 20
                    ) {
                        $visited[$npos] = "\1";
                        $queue[$qTail++] = $npos;
                        $filled++;
                    } else {
                        $visited[$npos] = "\2";
                    }
                }
            }
            // Down
            if ($cy < $hMinus1) {
                $npos = $cur + $w;
                if ($visited[$npos] === "\0") {
                    $nRgb = imagecolorat($img, $cx, $cy + 1);
                    $nr = ($nRgb >> 16) & 0xFF;
                    $ng = ($nRgb >> 8) & 0xFF;
                    $nb = $nRgb & 0xFF;
                    $nMax = $nr > $ng ? ($nr > $nb ? $nr : $nb) : ($ng > $nb ? $ng : $nb);
                    $nMin = $nr < $ng ? ($nr < $nb ? $nr : $nb) : ($ng < $nb ? $ng : $nb);
                    if (
                        ($nMax - $nMin) <= 15
                        && $nMax <= $maxAllowed
                        && abs($nr - $bgR) <= 18
                        && abs($ng - $bgG) <= 18
                        && abs($nb - $bgB) <= 18
                        && (abs($nr - $cr) + abs($ng - $cg) + abs($nb - $cb)) <= 20
                    ) {
                        $visited[$npos] = "\1";
                        $queue[$qTail++] = $npos;
                        $filled++;
                    } else {
                        $visited[$npos] = "\2";
                    }
                }
            }
        }

        // Защита от аномалий (не трогаем фото, если залилось <3% или >93% площади)
        if ($filled < (int) ($total * 0.03) || $filled > (int) ($total * 0.93)) {
            return;
        }

        // Закрашиваем внешнюю маску в чистый #ffffff + 1px мягкое сглаживание по контуру (\2)
        $white = 0xFFFFFF;
        for ($y = 0; $y < $h; $y++) {
            $rowOffset = $y * $w;
            for ($x = 0; $x < $w; $x++) {
                $state = $visited[$rowOffset + $x];
                if ($state === "\1") {
                    imagesetpixel($img, $x, $y, $white);
                } elseif ($state === "\2") {
                    $rgb = imagecolorat($img, $x, $y);
                    $r = ($rgb >> 16) & 0xFF;
                    $g = ($rgb >> 8) & 0xFF;
                    $b = $rgb & 0xFF;
                    $min = min($r, $g, $b);
                    $max = max($r, $g, $b);
                    if ($min >= 198 && ($max - $min) <= 16) {
                        $fr = (int) round($r + (255 - $r) * 0.55);
                        $fg = (int) round($g + (255 - $g) * 0.55);
                        $fb = (int) round($b + (255 - $b) * 0.55);
                        imagesetpixel($img, $x, $y, ($fr << 16) | ($fg << 8) | $fb);
                    }
                }
            }
        }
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