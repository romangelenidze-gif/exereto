<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

class ImageProxyService
{
    public const PRESETS = [
        'chip' => ['max' => 240, 'quality' => 82],
        'card' => ['max' => 480, 'quality' => 84],
        'pdp' => ['max' => 900, 'quality' => 86],
    ];

    private const CACHE_VERSION = 'v8';

    private const CACHE_ROOT = 'img-cache';

    private const MAX_DOWNLOAD_BYTES = 10485760; // 10 MB

    private const MAX_SOURCE_SIDE = 8192;

    private const MAX_SOURCE_PIXELS = 16777216;

    /** @var array<string, array{bg: ?string, dark: bool}> */
    private static array $backdropMemo = [];

    /** @var array<string, array{0: string, 1: string}> */
    private static array $pendingWarm = [];

    private static bool $warmRegistered = false;

    /**
     * Синхронная генерация подписанного URL прокси (0 HTTP, 0 disk I/O — безопасно для Blade и тестов).
     */
    public static function url(?string $sourceUrl, string $preset = 'card'): string
    {
        $raw = trim((string) $sourceUrl);
        if ($raw === '' || ! isset(self::PRESETS[$preset])) {
            return $raw;
        }

        if (! preg_match('#^https?://#i', $raw)) {
            return $raw;
        }

        $appHost = parse_url((string) config('app.url', ''), PHP_URL_HOST);
        $srcHost = parse_url($raw, PHP_URL_HOST);
        if (! $srcHost || ($appHost && strcasecmp($srcHost, $appHost) === 0)) {
            return $raw;
        }

        if (self::isDeniedHost($srcHost)) {
            return $raw;
        }

        $hash = sha1(self::CACHE_VERSION.'|'.$preset.'|'.$raw);
        $s1 = substr($hash, 0, 2);
        $s2 = substr($hash, 2, 2);
        $relPath = '/'.self::CACHE_ROOT."/{$preset}/{$s1}/{$s2}/{$hash}.webp";

        $path = public_path(ltrim($relPath, '/'));
        if (is_file($path) && @filesize($path) > 0) {
            return $relPath;
        }

        if (app()->runningUnitTests()) {
            $encoded = self::base64UrlEncode($raw);
            $sig = self::sign($preset, $raw);

            return "{$relPath}?u={$encoded}&s={$sig}";
        }

        self::enqueueForWarming($preset, $raw, $hash);

        return $raw;
    }

    public static function isDeniedHost(string $host): bool
    {
        $h = strtolower(trim($host));
        if ($h === '') {
            return true;
        }
        $denied = (array) config('image_proxy.deny_hosts', []);
        foreach ($denied as $pattern) {
            if ($pattern !== '' && ($h === $pattern || str_ends_with($h, '.'.$pattern))) {
                return true;
            }
        }

        return false;
    }

    public static function isBotRequest(): bool
    {
        if (app()->runningInConsole()) {
            return true;
        }
        $ua = strtolower((string) request()->userAgent());
        if ($ua === '') {
            return true;
        }

        return (bool) preg_match(
            '/(bot|crawl|spider|slurp|mediapartners|bingpreview|facebookexternalhit|whatsapp|telegram|ahrefs|semrush|mj12bot|dotbot|petalbot|bytespider|yandex|baidu|duckduckbot|curl|wget|python|scrapy|httpclient|lighthouse|pagespeed|headless)/i',
            $ua
        );
    }

    public static function enqueueForWarming(string $preset, string $sourceUrl, ?string $hash = null): void
    {
        if (self::isBotRequest() || count(self::$pendingWarm) >= 80) {
            return;
        }

        $host = parse_url($sourceUrl, PHP_URL_HOST);
        if (! is_string($host) || self::isDeniedHost($host)) {
            return;
        }

        $key = $hash ?? sha1(self::CACHE_VERSION.'|'.$preset.'|'.$sourceUrl);
        self::$pendingWarm[$key] = [$preset, $sourceUrl];

        if (! self::$warmRegistered) {
            self::$warmRegistered = true;
            app()->terminating(static function (): void {
                self::flushWarmQueue();
            });
        }
    }

