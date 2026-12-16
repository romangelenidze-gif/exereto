<?php

namespace App\Services\Feeds;

/** Keep only the fields needed by later variants of this SKU. */
final class LinkwiseVariantState
{
    private ?string $sizes;

    private int $inStock;

    private float $price;

    private ?float $oldPrice;

    private int $discount;

    private string $deepLink;

    private ?string $merchantUrl;

    private ?string $gender;

    private ?string $model;

    private ?string $ean;

    private ?string $image;

    private ?string $gallery;

    private int $imageCount;

    public function __construct(array $row)
    {
        $this->sizes = $row['sizes'];
        $this->gender = $row['gender'];
        $this->model = $row['model_code'];
        $this->ean = $row['ean'];
        $this->useOffer($row);
        $this->useGallery($row, self::imageCount($row));
    }

    public function merge(array $row): array
    {
        $stock = (int) $row['in_stock'];
        if ($stock > $this->inStock || ($stock === $this->inStock && $row['price'] < $this->price)) {
            $this->useOffer($row);
        }

        $count = self::imageCount($row);
        if ($count > $this->imageCount) {
            $this->useGallery($row, $count);
        }

        $this->ean ??= $row['ean'];
        $this->gender = self::mergeGender($this->gender, $row['gender']);
        if ($this->model === null && ! empty($row['model_code'])) {
            $this->model = $row['model_code'];
        }

        $this->sizes = $this->mergeSizes($row['sizes']);

        return array_replace($row, [
            'sizes' => $this->sizes,
            'in_stock' => $this->inStock,
            'price' => $this->price,
            'old_price' => $this->oldPrice,
            'discount_percent' => $this->discount,
            'deep_link' => $this->deepLink,
            'merchant_url' => $this->merchantUrl,
            'gender' => $this->gender,
            'model_code' => $this->model,
            'ean' => $this->ean,
            'image_url' => $this->image,
            'image_urls' => $this->gallery,
        ]);
    }

    private function useOffer(array $row): void
    {
        $this->inStock = (int) $row['in_stock'];
        $this->price = (float) $row['price'];
        $this->oldPrice = $row['old_price'];
        $this->discount = (int) $row['discount_percent'];
        $this->deepLink = $row['deep_link'];
        $this->merchantUrl = $row['merchant_url'];
    }

    private function useGallery(array $row, int $count): void
    {
        $this->image = $row['image_url'];
        $this->gallery = $row['image_urls'];
        $this->imageCount = $count;
    }

    private static function imageCount(array $row): int
    {
        return count(json_decode($row['image_urls'] ?? '[]', true, flags: JSON_THROW_ON_ERROR));
    }

    // Decode sizes only when another variant arrives, keeping the compact JSON between batches.
    private function mergeSizes(?string $incoming): ?string
    {
        if ($this->sizes === null && $incoming === null) {
            return null;
        }

        $sizes = [];
        foreach (json_decode($this->sizes ?? '[]', true, flags: JSON_THROW_ON_ERROR) as $entry) {
            $key = mb_strtolower(trim($entry['size']));
            if ($key !== '') {
                $sizes[$key] = $entry;
            }
        }
        foreach (json_decode($incoming ?? '[]', true, flags: JSON_THROW_ON_ERROR) as $entry) {
            $key = mb_strtolower(trim($entry['size']));
            if ($key !== '' && (! isset($sizes[$key]) || (empty($sizes[$key]['ean']) && ! empty($entry['ean'])))) {
                $sizes[$key] = $entry;
            }
        }

        return $sizes === [] ? null : json_encode(FeedRowNormalizer::sortSizes(array_values($sizes)), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    public static function mergeGender(?string $current, ?string $incoming): ?string
    {
        $a = $current !== null ? strtolower(trim($current)) : null;
        $b = $incoming !== null ? strtolower(trim($incoming)) : null;

        if ($a === null || $a === '') {
            return $b !== '' ? $b : null;
        }
        if ($b === null || $b === '' || $a === $b) {
            return $a;
        }

        $adult = ['men', 'women', 'unisex'];
        if (in_array($a, $adult, true) && in_array($b, $adult, true)) {
            return 'unisex';
        }

        return $a;
    }
}
