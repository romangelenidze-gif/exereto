<?php

namespace Tests\Feature;

use App\Services\ImageProxyService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ImageProxyTest extends TestCase
{
    /** @var array<int, string> */
    private array $proxyUrlsToClean = [];

    public function test_moustakas_cards_and_gallery_use_originals_when_the_resize_endpoint_fails(): void
    {
        $proxy = app(ImageProxyService::class);
        $host = 'https://www.moustakastoys.gr';
        $file = '/files/products/401940010200/401940010200.jpg';
        foreach (['/images/800x800/1/jpg', '/images/800x800/jpg'] as $resize) {
            $source = $host.$resize.$file;
            $this->assertSame([$host.$file, $source], $proxy->candidateDownloadUrls($source));
            $this->assertNull(ImageProxyService::cachedCardUrl($source));
            foreach (['card', 'pdp', 'chip'] as $preset) {
                $this->assertSame($host.$file, ImageProxyService::url($source, $preset));
            }
        }

        $other = 'https://example.org/images/800x800/jpg'.$file;
        $this->assertSame([$other], $proxy->candidateDownloadUrls($other));
    }

    public function test_rejects_oversized_images_before_resizing_even_when_compressed_to_a_small_file(): void
    {
        ob_start();
        imagepng(imagecreatetruecolor(8193, 16));
        $png = ob_get_clean();
        $proxy = app(ImageProxyService::class);
        $this->assertNull($proxy->processBinary($png, 'pdp'));
        $this->assertNull($proxy->processBinary($png, 'card'));
    }

    public function test_warming_uses_the_original_modivo_image_when_larger_sources_are_unusable(): void
    {
        $proxy = app(ImageProxyService::class);
        $url = 'https://img.modivo.cloud/productcard(test.jpg)';
        $candidates = $proxy->candidateDownloadUrls($url);
        $this->trackProxyUrl(ImageProxyService::url($url));
        $path = $proxy->buildCachePath('card', $url);
        ob_start();
        imagepng(imagecreatetruecolor(32, 32));
        $png = ob_get_clean();
        Http::fake([
            $candidates[1] => Http::response('not an image'),
            $url => Http::response($png),
        ]);
        $this->assertTrue($proxy->cacheDownloadedImage('invalid', $candidates, 'card', $path));
        $this->assertSame(IMAGETYPE_WEBP, getimagesize($path)[2]);
        Http::assertSentCount(2);
    }

    public function test_studio_fill_preserves_product_edges_and_detail_aspect_ratio(): void
    {
        $src = imagecreatetruecolor(1000, 950);
        imagefill($src, 0, 0, 0xDCDCDC);
        imagefilledrectangle($src, 0, 410, 999, 540, 0x303030);
        imagefilledrectangle($src, 0, 410, 20, 540, 0xEE1111);
        ob_start();
        imagepng($src);
        $png = ob_get_clean();
        $proxy = app(ImageProxyService::class);
        foreach (['card' => 480, 'chip' => 240] as $preset => $size) {
            $out = imagecreatefromstring($proxy->processBinary($png, $preset));
            $this->assertSame([$size, $size], [imagesx($out), imagesy($out)]);
            $this->assertGreaterThan(180, (imagecolorat($out, 1, intdiv($size, 2)) >> 16) & 255);
            $this->assertEqualsWithDelta(220, imagecolorat($out, 10, 1) & 255, 6);
        }
        $detail = imagecreatefromstring($proxy->processBinary($png, 'pdp'));
        $this->assertSame([900, 855], [imagesx($detail), imagesy($detail)]);
    }

    public function test_empty_cache_files_and_failed_publication_are_not_hits(): void
    {
        $proxy = app(ImageProxyService::class);
        $url = 'https://cdn.example.com/'.bin2hex(random_bytes(8)).'.png';
        $path = $proxy->buildCachePath('card', $url);
        File::ensureDirectoryExists(dirname($path));
        touch($path);
        try {
            $this->assertStringContainsString('?u=', ImageProxyService::url($url));
            ob_start();
            imagepng(imagecreatetruecolor(32, 32));
            $png = ob_get_clean();
            $this->assertFalse($proxy->cacheFromBinary($png, 'card', $path.'/blocked.webp'));
            $this->assertTrue($proxy->cacheFromBinary($png, 'card', $path));
            $this->assertStringNotContainsString('?', ImageProxyService::url($url));
        } finally {
            File::delete($path, substr($path, 0, -5).'.bg');
        }
    }

    public function test_pruning_preserves_active_writes_and_unrelated_files(): void
    {
        $original = public_path();
        $root = sys_get_temp_dir().'/exereto-'.bin2hex(random_bytes(8));
        $dir = $root.'/img-cache/card/ab/cd';
        File::ensureDirectoryExists($dir);
        $path = $dir.'/'.str_repeat('a', 40).'.webp';
        try {
            app()->usePublicPath($root);
            touch($path.'.tmp.123.1234');
            touch($path.'.tmp.123.5678', time() - 86400);
            touch($path, time() - 40 * 86400);
            touch($dir.'/.gitignore', time() - 40 * 86400);
            $this->artisan('img-cache:prune')->assertSuccessful();
            $this->assertFileExists($path.'.tmp.123.1234');
            $this->assertFileExists($dir.'/.gitignore');
            $this->assertFileDoesNotExist($path.'.tmp.123.5678');
            $this->assertFileDoesNotExist($path);
        } finally {
            app()->usePublicPath($original);
            File::deleteDirectory($root);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->proxyUrlsToClean as $url) {
            $this->cleanupCachedFiles($url);
        }
        $this->proxyUrlsToClean = [];
        parent::tearDown();
    }

    private function trackProxyUrl(string $proxyUrl): string
    {
        $this->cleanupCachedFiles($proxyUrl);
        $this->proxyUrlsToClean[] = $proxyUrl;

        return $proxyUrl;
    }

    public function test_trims_embedded_white_pillarboxes_and_extends_studio_backdrop_edge_to_edge(): void
    {
        // Имитация квадратного JPEG от epapoutsia.gr: белые полосы по бокам (0..79 и 520..599) + серый студийный кадр внутри
        $src = imagecreatetruecolor(600, 600);
        $white = imagecolorallocate($src, 255, 255, 255);
        $grey = imagecolorallocate($src, 232, 232, 230);
        $shoe = imagecolorallocate($src, 70, 50, 45);
        imagefill($src, 0, 0, $white);
        imagefilledrectangle($src, 80, 0, 519, 599, $grey);
        imagefilledrectangle($src, 160, 260, 440, 480, $shoe);

        ob_start();
        imagepng($src);
        $pngBinary = (string) ob_get_clean();
        imagedestroy($src);

        $remoteUrl = 'https://cdn.example.com/epapoutsia-pillarbox-puma.png';
        Http::fake([
            $remoteUrl => Http::response($pngBinary, 200, ['Content-Type' => 'image/png']),
        ]);

        $proxyUrl = $this->trackProxyUrl(ImageProxyService::url($remoteUrl, 'card'));
        $res = $this->get($proxyUrl);
        $res->assertOk();
        $res->assertHeader('Content-Type', 'image/webp');

        $out = imagecreatefromstring((string) $res->getContent());
        $this->assertNotFalse($out);
        $this->assertSame(480, imagesx($out));
        $this->assertSame(480, imagesy($out));

        // Белые боковые полосы должны полностью исчезнуть — крайний левый пиксель стал студийно-серым
        $leftEdge = imagecolorat($out, 4, 240);
        $this->assertLessThanOrEqual(242, ($leftEdge >> 16) & 0xFF);
        $this->assertGreaterThanOrEqual(222, ($leftEdge >> 16) & 0xFF);

        imagedestroy($out);
        $this->cleanupCachedFiles($proxyUrl);
    }

    public function test_frames_tightly_cropped_white_background_device_with_safe_margins(): void
    {
        // Имитация iPhone 17e на белом фоне, обрезанного почти в 0px сверху и снизу
        $src = imagecreatetruecolor(600, 600);
        $white = imagecolorallocate($src, 255, 255, 255);
        $phone = imagecolorallocate($src, 240, 180, 195);
        imagefill($src, 0, 0, $white);
        imagefilledrectangle($src, 110, 2, 490, 597, $phone);

        ob_start();
        imagepng($src);
        $pngBinary = (string) ob_get_clean();
        imagedestroy($src);

        $remoteUrl = 'https://cdn.example.com/public-iphone-tight.png';
        Http::fake([
            $remoteUrl => Http::response($pngBinary, 200, ['Content-Type' => 'image/png']),
        ]);

        $proxyUrl = $this->trackProxyUrl(ImageProxyService::url($remoteUrl, 'card'));
        $res = $this->get($proxyUrl);
        $res->assertOk();

        $out = imagecreatefromstring((string) $res->getContent());
        $this->assertNotFalse($out);

        // Верхняя зона (y=24) должна оставаться чистым белым воздухом — телефон не прилипает к верхнему краю/сердечку
        $topAir = imagecolorat($out, 240, 24);
        $this->assertGreaterThanOrEqual(250, ($topAir >> 16) & 0xFF);
        $this->assertGreaterThanOrEqual(250, ($topAir >> 8) & 0xFF);
        $this->assertGreaterThanOrEqual(250, $topAir & 0xFF);

        // Сам телефон по центру сохранил цвет
        $center = imagecolorat($out, 240, 240);
        $this->assertLessThanOrEqual(210, $center & 0xFF);

        imagedestroy($out);
        $this->cleanupCachedFiles($proxyUrl);
    }

    public function test_studio_fill_is_cached_in_webp_without_a_separate_background_file(): void
    {
        $src = imagecreatetruecolor(300, 400);
        $grey = imagecolorallocate($src, 228, 230, 233);
        $pants = imagecolorallocate($src, 25, 28, 36);
        imagefill($src, 0, 0, $grey);
        imagefilledrectangle($src, 95, 60, 205, 399, $pants);

        ob_start();
        imagepng($src);
        $pngBinary = (string) ob_get_clean();
        imagedestroy($src);

        $remoteUrl = 'https://cdn.example.com/studio-model-pants-v6.png';
        Http::fake([
            $remoteUrl => Http::response($pngBinary, 200, ['Content-Type' => 'image/png']),
        ]);

        $proxyUrl = $this->trackProxyUrl(ImageProxyService::url($remoteUrl, 'card'));
        $bytes = $this->get($proxyUrl)->assertOk()->getContent();
        $path = app(ImageProxyService::class)->buildCachePath('card', $remoteUrl);
        $this->assertSame($bytes, file_get_contents($path));
        $this->assertFileDoesNotExist(substr($path, 0, -5).'.bg');
        $out = imagecreatefromstring($bytes);
        foreach ([2, 477] as $x) {
            $this->assertEqualsWithDelta(228, (imagecolorat($out, $x, 240) >> 16) & 255, 6);
        }
        $this->assertSame($bytes, $this->get(ImageProxyService::url($remoteUrl))->assertOk()->getContent());
        Http::assertSentCount(1);

        $this->cleanupCachedFiles($proxyUrl);
    }

    public function test_rejects_forged_signature_against_ssrf(): void
    {
        $url = ImageProxyService::url('https://cdn.example.com/item.jpg', 'card');
        $tampered = preg_replace('/s=[a-f0-9]+/', 's=deadbeef00000000', $url);

        $this->get((string) $tampered)->assertForbidden();
    }

    public function test_upgrades_eshop_thumbnail_to_big_and_frames_four_white_corner_gadgets(): void
    {
        // Имитация полноразмерных круглых часов Garmin (600x600) на белом фоне:
        // товар касается всех 4 середин сторон, но все 4 угла чисто белые
        $big = imagecreatetruecolor(600, 600);
        $white = imagecolorallocate($big, 255, 255, 255);
        $lime = imagecolorallocate($big, 195, 225, 110);
        imagefill($big, 0, 0, $white);
        imagefilledellipse($big, 300, 300, 596, 596, $lime);

        ob_start();
        imagepng($big);
        $bigBinary = (string) ob_get_clean();
        imagedestroy($big);

        $thumbUrl = 'https://images.e-shop.gr/images/TEL/TEL.096488.jpg';
        $bigUrl = 'https://images.e-shop.gr/images/TEL/BIG/TEL.096488.jpg';

        Http::fake([
            $bigUrl => Http::response($bigBinary, 200, ['Content-Type' => 'image/png']),
            $thumbUrl => Http::response('should-not-be-used', 500),
        ]);

        $proxyUrl = $this->trackProxyUrl(ImageProxyService::url($thumbUrl, 'card'));
        $res = $this->get($proxyUrl);
        $res->assertOk();
        $res->assertHeader('Content-Type', 'image/webp');

        $out = imagecreatefromstring((string) $res->getContent());
        $this->assertNotFalse($out);

        // Верхняя зона (y=24) должна остаться чистым белым воздухом (не растянуто вплотную к краю)
        $topAir = imagecolorat($out, 240, 24);
        $this->assertGreaterThanOrEqual(250, ($topAir >> 16) & 0xFF);
        $this->assertGreaterThanOrEqual(250, ($topAir >> 8) & 0xFF);
        $this->assertGreaterThanOrEqual(250, $topAir & 0xFF);

        // В центре — цвет часов из BIG-версии
        $center = imagecolorat($out, 240, 240);
        $this->assertLessThanOrEqual(135, $center & 0xFF);

        imagedestroy($out);
    }

    public function test_caches_failed_remote_image_negatively_to_protect_workers(): void
    {
        $brokenUrl = 'https://cdn.example.com/broken-404-image.jpg';
        Http::fake([
            $brokenUrl => Http::response('Not Found', 404),
        ]);

        $proxyUrl = $this->trackProxyUrl(ImageProxyService::url($brokenUrl, 'card'));

        // Первый запрос: получает 404 от магазина и отдаёт 302 на оригинал
        $this->get($proxyUrl)->assertRedirect($brokenUrl);
        // Второй запрос: мгновенный 302 из негативного кэша без повторного HTTP-запроса
        $this->get($proxyUrl)->assertRedirect($brokenUrl);

        Http::assertSentCount(1);
    }

    private function cleanupCachedFiles(string $proxyUrl): void
    {
        $pathPart = parse_url($proxyUrl, PHP_URL_PATH);
        if (is_string($pathPart)) {
            $webp = public_path($pathPart);
            $bg = preg_replace('/\.webp$/i', '.bg', $webp);
            if (is_file($webp)) {
                @unlink($webp);
            }
            if (is_string($bg) && is_file($bg)) {
                @unlink($bg);
            }
        }
    }
}