    public static function flushWarmQueue(): void
    {
        if (self::$pendingWarm === []) {
            return;
        }

        $batch = self::$pendingWarm;
        self::$pendingWarm = [];
        self::$warmRegistered = false;

        $queueKey = (string) config('image_proxy.queue_key', 'exereto:img_warm:queue');
        $maxSize = max(500, (int) config('image_proxy.queue_max_size', 5000));

        try {
            $redis = Redis::connection();
            if ((int) $redis->scard($queueKey) >= $maxSize) {
                return;
            }
            $members = [];
            foreach ($batch as [$preset, $url]) {
                $members[] = $preset.'|'.$url;
            }
            if ($members !== []) {
                $redis->sadd($queueKey, ...$members);
            }
        } catch (\Throwable) {
            // Redis недоступен — не блокируем отдачу страницы
        }
    }

    /**
     * Быстро читает предвычисленный фоновый цвет карточки из sidecar-файла .bg (7 байт, 0 HTTP).
     *
     * @return array{bg: ?string, dark: bool}
     */
    public static function cardBackdrop(?string $proxyUrl): array
    {
        $url = (string) $proxyUrl;
        if ($url === '') {
            return ['bg' => null, 'dark' => false];
        }

        if (isset(self::$backdropMemo[$url])) {
            return self::$backdropMemo[$url];
        }

        if (! preg_match('#^/'.self::CACHE_ROOT.'/(card)/([a-f0-9]{2})/([a-f0-9]{2})/([a-f0-9]{40})\.webp#', $url, $m)) {
            return self::$backdropMemo[$url] = ['bg' => null, 'dark' => false];
        }

        $bgPath = public_path(self::CACHE_ROOT."/{$m[1]}/{$m[2]}/{$m[3]}/{$m[4]}.bg");
        if (! is_file($bgPath)) {
            return self::$backdropMemo[$url] = ['bg' => null, 'dark' => false];
        }

        $hex = trim((string) @file_get_contents($bgPath));
        if (! preg_match('/^#[a-f0-9]{6}$/i', $hex)) {
            return self::$backdropMemo[$url] = ['bg' => null, 'dark' => false];
        }

        return self::$backdropMemo[$url] = [
            'bg' => strtolower($hex),
            'dark' => self::isDarkHex($hex),
        ];
    }

    public static function isDarkHex(string $hex): bool
    {
        $clean = ltrim($hex, '#');
        if (strlen($clean) !== 6) {
            return false;
        }
        $r = hexdec(substr($clean, 0, 2));
        $g = hexdec(substr($clean, 2, 2));
        $b = hexdec(substr($clean, 4, 2));
        $luma = (0.299 * $r) + (0.587 * $g) + (0.114 * $b);

        return $luma < 148.0;
    }

    public static function sign(string $preset, string $sourceUrl): string
    {
        $key = (string) config('app.key', 'exereto-img-proxy');

        return substr(hash_hmac('sha256', self::CACHE_VERSION.'|'.$preset.'|'.$sourceUrl, $key), 0, 16);
    }

    public static function verify(string $preset, string $s1, string $s2, string $hash, string $encodedUrl, string $sig): ?string
    {
        if (! isset(self::PRESETS[$preset])) {
            return null;
        }

        $url = self::base64UrlDecode($encodedUrl);
        if ($url === null || ! preg_match('#^https?://#i', $url) || strlen($url) > 2048) {
            return null;
        }

        $expectedHash = sha1(self::CACHE_VERSION.'|'.$preset.'|'.$url);
        if (! hash_equals($expectedHash, $hash) || substr($expectedHash, 0, 2) !== $s1 || substr($expectedHash, 2, 2) !== $s2) {
            return null;
        }

        if (! hash_equals(self::sign($preset, $url), $sig)) {
            return null;
        }

        return $url;
    }

    public function cacheAbsolutePath(string $preset, string $s1, string $s2, string $hash): string
    {
        return public_path(self::CACHE_ROOT."/{$preset}/{$s1}/{$s2}/{$hash}.webp");
    }

    public function fetchProcessAndCache(string $sourceUrl, string $preset, string $destPath): ?string
    {
        if (is_file($destPath) && filesize($destPath) > 0) {
            $cached = @file_get_contents($destPath);
            if ($cached !== false && $cached !== '') {
                return $cached;
            }
        }

        $keyHash = sha1($preset.'|'.$sourceUrl);
        $failKey = 'img_proxy:fail:'.$keyHash;

        if (Cache::has($failKey)) {
            return null;
        }

        if (! $this->isSafeRemoteUrl($sourceUrl)) {
            return null;
        }

        $lock = Cache::lock('img_proxy:lock:'.$keyHash, 15);
        $acquired = false;

        try {
            $acquired = $lock->block(2);
        } catch (\Throwable) {
            $acquired = false;
        }

        try {
            // Повторная проверка диска: другой воркер мог уже сохранить файл, пока мы ждали лок
            if (is_file($destPath) && filesize($destPath) > 0) {
                $cached = @file_get_contents($destPath);
                if ($cached !== false && $cached !== '') {
                    return $cached;
                }
            }

            if (Cache::has($failKey)) {
                return null;
            }

            $binary = $this->downloadImage($this->candidateDownloadUrls($sourceUrl));
            if ($binary === null) {
                Cache::put($failKey, 1, 1800);

                return null;
            }

            $result = $this->processBinaryWithMeta($binary, $preset);
            if ($result === null) {
                Cache::put($failKey, 1, 1800);

                return null;
            }

            $this->publishImage($destPath, $result);

            return $result['webp'];
        } finally {
            if ($acquired) {
                $lock->release();
            }
        }
    }

