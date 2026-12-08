<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ImageProxyService
{
    public const PRESETS = [
        'card' => ['w' => 480, 'h' => 680, 'quality' => 84],
        'pdp' => ['max' => 900, 'quality' => 86],
    ];

    private const CACHE_VERSION = 'v3';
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
            $canvas = $this->buildFullBleedCardCanvas($src, (int) $cfg['w'], (int) $cfg['h']);
            imagedestroy($src);
        } else {
            $maxDim = (int) ($cfg['max'] ?? 900);
            $scale = min(1.0, $maxDim / max($srcW, $srcH));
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
     * Формирует полнокарточный вертикальный кадр 480x680 под матовое стекло внизу:
     * - Белый фон -> товар аккуратно в верхней чёткой зоне (~70%), внизу чистый #ffffff.
     * - Вертикальная мода (3:4 / 2:3) -> полная заливка кадра с привязкой к верху (головы не режутся).
     * - Квадрат / студийная обувь (Adidas и др.) -> чёткий товар сверху, студийный фон бесшовно тянется под стекло.
     * - Неоднородные квадраты/альбомы (LEGO и др.) -> товар без обрезки по бокам, снизу мягкое отражение под blur.
     */
    private function buildFullBleedCardCanvas(\GdImage $src, int $outW, int $outH): \GdImage|false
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

        $canvas = imagecreatetruecolor($outW, $outH);
        if ($canvas === false) {
            imagedestroy($opaque);
            return false;
        }

        // 1. Белый фон -> чистый Apple-кадр, товар в верхней чёткой зоне (над текстом)
        if ($this->isMostlyWhiteBackground($opaque)) {
            $cWhite = imagecolorallocate($canvas, 255, 255, 255);
            imagefill($canvas, 0, 0, $cWhite);

            $safeW = (int) round($outW * 0.88);
            $safeH = (int) round($outH * 0.66);
            $scale = min($safeW / $srcW, $safeH / $srcH);
            $dstW = max(1, (int) round($srcW * $scale));
            $dstH = max(1, (int) round($srcH * $scale));
            $ox = intdiv($outW - $dstW, 2);
            $oy = (int) round($outH * 0.04) + intdiv($safeH - $dstH, 2);

            imagecopyresampled($canvas, $opaque, $ox, $oy, 0, 0, $dstW, $dstH, $srcW, $srcH);
            imagedestroy($opaque);

            return $canvas;
        }

        $ratioHtoW = $srcH / $srcW;

        // 2. Вертикальные модельные/одежные фото (3:4, 2:3 и выше) — полная заливка карточки
        if ($ratioHtoW >= 1.18) {
            $targetRatio = $outW / $outH;
            $srcRatio = $srcW / $srcH;

            // Очень узкий портрет с однородным фоном — дотягиваем бока без обрезки
            if ($srcRatio < 0.60) {
                $vBg = $this->detectUniformEdgeBackdrop($opaque, 'vertical');
                if ($vBg !== null) {
                    [$bgR, $bgG, $bgB] = $vBg;
                    $bgCol = imagecolorallocate($canvas, $bgR, $bgG, $bgB);
                    imagefill($canvas, 0, 0, $bgCol);

                    $dstH = $outH;
                    $dstW = max(1, (int) round($srcW * ($outH / $srcH)));
                    $offsetX = intdiv($outW - $dstW, 2);
                    imagecopyresampled($canvas, $opaque, $offsetX, 0, 0, 0, $dstW, $dstH, $srcW, $srcH);

                    if ($offsetX > 0) {
                        $this->extendHorizontalBackdrop($canvas, 0, $offsetX - 1, min($outW - 1, $offsetX + 1), $bgR, $bgG, $bgB);
                    }
                    $rightStart = $offsetX + $dstW;
                    if ($rightStart < $outW) {
                        $this->extendHorizontalBackdrop($canvas, $rightStart, $outW - 1, max(0, $rightStart - 2), $bgR, $bgG, $bgB);
                    }

                    imagedestroy($opaque);
                    return $canvas;
                }
            }

            // Стандартный портрет 3:4 / 2:3 -> чистый cover с приоритетом верха (головы остаются целиком)
            if ($srcRatio > $targetRatio) {
                $cropH = $srcH;
                $cropW = max(1, (int) round($srcH * $targetRatio));
                $sx = intdiv($srcW - $cropW, 2);
                $sy = 0;
            } else {
                $cropW = $srcW;
                $cropH = max(1, (int) round($srcW / $targetRatio));
                $sx = 0;
                $sy = (int) round(($srcH - $cropH) * 0.08);
            }

            imagecopyresampled($canvas, $opaque, 0, 0, $sx, $sy, $outW, $outH, $cropW, $cropH);
            imagedestroy($opaque);

            return $canvas;
        }

        // 3. Квадратные и альбомные фото: держим товар в верхней чёткой зоне, фон продолжаем вниз под стекло
        $dstW = $outW;
        $dstH = min((int) round($outH * 0.74), max(1, (int) round($srcH * ($outW / $srcW))));

        $topBg = $this->detectBandColor($opaque, 'top');
        $bottomBg = $this->detectBandColor($opaque, 'bottom');

        // Если альбомное фото на однородном студийном фоне — центрируем в верхней зоне и тянем верх + низ
        if ($srcW > $srcH * 1.08 && $topBg !== null && $bottomBg !== null) {
            [$bgR, $bgG, $bgB] = $bottomBg;
            $bgCol = imagecolorallocate($canvas, $bgR, $bgG, $bgB);
            imagefill($canvas, 0, 0, $bgCol);

            $upperZoneH = (int) round($outH * 0.68);
            $offsetY = max(0, intdiv($upperZoneH - $dstH, 2));
            imagecopyresampled($canvas, $opaque, 0, $offsetY, 0, 0, $dstW, $dstH, $srcW, $srcH);

            if ($offsetY > 0) {
                $this->extendVerticalBackdrop($canvas, 0, $offsetY - 1, min($outH - 1, $offsetY + 1), $topBg[0], $topBg[1], $topBg[2]);
            }
            $bottomStart = $offsetY + $dstH;
            if ($bottomStart < $outH) {
                $this->extendVerticalBackdrop($canvas, $bottomStart, $outH - 1, max(0, $bottomStart - 2), $bgR, $bgG, $bgB);
            }

            imagedestroy($opaque);
            return $canvas;
        }

        // Квадрат / нестудийный кадр: размещаем во всю ширину от y=0
        imagecopyresampled($canvas, $opaque, 0, 0, 0, 0, $dstW, $dstH, $srcW, $srcH);

        if ($dstH < $outH) {
            if ($bottomBg !== null) {
                // Студийный фон (Adidas и др.) -> бесшовное продолжение градиента под стекло
                $this->extendVerticalBackdrop($canvas, $dstH, $outH - 1, max(0, $dstH - 2), $bottomBg[0], $bottomBg[1], $bottomBg[2]);
            } else {
                // Неоднородный кадр (LEGO и др.) -> мягкое зеркальное продолжение нижней кромки (исчезнет под blur)
                $this->mirrorBottomAmbient($canvas, $dstH, $outH);
            }
        }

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
     * Проверяет однородность верхней ('top') или нижней ('bottom') кромки фото.
     *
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

    private function mirrorBottomAmbient(\GdImage $canvas, int $dstH, int $outH): void
    {
        $w = imagesx($canvas);
        $avail = max(1, $dstH - 1);
        for ($y = $dstH; $y < $outH; $y++) {
            $delta = $y - $dstH;
            $srcY = max(0, $dstH - 1 - min($avail, $delta));
            imagecopy($canvas, $canvas, 0, $y, 0, $srcY, $w, 1);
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