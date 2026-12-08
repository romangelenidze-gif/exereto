<?php

namespace Tests\Feature;

use App\Services\ImageProxyService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ImageProxyTest extends TestCase
{
    public function test_builds_fullbleed_480x680_webp_for_square_studio_product_extending_backdrop_down(): void
    {
        // Квадратный студийный кадр (Adidas): серый фон + яркий кроссовок по центру
        $src = imagecreatetruecolor(600, 600);
        $grey = imagecolorallocate($src, 232, 234, 236);
        $shoe = imagecolorallocate($src, 180, 45, 45);
        imagefill($src, 0, 0, $grey);
        imagefilledrectangle($src, 100, 180, 500, 420, $shoe);

        ob_start();
        imagepng($src);
        $pngBinary = (string) ob_get_clean();
        imagedestroy($src);

        $remoteUrl = 'https://cdn.example.com/adidas-square.png';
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
        $this->assertSame(680, imagesy($out));

        // В верхней зоне сам кроссовок сохранил цвет и не обрезан
        $shoeRgb = imagecolorat($out, 240, 240);
        $this->assertGreaterThanOrEqual(160, ($shoeRgb >> 16) & 0xFF);
        $this->assertLessThanOrEqual(65, $shoeRgb & 0xFF);

        // В нижней зоне (под матовым стеклом) студийный серый бесшовно продолжен до низа
        $bottomRgb = imagecolorat($out, 240, 660);
        $this->assertGreaterThanOrEqual(222, ($bottomRgb >> 16) & 0xFF);
        $this->assertLessThanOrEqual(244, ($bottomRgb >> 16) & 0xFF);

        imagedestroy($out);
        $pathPart = parse_url($proxyUrl, PHP_URL_PATH);
        if (is_string($pathPart) && is_file(public_path($pathPart))) {
            @unlink(public_path($pathPart));
        }
    }

    public function test_keeps_white_background_products_pure_white_above_text_zone(): void
    {
        $src = imagecreatetruecolor(600, 600);
        $white = imagecolorallocate($src, 255, 255, 255);
        $mint = imagecolorallocate($src, 140, 215, 195);
        imagefill($src, 0, 0, $white);
        imagefilledrectangle($src, 160, 60, 440, 540, $mint);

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
        $this->assertSame(680, imagesy($out));

        // Нижняя область под стеклом остаётся чисто белой
        $bottomEdge = imagecolorat($out, 240, 650);
        $this->assertGreaterThanOrEqual(252, ($bottomEdge >> 16) & 0xFF);
        $this->assertGreaterThanOrEqual(252, ($bottomEdge >> 8) & 0xFF);
        $this->assertGreaterThanOrEqual(252, $bottomEdge & 0xFF);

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