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
            if (trim((string) ($card['model_code'] ?? '')) !== '' && ! empty($card['feed']) && ! empty($card['raw_colour'])) {
                $models[$card['feed']][] = $card['model_code'];
            }
        }
        if (! $models) {
            return $cards;
        }

        $groups = [];
        $rows = FeedProduct::query()->visible()->where('in_stock', true)->whereNotNull('colour')
            ->where(function (Builder $query) use ($models): void {
                foreach ($models as $feed => $codes) {
                    $query->orWhere(fn (Builder $group): Builder => $group->where('feed', $feed)->whereIn('model_code', array_unique($codes)));
                }
            })->orderBy('price')->orderBy('colour')->orderBy('id')->get(self::COLUMNS);
        foreach ($rows as $row) {
            $groups[$row->feed][$row->model_code][] = $row->toArray();
        }
        foreach ($cards as $index => $card) {
            $siblings = $groups[$card['feed'] ?? ''][$card['model_code'] ?? ''] ?? [];
            if ($siblings && ! empty($card['raw_colour'])) {
                $colours = $this->colourRows($siblings, $card['sku'], $card['brand'] ?? '', $card['variant_label'] ?? '');
                $cards[$index]['colorways'] = $this->alternatives($colours, $card['sku'], $card['raw_colour']);
                $cards[$index]['colorways_count'] += count($cards[$index]['colorways']);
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

    /** @return list<array{feed:string,sku:string,colour:string,image_url:?string}> */
    private function alternatives(array $rows, string $sku, ?string $current): array
    {
        $key = $this->normalizeColourKey($current);
        $alternatives = [];
        foreach ($rows as $row) {
            if ($key !== '' && $row['sku'] !== $sku && $this->normalizeColourKey($row['colour']) !== $key) {
                $alternatives[] = array_intersect_key($row, array_flip(['feed', 'sku', 'colour', 'image_url']));
            }
        }

        return $alternatives;
    }

    /** @return array{alternativeColors: list<array<string,mixed>>, colorways: Collection<int, FeedProduct>, variantOptions: list<array<string, mixed>>, variantAxisLabel: string} */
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
            'alternativeColors' => $this->alternatives($colours, $current->sku, $current->colour),
            'colorways' => FeedProduct::hydrate($colours),
            'variantOptions' => $options,
            'variantAxisLabel' => FeedVariantGrouper::detectAxisLabel(array_column($byVariant, 'label')),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function siblings(FeedProduct $product, int $version): array
    {
        if (trim((string) $product->model_code) === '') {
            return [$product->only(self::COLUMNS)];
        }

        return Cache::remember(
            "product:variants:v6:{$version}:{$product->feed}:{$product->model_code}",
            now()->addHours(4),
            fn () => FeedProduct::query()
                ->where('feed', $product->feed)
                ->where('model_code', $product->model_code)
                ->visible()
                ->orderBy('price')
                ->orderBy('colour')
                ->orderBy('id')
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

        return preg_replace('~\s*[/,|]+\s*~u', '/', $clean);
    }
}
