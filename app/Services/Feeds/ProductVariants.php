<?php

namespace App\Services\Feeds;

use App\Models\FeedProduct;
use App\Services\CurrencyService;
use App\Services\FeedCategoryTiles;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

final class ProductVariants
{
    private const COLUMNS = ['id', 'feed', 'sku', 'colour', 'variant_label', 'price', 'in_stock', 'image_url'];

    public function __construct(private readonly CurrencyService $currency) {}

    /** @return array{colorways: Collection<int, FeedProduct>, variantOptions: list<array<string, mixed>>, variantAxisLabel: string} */
    public function forProduct(FeedProduct $current, ?int $version = null): array
    {
        $siblings = $this->siblings($current, $version ?? app(FeedCategoryTiles::class)->catalogVersion());
        $currentColour = $this->normalizeColourKey($current->colour);
        $currentVariant = mb_strtolower(trim((string) $current->variant_label));
        $byColour = [];
        $byVariant = [];

        // Keep the selected SKU first, then match the other axis, then prefer stock.
        foreach ($siblings as $row) {
            $colour = $this->normalizeColourKey($row['colour'] ?? null);
            $label = trim((string) ($row['variant_label'] ?? ''));
            $variant = mb_strtolower($label);
            $selected = (string) $row['sku'] === (string) $current->sku;
            $baseScore = ($selected ? 10 : 0) + (! empty($row['in_stock']) ? 1 : 0);

            if ($colour !== '') {
                $score = $baseScore + ($currentVariant !== '' && $variant === $currentVariant ? 5 : 0);
                if ($score > ($byColour[$colour]['score'] ?? -1)) {
                    $byColour[$colour] = ['row' => $row, 'score' => $score];
                }
            }

            if ($variant !== '') {
                $sameColour = $currentColour !== '' && $colour === $currentColour;
                $score = $baseScore + ($sameColour ? 5 : 0);
                if ($score > ($byVariant[$variant]['score'] ?? -1)) {
                    $byVariant[$variant] = [
                        'row' => $row, 'label' => $label, 'score' => $score,
                        'same_color' => $sameColour || $currentColour === '', 'selected' => $selected,
                    ];
                }
            }
        }

        $colours = $byColour !== []
            ? array_column($byColour, 'row')
            : array_values(array_filter($siblings, static fn (array $row): bool => empty($row['variant_label'])));

        $options = [];
        foreach ($byVariant as $entry) {
            $row = $entry['row'];
            $options[] = [
                'label' => $entry['label'],
                'colour' => trim((string) ($row['colour'] ?? '')),
                'same_color' => $entry['same_color'],
                'price' => (float) $row['price'],
                'price_formatted' => $this->currency->format((float) $row['price']),
                'in_stock' => (bool) ($row['in_stock'] ?? true),
                'is_active' => $entry['selected'],
                'url' => route('feed-product.show', ['feed' => $row['feed'], 'sku' => $row['sku']]),
            ];
        }
        usort($options, static fn (array $a, array $b): int => FeedVariantGrouper::compareVariantLabels($a['label'], $b['label']));

        return [
            'colorways' => FeedProduct::hydrate($colours),
            'variantOptions' => $options,
            'variantAxisLabel' => FeedVariantGrouper::detectAxisLabel(array_column($byVariant, 'label')),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function siblings(FeedProduct $product, int $version): array
    {
        if (! $product->model_code) {
            return [$product->only(self::COLUMNS)];
        }

        return Cache::remember(
            "product:variants:v5:{$version}:{$product->feed}:{$product->model_code}",
            now()->addHours(4),
            fn () => FeedProduct::query()
                ->where('feed', $product->feed)
                ->where('model_code', $product->model_code)
                ->where('is_active', true)
                ->orderBy('price')
                ->orderBy('colour')
                ->get(self::COLUMNS)
                ->toArray()
        );
    }

    private function normalizeColourKey(?string $colour): string
    {
        $clean = mb_strtolower(trim((string) ($colour ?? '')));
        if ($clean === '') {
            return '';
        }

        $clean = preg_replace('/\bgrey\b/u', 'gray', $clean) ?? $clean;
        $clean = preg_replace('/\s+/u', ' ', $clean) ?? $clean;

        return trim($clean);
    }
}
