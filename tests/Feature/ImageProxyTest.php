<?php

namespace Tests\Feature;

use App\Services\ImageProxyService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ImageProxyTest extends TestCase
{
    public function test_extracts_studio_grey_backdrop_sidecar_for_monolithic_card_fill(): void
    {
        $src = imagecreatetruecolor(300, 400);
        $grey = imagecolorallocate($src, 228, 230, 233);
        $pants = imagecolorallocate($src, 25, 28, 36);
        imagefill($src, 0, 0, $grey);
        // Модель в тёмных брюках по центру до самого низа — алгоритм должен взять цвет студийных полей, а не брюк
        imagefilledrectangle($src, 95, 60, 205, 399, $pants);

        ob_start();
        imagepng($src);
        $pngBinary = (string) ob_get_clean();
        imagedestroy($src);

        $remoteUrl = 'https://cdn.example.com/studio-model-pants.png';
        Http::fake([
            $remoteUrl => Http::response($pngBinary, 200, ['Content-Type' => 'image/png']),
        ]);

        $proxyUrl = ImageProxyService::url($remoteUrl, 'card');
        $res = $this->get($proxyUrl);
        $res->assertOk();
        $res->assertHeader('Content-Type', 'image/webp');

        $meta = ImageProxyService::cardBackdrop($proxyUrl);
        $this->assertNotNull($meta['bg']);
        $this->assertFalse($meta['dark']);
        // Цвет должен быть светло-серым (R > 215), а не тёмным от брюк
        $this->assertGreaterThan(215, hexdec(substr((string) $meta['bg'], 1, 2)));

        $this->cleanupCachedFiles($proxyUrl);
    }

    public function test_snaps_white_background_to_pure_white_hex_and_detects_dark_backdrop(): void
    {
        // 1. White photo -> #ffffff
        $whiteImg = imagecreatetruecolor(400, 400);
        $wCol = imagecolorallocate($whiteImg, 253, 253, 253);
        $item = imagecolorallocate($whiteImg, 120, 200, 180);
        imagefill($whiteImg, 0, 0, $wCol);
        imagefilledrectangle($whiteImg, 120, 60, 280, 340, $item);
        ob_start();
        imagepng($whiteImg);
        $whiteBin = (string) ob_get_clean();
        imagedestroy($whiteImg);

        $whiteUrl = 'https://cdn.example.com/apple-white-v5.png';
        Http::fake([$whiteUrl => Http::response($whiteBin, 200, ['Content-Type' => 'image/png'])]);
        $whiteProxy = ImageProxyService::url($whiteUrl, 'card');
        $this->get($whiteProxy)->assertOk();

        $whiteMeta = ImageProxyService::cardBackdrop($whiteProxy);
        $this->assertSame('#ffffff', $whiteMeta['bg']);
        $this->assertFalse($whiteMeta['dark']);
        $this->cleanupCachedFiles($whiteProxy);

        // 2. Dark studio photo -> dark = true
        $darkImg = imagecreatetruecolor(400, 400);
        $dCol = imagecolorallocate($darkImg, 24, 28, 36);
        $bright = imagecolorallocate($darkImg, 220, 200, 120);
        imagefill($darkImg, 0, 0, $dCol);
        imagefilledrectangle($darkImg, 110, 80, 290, 280, $bright);
        ob_start();
        imagepng($darkImg);
        $darkBin = (string) ob_get_clean();
        imagedestroy($darkImg);

        $darkUrl = 'https://cdn.example.com/dark-studio-v5.png';
        Http::fake([$darkUrl => Http::response($darkBin, 200, ['Content-Type' => 'image/png'])]);
        $darkProxy = ImageProxyService::url($darkUrl, 'card');
        $this->get($darkProxy)->assertOk();

        $darkMeta = ImageProxyService::cardBackdrop($darkProxy);
        $this->assertNotNull($darkMeta['bg']);
        $this->assertTrue($darkMeta['dark']);
        $this->cleanupCachedFiles($darkProxy);
    }

    public function test_rejects_forged_signature_against_ssrf(): void
    {
        $url = ImageProxyService::url('https://cdn.example.com/item.jpg', 'card');
        $tampered = preg_replace('/s=[a-f0-9]+/', 's=deadbeef00000000', $url);

        $this->get((string) $tampered)->assertForbidden();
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