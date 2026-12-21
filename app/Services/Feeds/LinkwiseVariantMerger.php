<?php

namespace App\Services\Feeds;

/** One instance per import. Variants can arrive after a batch has been written. */
final class LinkwiseVariantMerger
{
    /** @var array<string, string> */
    private array $canonicalSkus = [];

    /** @var array<string|int, LinkwiseVariantState> */
    private array $products = [];

    public function __construct(
        private readonly string $feedKey,
        private readonly FeedImportGatekeeper $gatekeeper,
    ) {}

    public function count(): int
    {
        return count($this->products);
    }

    public function merge(array $row, string $rawSku): array
    {
        $key = self::buildLinkwiseDedupeKey($row);
        if ($key !== null) {
            $row['sku'] = $this->canonicalSkus[$key] ??= (string) $row['sku'];
        }

        $sku = $row['sku'];
        if (! isset($this->products[$sku])) {
            $this->products[$sku] = new LinkwiseVariantState($row, $rawSku);

            return $row;
        }

        $row = $this->products[$sku]->merge($row, $rawSku);
        $row['priority_score'] = $this->gatekeeper->calculatePriority(
            $this->feedKey, $row['brand'] ?? null, (int) $row['discount_percent']
        );

        return $row;
    }

    /**
     * Universal per-feed visual dedupe key for Linkwise products.
     *
     * @param  array<string, mixed>  $mapped
     */
    public static function buildLinkwiseDedupeKey(array $mapped): ?string
    {
        $image = trim((string) ($mapped['image_url'] ?? ''));
        $name = mb_strtolower(trim((string) ($mapped['name'] ?? '')));
        if ($image === '' || $name === '') {
            return null;
        }

        $brand = mb_strtolower(trim((string) ($mapped['brand'] ?? '')));
        $colour = mb_strtolower(trim((string) ($mapped['colour'] ?? '')));
        $seed = $brand.'|'.$name.'|'.$colour.'|'.$image;

        if (($mapped['sizes'] ?? null) === null && ! empty($mapped['ean'])) {
            $seed .= '|ean:'.$mapped['ean'];
        }

        return md5($seed);
    }
}
