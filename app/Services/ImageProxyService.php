<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ImageProxyService
{
    public const PRESETS = [
        'card' => ['max' => 480, 'quality' => 84],
        'pdp' => ['max' => 900, 'quality' => 86],
    ];

    private const CACHE_VERSION = 'v4';
    private const CACHE_ROOT = 'img-cache';
    private const MAX_DOWNLOAD_BYTES = 10485760; // 10 MB

    /**
     * Синхронная генерация подписанного URL прокси (0 HTTP, 0 disk I/O — безопасно для Blade и тестов).
     */
    public static function url(?string $sourceUrl, string $preset = 'card'): string
    {
        $raw = trim((string) $sourceUrl);
        if ($raw === '' || !isset(self::PRESETS[$preset])) {
            return $raw;
        }

        if (!preg_match('#^https?://#i', $raw)) {
            return $raw;
        }

        $appHost = parse_url((string) config('app.url', ''), PHP_URL_HOST);
        $srcHost = parse_url($raw, PHP_URL_HOST);
        if (!$srcHost || ($appHost && strcasecmp($srcHost, $appHost) === 0)) {
            return $raw;
        }

        $hash = sha1(self::CACHE_VERSION . '|' . $preset . '|' . $raw);
        $s1 = substr($hash, 0, 2);
        $s2 = substr($hash, 2, 2);
        $encoded = self::base64UrlEncode($raw);
        $sig = self::sign($preset, $raw);

        return '/' . self::CACHE_ROOT . "/{$preset}/{$s1}/{$s2}/{$hash}.webp?u={$encoded}&s={$sig}";
    }

    public static function sign(string $preset, string $sourceUrl): string
    {
        $key = (string) config('app.key', 'exereto-img-proxy');

        return substr(hash_hmac('sha256', self::CACHE_VERSION . '|' . $preset . '|' . $sourceUrl, $key), 0, 16);
    }

    public static function verify(string $preset, string $s1, string $s2, string $hash, string $encodedUrl, string $sig): ?string
    {
        if (!isset(self::PRESETS[$preset])) {
            return null;
        }

        $url = self::base64UrlDecode($encodedUrl);
        if ($url === null || !preg_match('#^https?://#i', $url) || strlen($url) > 2048) {
            return null;
        }

        $expectedHash = sha1(self::CACHE_VERSION . '|' . $preset . '|' . $url);
        if (!hash_equals($expectedHash, $hash) || substr($expectedHash, 0, 2) !== $s1 || substr($expectedHash, 2, 2) !== $s2) {
            return null;
        }

        if (!hash_equals(self::sign($preset, $url), $sig)) {
            return null;
        }

        return $url;
    }

    public function cacheAbsolutePath(string $preset, string $s1, string $s2, string $hash): string
    {
        return public_path(self::CACHE_ROOT . "/{$preset}/{$s1}/{$s2}/{$hash}.webp");
    }

    public function fetchProcessAndCache(string $sourceUrl, string $preset, string $destPath): ?string
    {
        if (is_file($destPath) && filesize($destPath) > 0) {
            $cached = @file_get_contents($destPath);
            if ($cached !== false && $cached !== '') {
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

        $webp = $this->processBinary($binary, $preset);
        if ($webp === null) {
            return null;
        }

        $this->writeAtomic($destPath, $webp);

        return $webp;
    }

    public function processBinary(string $binary, string $preset): ?string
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
        if ($srcW < 4 || $srcH < 4) {
            imagedestroy($src);
            return null;
        }

        $cfg = self::PRESETS[$preset] ?? self::PRESETS['card'];

        if ($preset === 'card') {
            $canvas = $this->buildSmartCardCanvas($src, (int) $cfg['max']);
            imagedestroy($src);
        } else {
            $scale = min(1.0, (int) $cfg['max'] / max($srcW, $srcH));
            $dstW = max(1, (int) round($srcW * $scale));
            $dstH = max(1, (int) round($srcH * $scale));

            $canvas = imagecreatetruecolor($dstW, $dstH);
            if ($canvas === false) {
                imagedestroy($src);
                return null;
            }

            $white = imagecolorallocate($canvas, 255, 255, 255);
            imagefill($canvas, 0, 0, $white);
            imagealphablending($canvas, true);
            imagecopyresampled($canvas, $src, 0, 0, 0, 0, $dstW, $dstH, $srcW, $srcH);
            imagedestroy($src);
        }

        if ($canvas === false) {
            return null;
        }

        ob_start();
        $ok = imagewebp($canvas, null, (int) $cfg['quality']);
        $webp = ob_get_clean();
        imagedestroy($canvas);

        if (!$ok || !is_string($webp) || $webp === '') {
            return null;
        }

        return $webp;
    }

    /**
     * Формирует квадрат 480x480 от верхнего края до текстового блока:
     * - Белый фон -> чистый #ffffff Apple-стиль с 5% воздухом вокруг товара.
     * - Квадратные студийные фото (Adidas и др.) -> ровно от края до края.
     * - Портретные студийные фото (Epapoutsia, Hionidis, Modivo, Stradivarius) ->
     *   бесшовное дотягивание боков + безопасный 4% нижний запас пола под мягкий градиент.
     * - Неоднородные лайфстайл-фото -> top-weighted cover (15% сверху, чтобы не срезать голову).
     */
    private function buildSmartCardCanvas(\GdImage $src, int $size): \GdImage|false
    {
        $srcW = imagesx($src);
        $srcH = imagesy($src);

        $opaque = imagecreatetruecolor($srcW, $srcH);
        if ($opaque === false) {
            return false;
        }
        $pureWhite = imagecolorallocate($opaque, 255, 255, 255);
        imagefill($opaque, 0, 0, $pureWhite);
        imagealphablending($opaque, true);
        imagecopy($opaque, $src, 0, 0, 0, 0, $srcW, $srcH);

        $canvas = imagecreatetruecolor($size, $size);
        if ($canvas === false) {
            imagedestroy($opaque);
            return false;
        }

        // 1. Белый фон -> чистая белая Apple-сцена с воздухом
        if ($this->isMostlyWhiteBackground($opaque)) {
            $cWhite = imagecolorallocate($canvas, 255, 255, 255);
            imagefill($canvas, 0, 0, $cWhite);

            $inner = (int) round($size * 0.90);
            $scale = min($inner / $srcW, $inner / $srcH);
            $dstW = max(1, (int) round($srcW * $scale));
            $dstH = max(1, (int) round($srcH * $scale));
            $ox = intdiv($size - $dstW, 2);
            $oy = intdiv($size - $dstH, 2);

            imagecopyresampled($canvas, $opaque, $ox, $oy, 0, 0, $dstW, $dstH, $srcW, $srcH);
            imagedestroy($opaque);

            return $canvas;
        }

        // 2. Почти квадратные фото (Adidas и др.) — строго от края до края
        $aspectDiff = abs($srcW - $srcH) / max($srcW, $srcH);
        if ($aspectDiff <= 0.06) {
            $cropSide = min($srcW, $srcH);
            $sx = intdiv($srcW - $cropSide, 2);
            $sy = intdiv($srcH - $cropSide, 2);
            imagecopyresampled($canvas, $opaque, 0, 0, $sx, $sy, $size, $size, $cropSide, $cropSide);
            imagedestroy($opaque);

            return $canvas;
        }

        // 3. Портретные фото (Epapoutsia, Hionidis, Modivo, Stradivarius)
        if ($srcH > $srcW) {
            $bg = $this->detectUniformEdgeBackdrop($opaque, 'vertical');
            if ($bg !== null) {
                [$bgR, $bgG, $bgB] = $bg;
                $bgColor = imagecolorallocate($canvas, $bgR, $bgG, $bgB);
                imagefill($canvas, 0, 0, $bgColor);

                $bottomBg = $this->detectBandColor($opaque, 'bottom');
                $dstH = $bottomBg !== null ? (int) round($size * 0.96) : $size;
                $dstW = max(1, (int) round($srcW * ($dstH / $srcH)));
                $offsetX = intdiv($size - $dstW, 2);

                imagecopyresampled($canvas, $opaque, $offsetX, 0, 0, 0, $dstW, $dstH, $srcW, $srcH);

                if ($offsetX > 0) {
                    $this->extendHorizontalBackdrop($canvas, 0, $offsetX - 1, min($size - 1, $offsetX + 1), $bgR, $bgG, $bgB);
                }
                $rightStart = $offsetX + $dstW;
                if ($rightStart < $size) {
                    $this->extendHorizontalBackdrop($canvas, $rightStart, $size - 1, max(0, $rightStart - 2), $bgR, $bgG, $bgB);
                }
                if ($dstH < $size && $bottomBg !== null) {
                    $this->extendVerticalBackdrop($canvas, $dstH, $size - 1, max(0, $dstH - 2), $bottomBg[0], $bottomBg[1], $bottomBg[2]);
                }

                imagedestroy($opaque);
                return $canvas;
            }

            // Неоднородное лайфстайл-фото: аккуратный cover с привязкой к верху (15%)
            $cropSide = $srcW;
            $sy = (int) round(($srcH - $cropSide) * 0.15);
            imagecopyresampled($canvas, $opaque, 0, 0, 0, $sy, $size, $size, $cropSide, $cropSide);
            imagedestroy($opaque);

            return $canvas;
        }

        // 4. Альбомные фото (очки, электроника и др.)
        $bg = $this->detectUniformEdgeBackdrop($opaque, 'horizontal');
        if ($bg !== null) {
            [$bgR, $bgG, $bgB] = $bg;
            $bgColor = imagecolorallocate($canvas, $bgR, $bgG, $bgB);
            imagefill($canvas, 0, 0, $bgColor);

            $dstW = $size;
            $dstH = max(1, (int) round($srcH * ($size / $srcW)));
            $offsetY = intdiv($size - $dstH, 2);
            imagecopyresampled($canvas, $opaque, 0, $offsetY, 0, 0, $dstW, $dstH, $srcW, $srcH);

            if ($offsetY > 0) {
                $this->extendVerticalBackdrop($canvas, 0, $offsetY - 1, min($size - 1, $offsetY + 1), $bgR, $bgG, $bgB);
            }
            $bottomStart = $offsetY + $dstH;
            if ($bottomStart < $size) {
                $this->extendVerticalBackdrop($canvas, $bottomStart, $size - 1, max(0, $bottomStart - 2), $bgR, $bgG, $bgB);
            }

            imagedestroy($opaque);
            return $canvas;
        }

        // Неоднородное альбомное фото: центрированный cover
        $cropSide = $srcH;
        $sx = intdiv($srcW - $cropSide, 2);
        imagecopyresampled($canvas, $opaque, 0, 0, $sx, 0, $size, $size, $cropSide, $cropSide);
        imagedestroy($opaque);

        return $canvas;
    }

    private function isMostlyWhiteBackground(\GdImage $img): bool
    {
        $w = imagesx($img);
        $h = imagesy($img);
        $probes = [
            [2, 2],
            [$w - 3, 2],
            [2, $h - 3],
            [$w - 3, $h - 3],
            [intdiv($w, 2), 2],
            [intdiv($w, 2), $h - 3],
            [2, intdiv($h, 2)],
            [$w - 3, intdiv($h, 2)],
        ];

        $hits = 0;
        foreach ($probes as [$px, $py]) {
            $rgb = imagecolorat($img, max(0, min($w - 1, $px)), max(0, min($h - 1, $py)));
            $r = ($rgb >> 16) & 0xFF;
            $g = ($rgb >> 8) & 0xFF;
            $b = $rgb & 0xFF;
            if ($r >= 246 && $g >= 246 && $b >= 246) {
                $hits++;
            }
        }

        return $hits >= 6;
    }

    /**
     * @return array{0: int, 1: int, 2: int}|null
     */
    private function detectBandColor(\GdImage $img, string $edge): ?array
    {
        $w = imagesx($img);
        $h = imagesy($img);
        $y = $edge === 'top' ? min($h - 1, 2) : max(0, $h - 3);
        $steps = 14;
        $samples = [];

        for ($i = 0; $i < $steps; $i++) {
            $x = (int) round(($w - 1) * (0.04 + 0.92 * ($i / ($steps - 1))));
            $rgb = imagecolorat($img, $x, $y);
            $samples[] = [($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF];
        }

        $rs = array_column($samples, 0);
        $gs = array_column($samples, 1);
        $bs = array_column($samples, 2);
        sort($rs);
        sort($gs);
        sort($bs);
        $mid = intdiv($steps, 2);
        $medR = $rs[$mid];
        $medG = $gs[$mid];
        $medB = $bs[$mid];

        $matching = 0;
        foreach ($samples as [$r, $g, $b]) {
            if (max(abs($r - $medR), abs($g - $medG), abs($b - $medB)) <= 22) {
                $matching++;
            }
        }

        return $matching >= 11 ? [$medR, $medG, $medB] : null;
    }

    /**
     * @return array{0: int, 1: int, 2: int}|null
     */
    private function detectUniformEdgeBackdrop(\GdImage $img, string $axis): ?array
    {
        $w = imagesx($img);
        $h = imagesy($img);
        $samples = [];
        $steps = 12;

        if ($axis === 'vertical') {
            $xL = min($w - 1, 2);
            $xR = max(0, $w - 3);
            for ($i = 0; $i < $steps; $i++) {
                $y = (int) round(($h - 1) * (0.05 + 0.90 * ($i / ($steps - 1))));
                foreach ([$xL, $xR] as $x) {
                    $rgb = imagecolorat($img, $x, $y);
                    $samples[] = [($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF];
                }
            }
        } else {
            $yT = min($h - 1, 2);
            $yB = max(0, $h - 3);
            for ($i = 0; $i < $steps; $i++) {
                $x = (int) round(($w - 1) * (0.05 + 0.90 * ($i / ($steps - 1))));
                foreach ([$yT, $yB] as $y) {
                    $rgb = imagecolorat($img, $x, $y);
                    $samples[] = [($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF];
                }
            }
        }

        $rs = array_column($samples, 0);
        $gs = array_column($samples, 1);
        $bs = array_column($samples, 2);
        sort($rs);
        sort($gs);
        sort($bs);
        $mid = intdiv(count($samples), 2);
        $medR = $rs[$mid];
        $medG = $gs[$mid];
        $medB = $bs[$mid];

        $matching = 0;
        foreach ($samples as [$r, $g, $b]) {
            if (max(abs($r - $medR), abs($g - $medG), abs($b - $medB)) <= 24) {
                $matching++;
            }
        }

        return $matching >= 17 ? [$medR, $medG, $medB] : null;
    }

    private function extendHorizontalBackdrop(\GdImage $canvas, int $xStart, int $xEnd, int $sampleX, int $bgR, int $bgG, int $bgB): void
    {
        $h = imagesy($canvas);
        $rows = [];
        for ($y = 0; $y < $h; $y++) {
            $rgb = imagecolorat($canvas, $sampleX, $y);
            $r = ($rgb >> 16) & 0xFF;
            $g = ($rgb >> 8) & 0xFF;
            $b = $rgb & 0xFF;
            $rows[$y] = max(abs($r - $bgR), abs($g - $bgG), abs($b - $bgB)) > 26
                ? [$bgR, $bgG, $bgB]
                : [$r, $g, $b];
        }

        for ($y = 0; $y < $h; $y++) {
            $sumR = $sumG = $sumB = $cnt = 0;
            $yMin = max(0, $y - 3);
            $yMax = min($h - 1, $y + 3);
            for ($yy = $yMin; $yy <= $yMax; $yy++) {
                $sumR += $rows[$yy][0];
                $sumG += $rows[$yy][1];
                $sumB += $rows[$yy][2];
                $cnt++;
            }
            $col = ((int) round($sumR / $cnt) << 16) | ((int) round($sumG / $cnt) << 8) | (int) round($sumB / $cnt);
            imageline($canvas, $xStart, $y, $xEnd, $y, $col);
        }
    }

    private function extendVerticalBackdrop(\GdImage $canvas, int $yStart, int $yEnd, int $sampleY, int $bgR, int $bgG, int $bgB): void
    {
        $w = imagesx($canvas);
        $cols = [];
        for ($x = 0; $x < $w; $x++) {
            $rgb = imagecolorat($canvas, $x, $sampleY);
            $r = ($rgb >> 16) & 0xFF;
            $g = ($rgb >> 8) & 0xFF;
            $b = $rgb & 0xFF;
            $cols[$x] = max(abs($r - $bgR), abs($g - $bgG), abs($b - $bgB)) > 26
                ? [$bgR, $bgG, $bgB]
                : [$r, $g, $b];
        }

        for ($x = 0; $x < $w; $x++) {
            $sumR = $sumG = $sumB = $cnt = 0;
            $xMin = max(0, $x - 3);
            $xMax = min($w - 1, $x + 3);
            for ($xx = $xMin; $xx <= $xMax; $xx++) {
                $sumR += $cols[$xx][0];
                $sumG += $cols[$xx][1];
                $sumB += $cols[$xx][2];
                $cnt++;
            }
            $col = ((int) round($sumR / $cnt) << 16) | ((int) round($sumG / $cnt) << 8) | (int) round($sumB / $cnt);
            imageline($canvas, $x, $yStart, $x, $yEnd, $col);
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