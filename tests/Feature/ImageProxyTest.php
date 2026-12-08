<?php

namespace Tests\Feature;

use App\Services\ImageProxyService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ImageProxyTest extends TestCase
{
    public function test_dissolves_only_exterior_studio_grey_without_touching_cream_or_interior(): void
    {
        // Синтетическое фото 200x200:
        // - внешний студийно-серый фон rgb(236, 238, 240)
        // - кремовый товар по центру rgb(245, 242, 222) (как худи Comme des Garcons)
        // - внутренний серый элемент внутри товара rgb(236, 238, 240) — не должен затрагиваться
        $src = imagecreatetruecolor(200, 200);
        $grey = imagecolorallocate($src, 236, 238, 240);
        $cream = imagecolorallocate($src, 245, 242, 222);
        imagefill($src, 0, 0, $grey);
        imagefilledrectangle($src, 45, 45, 155, 155, $cream);
        imagefilledrectangle($src, 80, 80, 120, 120, $grey);

        ob_start();
        imagepng($src);
        $pngBinary = (string) ob_get_clean();
        imagedestroy($src);

        $remoteUrl = 'https://cdn.example.com/hionidis-cream-hoodie.png';
        Http::fake([
            $remoteUrl => Http::response($pngBinary, 200, ['Content-Type' => 'image/png']),
        ]);

        $proxyUrl = ImageProxyService::url($remoteUrl, 'card');
        $this->assertStringStartsWith('/img-cache/card/', $proxyUrl);

        $res = $this->get($proxyUrl);
        $res->assertOk();
        $res->assertHeader('Content-Type', 'image/webp');
        $this->assertStringContainsString('immutable', (string) $res->headers->get('Cache-Control'));

        $out = imagecreatefromstring((string) $res->getContent());
        $this->assertNotFalse($out);

        // 1. Угловой внешний фон стал чисто белым (#ffffff)
        $cornerRgb = imagecolorat($out, 3, 3);
        $this->assertGreaterThanOrEqual(252, ($cornerRgb >> 16) & 0xFF);
        $this->assertGreaterThanOrEqual(252, ($cornerRgb >> 8) & 0xFF);
        $this->assertGreaterThanOrEqual(252, $cornerRgb & 0xFF);

        // 2. Кремовая ткань товара сохранила оттенок (R значительно выше B, не превратилась в белый)
        $creamRgb = imagecolorat($out, 60, 60);
        $cR = ($creamRgb >> 16) & 0xFF;
        $cB = $creamRgb & 0xFF;
        $this->assertGreaterThanOrEqual(15, $cR - $cB);

        // 3. Внутренний серый фрагмент внутри контура товара не был залит
        $innerRgb = imagecolorat($out, 100, 100);
        $this->assertLessThanOrEqual(246, ($innerRgb >> 16) & 0xFF);

        imagedestroy($out);

        // Удаляем тестовый файл кэша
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