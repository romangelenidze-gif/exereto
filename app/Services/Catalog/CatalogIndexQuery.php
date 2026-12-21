<?php

namespace App\Services\Catalog;

final readonly class CatalogIndexQuery
{
    private function __construct(public string $text, private array $base) {}

    public static function search(string $query, array $brands, bool $compareOnly): self
    {
        $base = ['is_active = true', 'in_stock = true'];
        if ($compareOnly) {
            $base[] = 'has_multiple_offers = true';
        }
        if ($brands !== []) {
            $base[] = self::meiliIn('brand', $brands);
        }

        return new self($brands === [] ? $query : '', $base);
    }

    public static function category(array $tile, ?string $subKey): self
    {
        $clauses = ['is_active = true', 'in_stock = true'];
        $mode = (string) ($tile['mode'] ?? 'tile');
        $slug = (string) ($tile['slug'] ?? '');

        if ($mode === 'category') {
            if ($slug !== '') {
                $clauses[] = 'category_slugs = '.self::meiliQuote($slug);
            }
        } elseif ($mode === 'virtual') {
            if (($tile['virtual_type'] ?? '') === 'sales') {
                $clauses[] = 'discount_percent > 0';
            } elseif (($tile['virtual_type'] ?? '') === 'kids') {
                $clauses[] = 'gender = "kids"';
            }
        } else {
            if ($slug !== '') {
                $clauses[] = 'tile_slugs = '.self::meiliQuote($slug);
            }
            if ($subKey !== null) {
                $clauses[] = 'sub_keys = '.self::meiliQuote($subKey);
            }
        }

        return new self('', $clauses);
    }

    public function filter(array $filters, ?string $except = null): string
    {
        return implode(' AND ', array_merge($this->base, $this->buildUserFilterClauses($filters, $except)));
    }

    /** Facets with identical self-excluding filters share a single request. */
    public function facetGroups(array $fields, array $filters): array
    {
        $groups = [];
        foreach ($fields as $except => $field) {
            $groups[$this->filter($filters, $except)][] = $field;
        }

        return $groups;
    }

    /**
     * @return array<int, string>
     */
    private function buildUserFilterClauses(array $filters, ?string $except): array
    {
        $clauses = [];
        $applyOfferFilters = $except !== 'size' || ($filters['size'] ?? '') === '';
        if ($except === 'stores') {
            $filters = $filters['without_stores'] ?? $filters;
        }
        if ($except === 'price' && ! empty($filters['repriced'])) {
            $clauses[] = 'id NOT IN ['.implode(',', array_map('intval', array_keys($filters['repriced']))).']';
        }

        if ($except !== 'price') {
            if (! empty($filters['min_price']) && (float) $filters['min_price'] > 0) {
                $clauses[] = 'price >= '.(float) $filters['min_price'];
            }
            if (! empty($filters['max_price']) && (float) $filters['max_price'] > 0) {
                $clauses[] = 'price <= '.(float) $filters['max_price'];
            }
            if ($applyOfferFilters && $clauses !== []) {
                if (! empty($filters['exclude_ids'])) {
                    $clauses[] = 'id NOT IN ['.implode(',', array_map('intval', $filters['exclude_ids'])).']';
                }
                if (! empty($filters['include_ids'])) {
                    $clauses = ['(('.implode(' AND ', $clauses).') OR id IN ['.implode(',', array_map('intval', $filters['include_ids'])).'])'];
                }
            }
        }

        if ($except !== 'discount' && ! empty($filters['discount'])) {
            $clauses[] = 'discount_percent > 0';
        }

        if ($except !== 'brands' && ! empty($filters['brands'])) {
            $clauses[] = self::meiliIn('brand', (array) $filters['brands']);
        }

        if ($except !== 'stores' && ! empty($filters['stores'])) {
            $storeClause = self::meiliIn('feed', (array) $filters['stores']);
            if ($applyOfferFilters && ! empty($filters['store_exclude'])) {
                $storeClause .= ' AND id NOT IN ['.implode(',', array_map('intval', $filters['store_exclude'])).']';
            }
            if ($applyOfferFilters && ! empty($filters['store_include'])) {
                $storeClause = '(('.$storeClause.') OR id IN ['.implode(',', array_map('intval', $filters['store_include'])).'])';
            }
            $clauses[] = $storeClause;
        }

        if ($except !== 'genders' && ! empty($filters['genders'])) {
            $clauses[] = self::meiliIn('gender', (array) $filters['genders']);
        }

        if ($except !== 'size' && ($filters['size'] ?? '') !== '') {
            $clauses[] = 'sizes_list = '.self::meiliQuote((string) $filters['size']);
        }

        if ($except !== 'color' && ! empty($filters['color'])) {
            $clauses[] = 'colour_main = '.self::meiliQuote((string) $filters['color']);
        }

        if ($except !== 'tags' && ! empty($filters['tags'])) {
            $groupedTags = ContextualFilterTaxonomy::groupActiveTags((array) $filters['tags']);
            foreach ($groupedTags as $gKey => $groupValues) {
                if ($except === 'tags:'.$gKey || $groupValues === []) {
                    continue;
                }
                $clauses[] = self::meiliIn('spec_tags', $groupValues);
            }
        }

        return $clauses;
    }

    public static function meiliQuote(string $val): string
    {
        return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $val).'"';
    }

    public static function meiliIn(string $field, array $values): string
    {
        $quoted = array_map(static fn ($v) => self::meiliQuote((string) $v), array_values($values));

        return $field.' IN ['.implode(', ', $quoted).']';
    }
}
