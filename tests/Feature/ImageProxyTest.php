<?php

namespace Tests\Feature;

use App\Services\ImageProxyService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ImageProxyTest extends TestCase
{
    public function test_extends_portrait_studio_backdrop_seamlessly_to_square_without_cropping(): void
    {
        // Портретное фото 300x400 (как epapoutsia/hionidis): студийно-серый фон + яркий товар по центру
        $src = imagecreatetruecolor(300, 400);
        $grey = imagecolorallocate($src, 232, 234, 236);
        $shoe = imagecolorallocate($src, 130, 40, 50);
        imagefill($src, 0, 0, $grey);
        imagefilledrectangle($src, 40, 80, 260, 340, $shoe);

        ob_start();
        imagepng($src);
        $pngBinary = (string) ob_get_clean();
        imagedestroy($src);

        $remoteUrl = 'https://cdn.example.com/epapoutsia-portrait.png';
        Http::fake([
            $remoteUrl => Http::response($pngBinary, 200, ['Content-Type' => 'image/png']),
        ]);

        $proxyUrl = ImageProxyService::url($remoteUrl, 'card');
        $res = $this->get($proxyUrl);
        $res->assertOk();
        $res->assertHeader('Content-Type', 'image/webp');
        $this->assertStringContainsString('immutable', (string) $res->headers->get('Cache-Control'));

        $out = imagecreatefromstring((string) $res->getContent());
        $this->assertNotFalse($out);
        $this->assertSame(480, imagesx($out));
        $this->assertSame(480, imagesy($out));

        // Достроенный левый край совпадает со студийно-серым фоном (нет белой полосы)
        $leftEdge = imagecolorat($out, 8, 240);
        $this->assertLessThanOrEqual(242, ($leftEdge >> 16) & 0xFF);
        $this->assertGreaterThanOrEqual(224, ($leftEdge >> 16) & 0xFF);

        // Товар в центре сохранил исходный цвет и не обрезан
        $center = imagecolorat($out, 240, 240);
        $this->assertGreaterThanOrEqual(115, ($center >> 16) & 0xFF);
        $this->assertLessThanOrEqual(65, $center & 0xFF);

        imagedestroy($out);
        $pathPart = parse_url($proxyUrl, PHP_URL_PATH);
        if (is_string($pathPart) && is_file(public_path($pathPart))) {
            @unlink(public_path($pathPart));
        }
    }

    public function test_keeps_white_background_products_pure_white_with_breathing_margin(): void
    {
        $src = imagecreatetruecolor(600, 600);
        $white = imagecolorallocate($src, 255, 255, 255);
        $mint = imagecolorallocate($src, 150, 220, 200);
        imagefill($src, 0, 0, $white);
        imagefilledrectangle($src, 150, 50, 450, 550, $mint);

        ob_start();
        imagepng($src);
        $pngBinary = (string) ob_get_clean();
        imagedestroy($src);

        $remoteUrl = 'https://cdn.example.com/drjart-white.png';
        Http::fake([
            $remoteUrl => Http::response($pngBinary, 200, ['Content-Type' => 'image/png']),
        ]);

        $proxyUrl = ImageProxyService::url($remoteUrl, 'card');
        $res = $this->get($proxyUrl);
        $res->assertOk();

        $out = imagecreatefromstring((string) $res->getContent());
        $this->assertNotFalse($out);
        $this->assertSame(480, imagesx($out));
        $this->assertSame(480, imagesy($out));

        // Поле по краям остаётся чисто белым #ffffff
        $topEdge = imagecolorat($out, 240, 6);
        $this->assertGreaterThanOrEqual(252, ($topEdge >> 16) & 0xFF);
        $this->assertGreaterThanOrEqual(252, ($topEdge >> 8) & 0xFF);
        $this->assertGreaterThanOrEqual(252, $topEdge & 0xFF);

        imagedestroy($out);
        $pathPart = parse_url($proxyUrl, PHP_URL_PATH);
        if (is_string($pathPart) && is_file(public_path($pathPart))) {
            @unlink(public_path($pathPart));
        }
    }

    public function test_rejects_forged_signature_against_ssrf(): void
    {
        $url = ImageProxyService::url('https://cdn.example.com/item.jpg', 'card');
        $tampered = preg_replace('/s=[a-f0-9]+/', 's=deadbeef00000000', $url);

        $this->get((string) $tampered)->assertForbidden();
    }
}