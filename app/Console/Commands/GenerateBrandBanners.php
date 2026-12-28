<?php

namespace App\Console\Commands;

use App\Services\Catalog\BrandBanner;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

#[Signature('brands:resize')]
#[Description('Generate responsive WebP images for the brand carousel')]
class GenerateBrandBanners extends Command
{
    public function handle(): int
    {
        $generated = 0;
        File::ensureDirectoryExists(public_path('images/brands/resized'));
        foreach (File::glob(public_path('images/brands/*.webp')) as $source) {
            $image = null;
            foreach (BrandBanner::variants($source) as $width => $path) {
                $destination = public_path($path);
                $height = intdiv($width * 3, 2);
                if (is_file($destination) && array_slice(getimagesize($destination) ?: [], 0, 2) === [$width, $height]) {
                    continue;
                }

                $image ??= imagecreatefromwebp($source);
                if (! $image || imagesx($image) * 3 !== imagesy($image) * 2 || imagesx($image) < $width) {
                    $this->error("Expected a 2:3 WebP at least {$width}px wide: {$source}");

                    return self::FAILURE;
                }

                $thumbnail = imagecreatetruecolor($width, $height);
                imagealphablending($thumbnail, false);
                imagesavealpha($thumbnail, true);
                imagecopyresampled($thumbnail, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));
                ob_start();
                $ok = imagewebp($thumbnail, null, 85);
                $bytes = ob_get_clean();
                if (! $ok || ! $bytes) {
                    $this->error("Cannot encode {$path}");

                    return self::FAILURE;
                }

                File::replace($destination, $bytes, 0644);
                $generated++;
            }
        }

        $this->info("Generated {$generated} brand banners.");

        return self::SUCCESS;
    }
}
