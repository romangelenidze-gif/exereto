<?php

namespace App\Services\Feeds;

use App\Models\FeedProduct;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

final class CatalogTitleHints
{
    private const MIN_BRANDS = 3;

    public function key(string $category, string $phrase): string
    {
        return hash('sha256', serialize([trim($category), mb_strtolower(trim($phrase))]));
    }

    private function sourceKey(string $category, string $source, string $brand, string $model): ?string
    {
        $brand = trim($brand);
        if ($brand === '' || trim($category) === '') {
            return null;
        }
        $source = html_entity_decode(trim($source), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $phrase = preg_replace('~^'.preg_quote($brand, '~').'\s+~iu', '', $source, 1, $matches);
        if (! $matches || mb_strlen($phrase) > 120
            || ! preg_match('~^[\p{Latin}\p{Greek}]+(?:[ -][\p{Latin}\p{Greek}]+){0,7}$~uD', $phrase)
            || preg_match('~(?<!\pL)'.preg_quote($brand, '~').'(?!\pL)~iu', $phrase)
            || ($model !== '' && preg_match('~(?<!\pL)'.preg_quote($model, '~').'(?!\pL)~iu', $phrase))) {
            return null;
        }

        return $this->key($category, $phrase);
    }

    /** @return array{key:string,translation:string}|null */
    public function extract(FeedProduct $product, string $locale, string $title): ?array
    {
        $brand = trim((string) $product->brand);
        $key = $this->sourceKey((string) $product->category_path, $product->name, $brand, (string) $product->model_code);
        if ($key === null || ! in_array($locale, ['ka', 'ru'], true)) {
            return null;
        }
        $quoted = preg_quote($brand, '~');
        $translation = preg_replace('~^'.$quoted.'\s+|\s+'.$quoted.'$~iu', '', trim($title), -1, $matches);
        $letters = $locale === 'ka' ? 'ა-ჰ' : 'а-яё';
        if ($matches !== 1 || mb_strlen($translation) > 160
            || ! preg_match('~^['.$letters.']+(?:[ -]['.$letters.']+){0,11}$~iuD', $translation)) {
            return null;
        }

        return ['key' => $key, 'translation' => mb_strtolower($translation)];
    }

    /**
     * @param  list<string>  $keys
     * @return array<string,array<string,string>>
     */
    public function consensus(array $keys): array
    {
        if (! $keys) {
            return [];
        }
        $rows = DB::table('catalog_title_memories as m')
            ->join('feed_products as p', function (JoinClause $join): void {
                $join->on('p.feed', 'm.feed')->on('p.sku', 'm.sku');
            })
            ->whereIn('m.term_key', array_unique($keys))->whereNotNull('m.current_key')
            ->where('m.status', 'confirmed')->whereNotNull('m.editor_id')->whereIn('m.locale', ['ka', 'ru'])
            ->get(['m.term_key', 'm.locale', 'm.source', 'm.brand', 'm.term_translation',
                'p.name', 'p.brand as current_brand', 'p.category_path', 'p.model_code']);
        $groups = [];
        foreach ($rows as $row) {
            $brand = trim((string) $row->current_brand);
            if ($row->name !== $row->source || mb_strtolower($brand) !== $row->brand
                || $row->term_key !== $this->sourceKey((string) $row->category_path, $row->name, $brand, (string) $row->model_code)) {
                continue;
            }
            $groups[$row->term_key][$row->locale][mb_strtolower($row->term_translation)][$row->brand] = true;
        }
        $hints = [];
        foreach ($groups as $key => $locales) {
            foreach ($locales as $locale => $translations) {
                if (count($translations) === 1 && count(reset($translations)) >= self::MIN_BRANDS) {
                    $hints[$key][$locale] = array_key_first($translations);
                }
            }
        }

        return $hints;
    }

    /**
     * @param  list<array{category:string,source:string,brand:string,model:string}>  $inputs
     * @return array<int,array<string,string>>
     */
    public function forBatch(array $inputs): array
    {
        $keys = [];
        foreach ($inputs as $index => $input) {
            $key = $this->sourceKey($input['category'] ?? '', $input['source'], $input['brand'], $input['model']);
            if ($key !== null) {
                $keys[$index] = $key;
            }
        }
        $hints = $this->consensus(array_values($keys));

        return array_map(static fn (string $key): array => $hints[$key] ?? [], $keys);
    }

    /** @return array<string,string> */
    public function forProduct(FeedProduct $product): array
    {
        return $this->forBatch([[
            'category' => (string) $product->category_path, 'source' => $product->name,
            'brand' => (string) $product->brand, 'model' => (string) $product->model_code,
        ]])[0] ?? [];
    }
}