    public function buildCachePath(string $preset, string $sourceUrl): string
    {
        $hash = sha1(self::CACHE_VERSION.'|'.$preset.'|'.$sourceUrl);

        return $this->cacheAbsolutePath($preset, substr($hash, 0, 2), substr($hash, 2, 2), $hash);
    }

    public function isUrlSafe(string $url): bool
    {
        return $this->isSafeRemoteUrl($url);
    }

    /**
     * @return string[]
     */
    public function candidateDownloadUrls(string $url): array
    {
        $candidates = [];
        if (preg_match('#^(https?://images\.e-shop\.gr/images/[A-Z0-9_-]+/)([^/]+)$#i', $url, $m)) {
            $candidates[] = $m[1].'BIG/'.$m[2];
        } elseif (preg_match('#^(https?://img\.modivo\.cloud/)productcard(\(.+)$#i', $url, $m)) {
            $candidates[] = $m[1].'zoom'.$m[2];
            $candidates[] = $m[1].'product'.$m[2];
        }
        $candidates[] = $url;
        if (preg_match('#^(https?://img\.modivo\.cloud/)zoom(\(.+)$#i', $url, $m)) {
            $candidates[] = $m[1].'product'.$m[2];
        }

        return $candidates;
    }

    public function cacheFromBinary(string $binary, string $preset, string $destPath): bool
    {
        $result = $this->processBinaryWithMeta($binary, $preset);
        if ($result === null) {
            return false;
        }

        return $this->publishImage($destPath, $result);
    }

    /** @param array{webp: string, bg: ?string} $result */
    private function publishImage(string $destPath, array $result): bool
    {
        if (! $this->writeAtomic($destPath, $result['webp'])) {
            return false;
        }
        if ($result['bg'] !== null && str_ends_with($destPath, '.webp')) {
            $this->writeAtomic(substr($destPath, 0, -5).'.bg', $result['bg']);
        }

        return true;
    }

    public function processBinary(string $binary, string $preset): ?string
    {
        $res = $this->processBinaryWithMeta($binary, $preset);

        return $res['webp'] ?? null;
    }

