<?php

namespace App\Services\Catalog;

use App\Services\CurrencyService;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

final readonly class CatalogFilters
{
    private function __construct(
        public array $display,
        public array $filters,
        public int $page,
        public int $perPage,
    ) {}

    public static function searchQuery(Request $request): string
    {
        $query = $request->input('q');

        return is_string($query) ? mb_substr(trim($query), 0, 200) : '';
    }

    public static function fromRequest(Request $request, CurrencyService $currency, bool $category = false): self
    {
        $sort = $request->input('sort');
        $display = [
            'min_price' => self::price($request->input('min_price')),
            'max_price' => self::price($request->input('max_price')),
            'brands' => self::values($request->input('brands')),
            'stores' => self::values($request->input('stores')),
            'genders' => self::values($request->input('genders')),
            'size' => self::text($request->input('size')),
            'color' => self::text($request->input('color')),
            'tags' => array_values(array_unique(self::values($request->input('tags')))),
            'discount' => $request->boolean('discount'),
            'sort' => in_array($sort, ['price_asc', 'price_desc', 'discount_desc'], true) ? $sort : 'relevance',
        ];

        if ($category) {
            $display['sub'] = is_numeric($request->input('sub')) ? $request->integer('sub') : null;
        }

        // Keep the selected currency in the form. Both search engines store prices in EUR.
        $filters = $display;
        foreach (['min_price', 'max_price'] as $field) {
            if ($display[$field] !== null) {
                $filters[$field] = $currency->toEur($display[$field]);
            }
        }

        return new self($display, $filters, max(1, $request->integer('page')), max(1, (int) config('feeds.search_limit', 24)));
    }

    /** @param non-empty-list<string> $names */
    public function forBrand(array $names): self
    {
        return new self([...$this->display, 'brands' => []], [...$this->filters, 'brands' => $names], $this->page, $this->perPage);
    }

    public function forGender(string $gender): self
    {
        return new self([...$this->display, 'genders' => []], [...$this->filters, 'genders' => [$gender]], $this->page, $this->perPage);
    }

    public function tileQuery(): array
    {
        $query = Arr::except($this->display, ['sub']);
        $query['genders'] = $this->filters['genders'];
        if ($query['sort'] === 'relevance') {
            unset($query['sort']);
        }

        return array_filter($query, static fn (mixed $value): bool => ! in_array($value, [null, false, '', []], true));
    }

    public function hasConstraints(): bool
    {
        foreach (Arr::except($this->filters, ['sort']) as $value) {
            if (! in_array($value, [null, false, '', []], true)) {
                return true;
            }
        }

        return false;
    }

    private static function price(mixed $value): ?float
    {
        return is_numeric($value) && is_finite((float) $value) ? (float) $value : null;
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    private static function values(mixed $input): array
    {
        return array_values(array_filter(array_map(self::text(...), (array) $input)));
    }
}
