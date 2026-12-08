<?php

namespace Tests\Feature;

use App\Services\ImageProxyService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ImageProxyTest extends TestCase
{
    public function test_extends_portrait_studio_backdrop_to_480x480_with_safe_bottom_floor(): void
    {
        // Портретное фото 300x400 (как epapoutsia/hionidis): студийно-серый фон + яркий товар в нижней части
        $src = imagecreatetruecolor(300, 400);
        $grey = imagecolorallocate($src, 232, 234, 236);
        $shoe = imagecolorallocate($src, 150, 40, 50);
        imagefill($src, 0, 0, $grey);
        imagefilledrectangle($src, 40, 180, 260, 360, $shoe);

        ob_start();
        imagepng($src);
        $pngBinary = (string) ob_get_clean();
        imagedestroy($src);

        $remoteUrl = 'https://cdn.example.com/epapoutsia-low-object.png';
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

        // Левый достроенный край совпадает со студийным серым фоном
        $leftEdge = imagecolorat($out, 8, 240);
        $this->assertGreaterThanOrEqual(222, ($leftEdge >> 16) & 0xFF);
        $this->assertLessThanOrEqual(244, ($leftEdge >> 16) & 0xFF);

        // Объект в нижней части сохранил цвет и не обрезан
        $objRgb = imagecolorat($out, 240, 340);
        $this->assertGreaterThanOrEqual(130, ($objRgb >> 16) & 0xFF);
        $this->assertLessThanOrEqual(70, $objRgb & 0xFF);

        imagedestroy($out);
        $pathPart = parse_url($proxyUrl, PHP_URL_PATH);
        if (is_string($pathPart) && is_file(public_path($pathPart))) {
            @unlink(public_path($pathPart));
        }
    }

    public function test_keeps_white_background_products_pure_white_apple_style(): void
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

        $remoteUrl = 'https://cdn.example.com/drjart-white-v4.png';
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