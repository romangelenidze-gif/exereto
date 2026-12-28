<?php

namespace App\Services\Feeds;

use App\Models\FeedProduct;
use App\Services\CurrencyService;
use App\Services\FeedCategoryTiles;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

final class ProductVariants
{
    private const COLUMNS = ['id', 'feed', 'sku', 'brand', 'model_code', 'colour', 'variant_label', 'price', 'in_stock', 'image_url'];

    public function __construct(private readonly CurrencyService $currency) {}

    /** @param array<int,array<string,mixed>> $cards */
    public function withColorways(array $cards): array
    {
        $models = [];
        foreach ($cards as $index => $card) {
            $cards[$index]['colorways'] = [];
            $cards[$index]['colorways_count'] = 1;
            $column = empty($card['color_family']) ? 'model_code' : 'color_family';
            if (trim((string) ($card[$column] ?? '')) !== '' && ! empty($card['feed']) && ! empty($card['raw_colour'])) {
                $models[$card['feed']][$column][] = $card[$column];
            }
        }
        if (! $models) {
            return $cards;
        }

        // Separate index ranges per feed and key. Mixing both keys with OR can scan the entire feed.
        $query = null;
        foreach ($models as $feed => $fields) {
            foreach ($fields as $column => $codes) {
                $branch = FeedProduct::query()->visible()->where('in_stock', true)->whereNotNull('colour')
                    ->where('feed', $feed)->whereIn($column, array_unique($codes))
                    ->select(['id', 'feed', 'sku', 'brand', 'model_code', 'color_family', 'colour', 'variant_label', 'price', 'in_stock']);
                if ($column === 'model_code') {
                    $branch->where(fn (Builder $group) => $group->whereNull('color_family')->orWhereIn('color_family', ['', '0']));
                }
                $query = $query === null ? $branch->toBase() : $query->unionAll($branch->toBase());
            }
        }

        $groups = [];
        $rows = $query->orderBy('price')->orderBy('colour')->orderBy('id')->get();
        foreach ($rows as $row) {
            $column = $row->color_family ? 'color_family' : 'model_code';
            $groups[$row->feed][$column][$row->$column][] = (array) $row;
        }
        foreach ($cards as $index => $card) {
            $column = empty($card['color_family']) ? 'model_code' : 'color_family';
            $siblings = $groups[$card['feed'] ?? ''][$column][$card[$column] ?? ''] ?? [];
            if ($siblings && ! empty($card['raw_colour'])) {
                $colours = $this->colourRows($siblings, $card['sku'], $card['brand'] ?? '', $card['variant_label'] ?? '');
                $cards[$index]['colorways'] = $this->colorOptions($colours, $card['sku']);
                $cards[$index]['colorways_count'] = max(1, count($cards[$index]['colorways']));
            }
        }

        return $cards;
    }

    /** @return list<array<string,mixed>> */
    private function colourRows(array $siblings, string $sku, string $brand, string $configuration): array
    {
        $byColour = [];
        foreach ($siblings as $row) {
            $colour = $this->normalizeColourKey($row['colour'] ?? null);
            $selected = (string) $row['sku'] === $sku;
            if ($colour === '' || (! $selected && empty($row['in_stock']))
                || mb_strtolower(trim((string) ($row['brand'] ?? ''))) !== mb_strtolower(trim($brand))) {
                continue;
            }
            $score = $selected ? 2 : (int) (mb_strtolower(trim((string) ($row['variant_label'] ?? ''))) === mb_strtolower(trim($configuration)));
            if ($score > ($byColour[$colour]['score'] ?? -1)) {
                $byColour[$colour] = ['row' => $row, 'score' => $score];
            }
        }

        return array_column($byColour, 'row');
    }

    /** @return list<array{feed:string,sku:string,colour:string,active:bool}> */
    private function colorOptions(array $rows, string $sku): array
    {
        if (count($rows) < 2 || ! in_array($sku, array_column($rows, 'sku'), true)) {
            return [];
        }

        return array_map(static fn (array $row): array => [
            'feed' => $row['feed'], 'sku' => $row['sku'], 'colour' => $row['colour'],
            'active' => $row['sku'] === $sku,
        ], $rows);
    }

    /** @return array{colorOptions: list<array<string,mixed>>, colorways: Collection<int, FeedProduct>, variantOptions: list<array<string, mixed>>, variantAxisLabel: string} */
    public function forProduct(FeedProduct $current, ?int $version = null): array
    {
        $siblings = $this->siblings($current, $version ?? app(FeedCategoryTiles::class)->catalogVersion());
        $currentColour = $this->normalizeColourKey($current->colour);
        $currentVariant = mb_strtolower(trim((string) $current->variant_label));
        $byVariant = [];

        // Keep the selected SKU first, then match the other axis, then prefer stock.
        foreach ($siblings as $row) {
            $colour = $this->normalizeColourKey($row['colour'] ?? null);
            $label = trim((string) ($row['variant_label'] ?? ''));
            $variant = mb_strtolower($label);
            $selected = (string) $row['sku'] === (string) $current->sku;
            $baseScore = ($selected ? 10 : 0) + (! empty($row['in_stock']) ? 1 : 0);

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

        $colours = $this->colourRows($siblings, $current->sku, (string) $current->brand, (string) $current->variant_label);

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
            'colorOptions' => $this->colorOptions($colours, $current->sku),
            'colorways' => FeedProduct::hydrate($colours),
            'variantOptions' => $options,
            'variantAxisLabel' => FeedVariantGrouper::detectAxisLabel(array_column($byVariant, 'label')),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function siblings(FeedProduct $product, int $version): array
    {
        $column = $product->color_family ? 'color_family' : 'model_code';
        $key = $product->$column;
        if (trim((string) $key) === '') {
            return [$product->only(self::COLUMNS)];
        }

        return Cache::remember(
            "product:variants:v8:{$version}:{$product->feed}:{$column}:{$key}",
            now()->addHours(4),
            fn () => FeedProduct::query()
                ->where('feed', $product->feed)
                ->where($column, $key)
                ->visible()
                ->orderBy('price')
                ->orderBy('colour')
                ->orderBy('id')
                ->get([...self::COLUMNS, 'offer_min_price'])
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

        return preg_replace('~\s*[/,|]+\s*~u', '/', $clean);
    }
}
