<?php

namespace App\Services\Feeds;

use App\Services\Catalog\BrandDirectory;
use Illuminate\Support\Facades\DB;

final class CatalogModelCandidates
{
    /** @var array<string,string> */
    private array $canonical = [];

    /** @var array<string,string> */
    private array $brandPatterns = [];

    private string $descriptions;

    public function __construct(private readonly CatalogNameRecognizer $recognizer)
    {
        foreach (BrandDirectory::slugsByName() as $name => $slug) {
            $this->canonical[$name] = BrandDirectory::names($slug)[0];
        }
        foreach (config('search_glossary.brands', []) as $alias => $brand) {
            $key = mb_strtolower($brand);
            $this->canonical[$key] ??= $brand;
            $this->canonical[mb_strtolower($alias)] ??= $this->canonical[$key];
        }
        $aliases = [];
        foreach ($this->canonical as $name => $brand) {
            $aliases[$brand][] = $name;
        }
        foreach ($aliases as $brand => $names) {
            $this->brandPatterns[$brand] = $this->pattern($names);
        }

        $terms = DB::table('entity_translations')->where('entity_type', CatalogTermDictionary::TYPE)
            ->pluck('source_text')->all();
        $generic = ['one size', 'men', 'women', 'kids', 'junior', 'boys', 'girls', 'unisex', 'size', 'black', 'white', 'blue', 'red', 'green', 'grey', 'gray', 'pink', 'brown', 'beige'];
        $this->descriptions = $this->pattern(array_unique(array_filter(
            [...$terms, ...array_keys(CatalogTermDictionary::TERMS), ...$generic],
            static fn (string $term): bool => (bool) preg_match('~^\p{Latin}[\p{Latin} -]*$~uD', $term)
        )));
    }

    public function brand(string $raw): string
    {
        $brand = $this->clean($raw);

        return $this->canonical[mb_strtolower($brand)] ?? $brand;
    }

    public function clean(string $value): string
    {
        return trim(preg_replace('~[\s\p{Cc}]+~u', ' ', html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    public function contains(string $title, string $value): bool
    {
        return $value !== '' && mb_stripos($title, $value) !== false && preg_match($this->pattern([$value]), $title);
    }

    /** Extract one unambiguous Latin span. Frequency alone never authorizes publication. */
    public function extract(string $title, string $brand, string $model, string $sku, string $colour): ?string
    {
        if ($brand === '' || $title === '') {
            return null;
        }
        $brandPattern = $this->brandPatterns[$brand] ?? $this->pattern([$brand]);
        $text = preg_replace($brandPattern, ' | ', $title);
        $ignore = array_filter([$sku, $colour], static fn (string $value): bool => $value !== '' && mb_stripos($text, $value) !== false);
        if ($ignore) {
            $text = preg_replace($this->pattern($ignore), ' | ', $text);
        }
        $text = preg_replace($this->descriptions, ' | ', $text);
        $text = preg_replace('~(?<![\pL\pN])(?:vg-[a-z0-9]+|[a-z0-9/-]*\d{4}[a-z0-9/-]*|\d+(?:[.,]\d+)?\s*(?:ml|cm|mm|mg|kg|gb|tb|g|l))\b~iu', ' | ', $text);
        if ($model !== '' && $this->contains($text, $model)) {
            if ($this->plausible($model)) {
                return $model;
            }
            $text = preg_replace($this->pattern([$model]), ' | ', $text);
        }
        preg_match_all("~(?<![\pL\pN])\p{Latin}[\p{Latin}\d]*(?:[ ’'.-][\p{Latin}\d]+)*~u", $text, $matches);
        $names = [];
        foreach ($matches[0] as $span) {
            $span = preg_replace('~ (?:[A-Z0-9-]*\d[A-Z0-9-]{2,})(?: [A-Z0-9-]+)*$~D', '', $span);
            if ($this->plausible($span)) {
                $names[mb_strtolower($span)] = $span;
            }
        }

        return count($names) === 1 ? reset($names) : null;
    }

    private function plausible(string $name): bool
    {
        return mb_strlen($name) <= 64 && mb_strtolower($name) !== 'new' && preg_match('/\p{Latin}{3}/u', $name)
            && ! preg_match('~^[A-Z0-9-]*\d[A-Z0-9-]*$~D', $name)
            && $this->recognizer->isNameCandidate($name);
    }

    /** @param array<int,string> $values */
    private function pattern(array $values): string
    {
        usort($values, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $parts = array_map(static fn (string $value): string => preg_quote($value, '~'), $values);

        return '~(?<![\pL\pN])(?:'.implode('|', $parts).')(?![\pL\pN])~iu';
    }
}
