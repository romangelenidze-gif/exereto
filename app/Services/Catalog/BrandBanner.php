<?php

namespace App\Services\Catalog;

final class BrandBanner
{
    /** @return array<int, string> Public paths keyed by image width. */
    public static function variants(string $source): array
    {
        $version = substr(hash_file('sha256', $source), 0, 12);
        $name = pathinfo($source, PATHINFO_FILENAME);
        $paths = [];
        foreach ([140, 280, 420] as $width) {
            $paths[$width] = "images/brands/resized/{$name}-{$version}-{$width}.webp";
        }

        return $paths;
    }

    public static function srcset(string $source): string
    {
        $images = [];
        foreach (self::variants($source) as $width => $path) {
            if (is_file(public_path($path))) {
                $images[] = asset($path).' '.$width.'w';
            }
        }

        return implode(', ', $images);
    }
}
