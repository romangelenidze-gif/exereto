<?php

namespace Tests\Feature;

use App\Services\ImageProxyService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ImageProxyTest extends TestCase
{
    public function test_resizes_to_webp_with_immutable_cache_and_preserves_original_colors(): void
    {
        $src = imagecreatetruecolor(800, 800);
        $grey = imagecolorallocate($src, 236, 238, 240);
        $cream = imagecolorallocate($src, 245, 242, 222);
        imagefill($src, 0, 0, $grey);
        imagefilledrectangle($src, 200, 200, 600, 600, $cream);

        ob_start();
        imagepng($src);
        $pngBinary = (string) ob_get_clean();
        imagedestroy($src);

        $remoteUrl = 'https://cdn.example.com/studio-hoodie.png';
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

        // Фон и кремовый цвет сохранены без искажений и артефактов
        $cornerRgb = imagecolorat($out, 5, 5);
        $this->assertLessThanOrEqual(244, ($cornerRgb >> 16) & 0xFF);
        $this->assertGreaterThanOrEqual(230, ($cornerRgb >> 16) & 0xFF);

        $creamRgb = imagecolorat($out, 240, 240);
        $this->assertGreaterThanOrEqual(15, (($creamRgb >> 16) & 0xFF) - ($creamRgb & 0xFF));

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