    /**
     * @return array{webp: string, bg: ?string}|null
     */
    private function processBinaryWithMeta(string $binary, string $preset): ?array
    {
        if (! function_exists('imagecreatefromstring') || ! function_exists('imagewebp')) {
            return null;
        }

        if (! $this->canDecode($binary)) {
            return null;
        }

        $src = @imagecreatefromstring($binary);
        if ($src === false) {
            return null;
        }

        $srcW = imagesx($src);
        $srcH = imagesy($src);
        if (! $this->supportsDimensions($srcW, $srcH)) {
            imagedestroy($src);

            return null;
        }

        $cfg = self::PRESETS[$preset] ?? self::PRESETS['card'];
        $bgHex = null;

        if (in_array($preset, ['card', 'chip'], true)) {
            $canvas = $this->buildSmartCardCanvas($src, (int) $cfg['max']);
            imagedestroy($src);
            if ($preset === 'card' && $canvas !== false) {
                $bgHex = $this->extractCardBackdropHex($canvas);
            }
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

        if (! $ok || ! is_string($webp) || $webp === '') {
            return null;
        }

        return ['webp' => $webp, 'bg' => $bgHex];
    }

    private function canDecode(string $binary): bool
    {
        if ($binary === '' || strlen($binary) > self::MAX_DOWNLOAD_BYTES) {
            return false;
        }

        $dimensions = @getimagesizefromstring($binary);

        return $dimensions !== false && $this->supportsDimensions($dimensions[0], $dimensions[1]);
    }

    private function supportsDimensions(int $width, int $height): bool
    {
        return min($width, $height) >= 4
            && max($width, $height) <= self::MAX_SOURCE_SIDE
            && $width * $height <= self::MAX_SOURCE_PIXELS;
    }

    /**
     * Формирует квадрат 480x480 для верхней зоны карточки:
     * 1) Если студийный кадр обёрнут магазином во «вшитые» белые поля (epapoutsia.gr и др.) -> срезает их.
     * 2) Истинно белые фото (iPhone, планшеты, Dior) -> нормализует по фактическим границам объекта в безопасную Apple-рамку.
     * 3) Студийные серые/цветные кадры -> бесшовно заполняют весь квадрат от края до края без обрезки товара.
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

        // 0. Если в исходник вшиты белые поля вокруг студийного прямоугольника (как у epapoutsia.gr) — убираем их
        $trimmed = $this->trimEmbeddedWhiteBars($opaque);
        if ($trimmed !== null) {
            imagedestroy($opaque);
            $opaque = $trimmed;
            $srcW = imagesx($opaque);
            $srcH = imagesy($opaque);
        }

        $canvas = imagecreatetruecolor($size, $size);
        if ($canvas === false) {
            imagedestroy($opaque);

            return false;
        }

        // 1. Белый фон -> нормализация по контуру объекта в безопасную зону (не режет и не прижимает телефоны/флаконы)
        if ($this->isMostlyWhiteBackground($opaque)) {
            $cWhite = imagecolorallocate($canvas, 255, 255, 255);
            imagefill($canvas, 0, 0, $cWhite);

            $bounds = $this->findNonWhiteBounds($opaque);
            if ($bounds !== null) {
                $bLeft = $bounds['left'];
                $bTop = $bounds['top'];
                $bW = $bounds['right'] - $bLeft + 1;
                $bH = $bounds['bottom'] - $bTop + 1;

                // Если объект обрезан только по нижнему краю (модель/ноги на белом), прижимаем его к низу, не подвешивая в воздухе
                $touchesBottomOnly = ($bounds['bottom'] >= $srcH - 4) && ($bounds['top'] > (int) round($srcH * 0.05));

                if ($touchesBottomOnly) {
                    $safeW = (int) round($size * 0.84);
                    $safeH = (int) round($size * 0.86);
                    $scale = min($safeW / $bW, $safeH / $bH);
                    $dstW = max(1, (int) round($bW * $scale));
                    $dstH = max(1, (int) round($bH * $scale));
                    $ox = intdiv($size - $dstW, 2);
                    $oy = $size - $dstH;
                } else {
                    // Телефоны, планшеты, флаконы: безопасный верхний отступ 14% под сердечко/скидку и чистый воздух со всех сторон
                    $safeW = (int) round($size * 0.78);
                    $safeH = (int) round($size * 0.74);
                    $scale = min($safeW / $bW, $safeH / $bH);
                    $dstW = max(1, (int) round($bW * $scale));
                    $dstH = max(1, (int) round($bH * $scale));
                    $ox = intdiv($size - $dstW, 2);
                    $oy = (int) round($size * 0.14) + intdiv($safeH - $dstH, 2);
                }

                imagecopyresampled($canvas, $opaque, $ox, $oy, $bLeft, $bTop, $dstW, $dstH, $bW, $bH);
            } else {
                $inner = (int) round($size * 0.82);
                $scale = min($inner / $srcW, $inner / $srcH);
                $dstW = max(1, (int) round($srcW * $scale));
                $dstH = max(1, (int) round($srcH * $scale));
                $ox = intdiv($size - $dstW, 2);
                $oy = intdiv($size - $dstH, 2);
                imagecopyresampled($canvas, $opaque, $ox, $oy, 0, 0, $dstW, $dstH, $srcW, $srcH);
            }

            imagedestroy($opaque);

            return $canvas;
        }

        if ($srcW === $srcH) {
            imagecopyresampled($canvas, $opaque, 0, 0, 0, 0, $size, $size, $srcW, $srcH);
            imagedestroy($opaque);

            return $canvas;
        }

        // 3. Портретные студийные фото (Epapoutsia, Hionidis, Modivo, Stradivarius)
        if ($srcH > $srcW) {
            $bg = $this->detectUniformEdgeBackdrop($opaque, 'vertical');
            if ($bg !== null) {
                [$bgR, $bgG, $bgB] = $bg;
                $bgColor = imagecolorallocate($canvas, $bgR, $bgG, $bgB);
                imagefill($canvas, 0, 0, $bgColor);

                $dstH = $size;
                $dstW = max(1, (int) round($srcW * ($size / $srcH)));
                $offsetX = intdiv($size - $dstW, 2);

                imagecopyresampled($canvas, $opaque, $offsetX, 0, 0, 0, $dstW, $dstH, $srcW, $srcH);

                if ($offsetX > 0) {
                    $this->extendHorizontalBackdrop($canvas, 0, $offsetX - 1, min($size - 1, $offsetX + 1), $bgR, $bgG, $bgB);
                }
                $rightStart = $offsetX + $dstW;
                if ($rightStart < $size) {
                    $this->extendHorizontalBackdrop($canvas, $rightStart, $size - 1, max(0, $rightStart - 2), $bgR, $bgG, $bgB);
                }

                imagedestroy($opaque);

                return $canvas;
            }

            // Неоднородное лайфстайл-фото: аккуратный cover с привязкой к верху (15%)
            $cropSide = $srcW;
            $sy = ($srcH - $cropSide) <= $srcH * 0.06
                ? intdiv($srcH - $cropSide, 2)
                : (int) round(($srcH - $cropSide) * 0.15);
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

        $cropSide = $srcH;
        $sx = intdiv($srcW - $cropSide, 2);
        imagecopyresampled($canvas, $opaque, 0, 0, $sx, 0, $size, $size, $cropSide, $cropSide);
        imagedestroy($opaque);

        return $canvas;
    }

    /**
     * Обнаруживает и срезает «вшитые» белые полосы (pillarbox/letterbox), которыми некоторые магазины
     * (например, epapoutsia.gr) дополняют портретные студийные фото до квадрата.
     * Возвращает вырезанный студийный кадр или null, если исходник — обычный товар на белом фоне.
     */
    private function trimEmbeddedWhiteBars(\GdImage $img): ?\GdImage
    {
        $w = imagesx($img);
        $h = imagesy($img);
        if ($w < 40 || $h < 40) {
            return null;
        }

        $isColWhite = static function (\GdImage $im, int $x, int $height): bool {
            $steps = 16;
            $nonWhite = 0;
            for ($i = 0; $i < $steps; $i++) {
                $y = (int) round(($height - 1) * ($i / ($steps - 1)));
                $rgb = imagecolorat($im, $x, $y);
                if ((($rgb >> 16) & 0xFF) < 245 || (($rgb >> 8) & 0xFF) < 245 || ($rgb & 0xFF) < 245) {
                    $nonWhite++;
                }
            }

            return $nonWhite <= 1;
        };

        $isRowWhite = static function (\GdImage $im, int $y, int $width): bool {
            $steps = 16;
            $nonWhite = 0;
            for ($i = 0; $i < $steps; $i++) {
                $x = (int) round(($width - 1) * ($i / ($steps - 1)));
                $rgb = imagecolorat($im, $x, $y);
                if ((($rgb >> 16) & 0xFF) < 245 || (($rgb >> 8) & 0xFF) < 245 || ($rgb & 0xFF) < 245) {
                    $nonWhite++;
                }
            }

            return $nonWhite <= 1;
        };

        $maxTrimX = (int) floor($w * 0.30);
        $left = 0;
        while ($left < $maxTrimX && $isColWhite($img, $left, $h)) {
            $left++;
        }
        $right = $w - 1;
        while ($right > ($w - 1 - $maxTrimX) && $isColWhite($img, $right, $h)) {
            $right--;
        }

        $maxTrimY = (int) floor($h * 0.30);
        $top = 0;
        while ($top < $maxTrimY && $isRowWhite($img, $top, $w)) {
            $top++;
        }
        $bottom = $h - 1;
        while ($bottom > ($h - 1 - $maxTrimY) && $isRowWhite($img, $bottom, $w)) {
            $bottom--;
        }

        $trimX = $left + ($w - 1 - $right);
        $trimY = $top + ($h - 1 - $bottom);

        // Вшитые полосы (pillarbox/letterbox) всегда идут строго по одной оси — по второй фото доходит до края кадра
        $hasPillarbox = $left >= 3
            && ($w - 1 - $right) >= 3
            && $trimX >= (int) round($w * 0.04)
            && $top <= 1
            && ($h - 1 - $bottom) <= 1;

        $hasLetterbox = $top >= 3
            && ($h - 1 - $bottom) >= 3
            && $trimY >= (int) round($h * 0.04)
            && $left <= 1
            && ($w - 1 - $right) <= 1;

        if (! $hasPillarbox && ! $hasLetterbox) {
            return null;
        }

        if ($hasPillarbox) {
            $left = min($right - 16, $left + 2);
            $right = max($left + 16, $right - 2);
            $top = 0;
            $bottom = $h - 1;
        } else {
            $top = min($bottom - 16, $top + 2);
            $bottom = max($top + 16, $bottom - 2);
            $left = 0;
            $right = $w - 1;
        }

        $newW = $right - $left + 1;
        $newH = $bottom - $top + 1;
        if ($newW < (int) round($w * 0.42) || $newH < (int) round($h * 0.42)) {
            return null;
        }

        $cropped = imagecreatetruecolor($newW, $newH);
        if ($cropped === false) {
            return null;
        }
        imagecopy($cropped, $img, 0, 0, $left, $top, $newW, $newH);

        $axis = $hasPillarbox ? 'vertical' : 'horizontal';
        $edgeBg = $this->detectUniformEdgeBackdrop($cropped, $axis);
        if ($edgeBg === null) {
            imagedestroy($cropped);

            return null;
        }

        // Отсекаем цветные коробки и корпуса устройств: студийный фон внутри полос всегда нейтральный светло-серый/бежевый
        $bgMin = min($edgeBg[0], $edgeBg[1], $edgeBg[2]);
        $bgMax = max($edgeBg[0], $edgeBg[1], $edgeBg[2]);
        if ($bgMin < 175 || $bgMax > 245 || ($bgMax - $bgMin) > 24) {
            imagedestroy($cropped);

            return null;
        }

        // Минимум 3 из 4 углов внутреннего кадра должны совпадать с найденным студийным фоном
        $padX = min(4, max(1, intdiv($newW, 40)));
        $padY = min(4, max(1, intdiv($newH, 40)));
        $corners = [
            [$padX, $padY],
            [$newW - 1 - $padX, $padY],
            [$padX, $newH - 1 - $padY],
            [$newW - 1 - $padX, $newH - 1 - $padY],
        ];
        $cornerHits = 0;
        foreach ($corners as [$cx, $cy]) {
            $rgb = imagecolorat($cropped, $cx, $cy);
            $r = ($rgb >> 16) & 0xFF;
            $g = ($rgb >> 8) & 0xFF;
            $b = $rgb & 0xFF;
            if (max(abs($r - $edgeBg[0]), abs($g - $edgeBg[1]), abs($b - $edgeBg[2])) <= 24) {
                $cornerHits++;
            }
        }
        if ($cornerHits < 3) {
            imagedestroy($cropped);

            return null;
        }

        return $cropped;
    }

    /**
     * Находит фактический прямоугольник не-белого объекта внутри фото на белом фоне.
     *
     * @return array{left: int, top: int, right: int, bottom: int}|null
     */
    private function findNonWhiteBounds(\GdImage $img): ?array
    {
        $w = imagesx($img);
        $h = imagesy($img);
        $step = max(1, intdiv(max($w, $h), 240));

        $minX = $w;
        $minY = $h;
        $maxX = -1;
        $maxY = -1;

        for ($y = 0; $y < $h; $y += $step) {
            for ($x = 0; $x < $w; $x += $step) {
                $rgb = imagecolorat($img, $x, $y);
                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;
                if ($r < 246 || $g < 246 || $b < 246) {
                    if ($x < $minX) {
                        $minX = $x;
                    }
                    if ($x > $maxX) {
                        $maxX = $x;
                    }
                    if ($y < $minY) {
                        $minY = $y;
                    }
                    if ($y > $maxY) {
                        $maxY = $y;
                    }
                }
            }
        }

        if ($maxX < $minX || $maxY < $minY) {
            return null;
        }

        $pad = max(2, $step * 2);

        return [
            'left' => max(0, $minX - $pad),
            'top' => max(0, $minY - $pad),
            'right' => min($w - 1, $maxX + $pad),
            'bottom' => min($h - 1, $maxY + $pad),
        ];
    }

    private function extractCardBackdropHex(\GdImage $canvas): string
    {
        $w = imagesx($canvas);
        $h = imagesy($canvas);

        $bottomSamples = [];
        $yBottom = max(0, $h - 4);
        for ($i = 0; $i < 14; $i++) {
            $x = (int) round(($w - 1) * (0.04 + 0.92 * ($i / 13)));
            $rgb = imagecolorat($canvas, $x, $yBottom);
            $bottomSamples[] = [($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF];
        }

        [$bR, $bG, $bB, $bMatches] = $this->medianAndCohesion($bottomSamples, 22);
        if ($bMatches >= 10) {
            return $this->formatBackdropHex($bR, $bG, $bB);
        }

        $sideSamples = [];
        $xs = [min($w - 1, 4), min($w - 1, 14), max(0, $w - 15), max(0, $w - 5)];
        for ($i = 0; $i < 5; $i++) {
            $y = (int) round(($h - 1) * (0.58 + 0.38 * ($i / 4)));
            foreach ($xs as $x) {
                $rgb = imagecolorat($canvas, $x, $y);
                $sideSamples[] = [($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF];
            }
        }

        [$sR, $sG, $sB, $sMatches] = $this->medianAndCohesion($sideSamples, 24);
        if ($sMatches >= 12) {
            return $this->formatBackdropHex($sR, $sG, $sB);
        }

        return $this->formatBackdropHex($bR, $bG, $bB);
    }

    /**
     * @param  array<int, array{0: int, 1: int, 2: int}>  $samples
     * @return array{0: int, 1: int, 2: int, 3: int}
     */
    private function medianAndCohesion(array $samples, int $tolerance): array
    {
        $rs = array_column($samples, 0);
        $gs = array_column($samples, 1);
        $bs = array_column($samples, 2);
        sort($rs);
        sort($gs);
        sort($bs);
        $mid = intdiv(count($samples), 2);
        $medR = (int) $rs[$mid];
        $medG = (int) $gs[$mid];
        $medB = (int) $bs[$mid];

        $matches = 0;
        foreach ($samples as [$r, $g, $b]) {
            if (max(abs($r - $medR), abs($g - $medG), abs($b - $medB)) <= $tolerance) {
                $matches++;
            }
        }

        return [$medR, $medG, $medB, $matches];
    }

    private function formatBackdropHex(int $r, int $g, int $b): string
    {
        if ($r >= 247 && $g >= 247 && $b >= 247) {
            return '#ffffff';
        }

        return sprintf('#%02x%02x%02x', max(0, min(255, $r)), max(0, min(255, $g)), max(0, min(255, $b)));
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
        $cornerHits = 0;
        foreach ($probes as $idx => [$px, $py]) {
            $rgb = imagecolorat($img, max(0, min($w - 1, $px)), max(0, min($h - 1, $py)));
            $r = ($rgb >> 16) & 0xFF;
            $g = ($rgb >> 8) & 0xFF;
            $b = $rgb & 0xFF;
            if ($r >= 246 && $g >= 246 && $b >= 246) {
                $hits++;
                if ($idx < 4) {
                    $cornerHits++;
                }
            }
        }

        return $cornerHits === 4 || $hits >= 6;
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

        [$medR, $medG, $medB, $matching] = $this->medianAndCohesion($samples, 24);

        return $matching >= 17 ? [$medR, $medG, $medB] : null;
    }

    private function extendHorizontalBackdrop(\GdImage $canvas, int $xStart, int $xEnd, int $sampleX, int $bgR, int $bgG, int $bgB): void
    {
        $h = imagesy($canvas);
        $rawRows = [];
        for ($y = 0; $y < $h; $y++) {
            $rgb = imagecolorat($canvas, $sampleX, $y);
            $r = ($rgb >> 16) & 0xFF;
            $g = ($rgb >> 8) & 0xFF;
            $b = $rgb & 0xFF;
            $rawRows[$y] = max(abs($r - $bgR), abs($g - $bgG), abs($b - $bgB)) > 65
                ? null
                : [$r, $g, $b];
        }

        $rows = $this->interpolateBackdropSamples($rawRows, $bgR, $bgG, $bgB);
        $radius = 6;
        for ($y = 0; $y < $h; $y++) {
            $sumR = $sumG = $sumB = $cnt = 0;
            $from = max(0, $y - $radius);
            $to = min($h - 1, $y + $radius);
            for ($k = $from; $k <= $to; $k++) {
                $sumR += $rows[$k][0];
                $sumG += $rows[$k][1];
                $sumB += $rows[$k][2];
                $cnt++;
            }
            $col = ((int) round($sumR / $cnt) << 16) | ((int) round($sumG / $cnt) << 8) | (int) round($sumB / $cnt);
            imageline($canvas, $xStart, $y, $xEnd, $y, $col);
        }
    }

    private function extendVerticalBackdrop(\GdImage $canvas, int $yStart, int $yEnd, int $sampleY, int $bgR, int $bgG, int $bgB): void
    {
        $w = imagesx($canvas);
        $rawCols = [];
        for ($x = 0; $x < $w; $x++) {
            $rgb = imagecolorat($canvas, $x, $sampleY);
            $r = ($rgb >> 16) & 0xFF;
            $g = ($rgb >> 8) & 0xFF;
            $b = $rgb & 0xFF;
            $rawCols[$x] = max(abs($r - $bgR), abs($g - $bgG), abs($b - $bgB)) > 65
                ? null
                : [$r, $g, $b];
        }

        $cols = $this->interpolateBackdropSamples($rawCols, $bgR, $bgG, $bgB);
        $radius = 6;
        for ($x = 0; $x < $w; $x++) {
            $sumR = $sumG = $sumB = $cnt = 0;
            $from = max(0, $x - $radius);
            $to = min($w - 1, $x + $radius);
            for ($k = $from; $k <= $to; $k++) {
                $sumR += $cols[$k][0];
                $sumG += $cols[$k][1];
                $sumB += $cols[$k][2];
                $cnt++;
            }
            $col = ((int) round($sumR / $cnt) << 16) | ((int) round($sumG / $cnt) << 8) | (int) round($sumB / $cnt);
            imageline($canvas, $x, $yStart, $x, $yEnd, $col);
        }
    }

    /**
     * @param  array<int, array{0: int, 1: int, 2: int}|null>  $samples
     * @return array<int, array{0: int, 1: int, 2: int}>
     */
    private function interpolateBackdropSamples(array $samples, int $bgR, int $bgG, int $bgB): array
    {
        $n = count($samples);
        $validIdx = [];
        for ($i = 0; $i < $n; $i++) {
            if ($samples[$i] !== null) {
                $validIdx[] = $i;
            }
        }

        if ($validIdx === []) {
            return array_fill(0, $n, [$bgR, $bgG, $bgB]);
        }

        $out = [];
        $vCount = count($validIdx);
        $vPos = 0;
        for ($i = 0; $i < $n; $i++) {
            if ($samples[$i] !== null) {
                $out[$i] = $samples[$i];
                while ($vPos + 1 < $vCount && $validIdx[$vPos] < $i) {
                    $vPos++;
                }

                continue;
            }

            while ($vPos < $vCount && $validIdx[$vPos] < $i) {
                $vPos++;
            }

            if ($vPos === 0) {
                $out[$i] = $samples[$validIdx[0]];
            } elseif ($vPos >= $vCount) {
                $out[$i] = $samples[$validIdx[$vCount - 1]];
            } else {
                $prev = $validIdx[$vPos - 1];
                $next = $validIdx[$vPos];
                $t = ($i - $prev) / max(1, $next - $prev);
                $p = $samples[$prev];
                $q = $samples[$next];
                $out[$i] = [
                    (int) round($p[0] + ($q[0] - $p[0]) * $t),
                    (int) round($p[1] + ($q[1] - $p[1]) * $t),
                    (int) round($p[2] + ($q[2] - $p[2]) * $t),
                ];
            }
        }

        return $out;
    }

    private function isSafeRemoteUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (! $parts || empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }
        $scheme = strtolower((string) $parts['scheme']);
        if (! in_array($scheme, ['http', 'https'], true)) {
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
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }

        return true;
    }

    /** @param list<string> $candidates */
    public function cacheDownloadedImage(?string $body, array $candidates, string $preset, string $destPath): bool
    {
        if ($body === null || ! $this->canDecode($body)) {
            $body = $this->downloadImage(array_slice($candidates, 1));
        }

        return $body !== null && $this->cacheFromBinary($body, $preset, $destPath);
    }

    /** @param list<string> $candidates */
    private function downloadImage(array $candidates): ?string
    {
        foreach ($candidates as $candidateUrl) {
            try {
                $resp = Http::timeout(4)
                    ->connectTimeout(2)
                    ->withHeaders([
                        'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
                        'Accept' => 'image/webp,image/avif,image/apng,image/*,*/*;q=0.8',
                    ])
                    ->get($candidateUrl);

                if (! $resp->successful()) {
                    continue;
                }

                $body = $resp->body();
                if (! $this->canDecode($body)) {
                    continue;
                }

                return $body;
            } catch (\Throwable $e) {
                Log::debug('ImageProxy download failed', ['url' => $candidateUrl, 'error' => $e->getMessage()]);
            }
        }

        return null;
    }

    private function writeAtomic(string $destPath, string $content): bool
    {
        $dir = dirname($destPath);
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $tmp = $destPath.'.tmp.'.getmypid().'.'.mt_rand(1000, 9999);
        if (@file_put_contents($tmp, $content, LOCK_EX) !== strlen($content) || ! @rename($tmp, $destPath)) {
            @unlink($tmp);

            return false;
        }

        return true;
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
