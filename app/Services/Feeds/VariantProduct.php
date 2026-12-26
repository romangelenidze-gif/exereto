<?php

namespace App\Services\Feeds;

/** Keep only the fields needed after parsing, without retaining full product names or SQL rows. */
final class VariantProduct
{
    public readonly int $id;

    public readonly string $sku;

    public readonly float $price;

    public readonly bool $inStock;

    private readonly ?string $oldModel;

    private readonly ?string $oldFamily;

    public ?string $family = null;

    private readonly ?string $oldColour;

    private readonly ?string $oldLabel;

    private readonly ?float $oldMinimum;

    private readonly int $oldCount;

    private readonly bool $oldRange;

    public ?string $model;

    public readonly ?string $colour;

    public ?string $label;

    public ?string $signature = null;

    /** @param array{base_key:string,extracted_colour:?string,variant_label:?string} $parsed */
    public function __construct(string $feed, object $row, array $parsed, ?string $measure = null)
    {
        $this->id = (int) $row->id;
        $this->sku = (string) $row->sku;
        $this->price = (float) $row->price;
        $this->inStock = (bool) $row->in_stock;
        $this->oldModel = $row->model_code;
        $this->oldFamily = $row->color_family ?? null;
        $this->oldColour = $row->colour;
        $this->oldLabel = $row->variant_label;
        $this->oldMinimum = $row->group_min_price === null ? null : round((float) $row->group_min_price, 2);
        $this->oldCount = (int) ($row->variants_count ?? 1);
        $this->oldRange = (bool) $row->has_price_range;

        $model = trim((string) $this->oldModel);
        $this->model = $model === '' ? null : $model;
        $colour = trim((string) $this->oldColour);
        $colour = $colour === '' ? $parsed['extracted_colour'] : $colour;
        $this->colour = $colour === null ? null : mb_substr($colour, 0, 255);
        $label = $parsed['variant_label'] ?? $measure;
        $this->label = $label === null ? null : mb_substr($label, 0, 120);

        // A size supplied separately by the feed must not create a new model group.
        if (($parsed['variant_label'] !== null || $parsed['extracted_colour'] !== null) && mb_strlen($parsed['base_key']) >= 4) {
            $this->signature = implode('|', [
                $feed, mb_strtolower(trim((string) $row->brand)), $row->category_id ?? 0,
                $row->gender ?? 'unisex', $parsed['base_key'],
            ]);
        }
    }

    public function preserveMeasure(?string $measure): bool
    {
        if ($this->label !== null || $measure === null || $measure !== $this->oldLabel) {
            return false;
        }
        $this->label = $measure;

        return true;
    }

    public function nativeModel(): ?string
    {
        return str_starts_with((string) $this->model, FeedVariantGrouper::GENERATED_PREFIX) ? null : $this->model;
    }

    public function groupKey(): string
    {
        return $this->family !== null ? 'cf:'.$this->family : ($this->model ?? $this->sku);
    }

    public function extractedColour(): bool
    {
        return trim((string) $this->oldColour) === '' && $this->colour !== null;
    }

    public function searchChanged(): bool
    {
        return $this->family !== $this->oldFamily || $this->model !== $this->oldModel || $this->colour !== $this->oldColour || $this->label !== $this->oldLabel;
    }

    /** @return list<string> A single row can change several fields. */
    public function changeFields(array $update): array
    {
        $fields = [];
        foreach ([
            'model_code' => $this->oldModel,
            'color_family' => $this->oldFamily,
            'colour' => $this->oldColour,
            'variant_label' => $this->oldLabel,
            'group_min_price' => $this->oldMinimum,
            'variants_count' => $this->oldCount,
            'has_price_range' => (int) $this->oldRange,
        ] as $column => $previous) {
            if ($update[$column] === $previous) {
                continue;
            }
            $fields[] = $column !== 'variant_label' ? $column : match (true) {
                $this->label === null => 'label_removed',
                $this->oldLabel === null => 'label_added',
                default => 'label_replaced',
            };
        }

        return $fields;
    }

    /** @return array<string, mixed>|null */
    public function changes(VariantPriceRange $range): ?array
    {
        if (! $this->searchChanged() && $this->oldMinimum === $range->minimum()
            && $this->oldCount === $range->count() && $this->oldRange === $range->hasRange()) {
            return null;
        }

        return [
            'id' => $this->id, 'model_code' => $this->model, 'color_family' => $this->family, 'colour' => $this->colour,
            'variant_label' => $this->label, 'group_min_price' => $range->minimum(),
            'variants_count' => $range->count(), 'has_price_range' => (int) $range->hasRange(),
        ];
    }
}
