<?php

namespace App\Services\Feeds;

use App\Models\FeedProduct;
use Illuminate\Support\Facades\DB;

final class CatalogPivotAudit
{
    /** Only complete, brand-specific names. Unmatched Latin text still needs review. */
    private const COLLECTIONS = [
        'salomon' => ['ACS PRO Sportstyle'],
        'adidas' => ['CAMPUS 00s', 'Real Madrid Tiro 24', 'TENNIS CLASSICS CLIMACOOL', 'Designed 2 Move', 'Celtic FC 25/26', 'Tennis Classics CLIMACOOL 3-Stripes', 'Classics Climacool', 'Squadra 25', 'Tiro 25 Competition Match', 'Predator Elite', 'ASTRASTAR', 'ADISTAR HRMY', '3-Stripes'],
        'organic shop' => ['Festive Confection'],
        'therabody' => ['TheraFace SkinSpa Pro'],
        'thd' => ['Le Maioliche Pesca Sublime', 'Le Maioliche Vino Rosso', 'Le Maioliche Lavanda Francese', 'Le Maioliche Vaniglia Nera', 'Le Maioliche Peonia e Fico'],
    ];

    public function __construct(private readonly CatalogTitleTranslator $translator, private readonly CatalogTermDictionary $dictionary) {}

    /**
     * @param  list<array<string,mixed>>  $rows
     * @return list<array<string,mixed>>
     */
    public function replay(string $feed, array $rows): array
    {
        $products = FeedProduct::query()->visible()->where('in_stock', true)->where('feed', $feed)
            ->whereIn('sku', array_column($rows, 'sku'))->get(['id', 'sku', 'name', 'brand', 'model_code', 'category_path'])->keyBy('sku');
        $batch = [];
        foreach ($rows as $row) {
            $product = $products->get($row['sku']);
            if (! $product) {
                continue;
            }
            $input = CatalogTitleInputs::fromProduct($product);
            if ($input['source'] === $row['source'] && $input['category'] === $row['category']) {
                $batch[] = ['sku' => $row['sku'], 'input' => $input, 'row' => $row];
            }
        }
        $shoes = DB::table('entity_translations')->where('entity_type', CatalogTermDictionary::TYPE)
            ->where('source_text', 'sneakers')->where('text_ru', 'кроссовки')->value('text_ka');
        $results = [];
        foreach (CatalogTitleInputs::withTerms($batch, $this->dictionary, true) as $i => $input) {
            $results[] = $this->check($input, $batch[$i]['row'], $shoes);
        }

        return $results;
    }

    /**
     * @param  array<string,mixed>  $input
     * @param  array<string,mixed>  $row
     * @return array<string,mixed>
     */
    private function check(array $input, array $row, ?string $shoes): array
    {
        $brand = $input['brand'];
        $model = $input['model'];
        $ru = $row['ru'];
        $ka = $row['after'];
        $direct = $row['before'];
        $changes = [];
        $prefix = '~^'.preg_quote($brand, '~').'\s+'.preg_quote($model, '~').'\s+(?=\S)~iu';
        if ($brand !== '' && preg_match('/^\d{4,}$/D', $model) && str_ends_with($row['sku'], '-'.$model)
            && ! str_contains($input['source'], $model) && preg_match($prefix, $ru) && preg_match($prefix, $ka)) {
            [$ru, $ka, $direct] = preg_replace_callback($prefix, static fn (array $match): string => $brand.' ', [$ru, $ka, $direct]);
            $changes[] = 'sku';
        }
        if (preg_match('/\bкроссовки\b/iu', $ru) && preg_match('/\bკროსოვერები\b/u', $ka) && $shoes) {
            $ka = preg_replace('/\bკროსოვერები\b/u', $shoes, $ka);
            $changes[] = 'dictionary';
        }
        $brandPattern = '~(?<![\pL\pN])'.preg_quote($brand, '~').'(?![\pL\pN])~iu';
        if ($brand !== '' && ! preg_match($brandPattern, $input['source'])
            && preg_match_all($brandPattern, $ru) === 1 && preg_match_all($brandPattern, $ka) === 1) {
            $input['source'] = $brand.' '.$input['source'];
            $changes[] = 'brand';
        }
        if (! isset($input['protected_name'])) {
            foreach (self::COLLECTIONS[mb_strtolower($brand)] ?? [] as $name) {
                $pattern = '~(?<![\pL\pN-])'.preg_quote($name, '~').'(?![\pL\pN-])~iu';
                if (preg_match_all($pattern, $input['source'], $matches) === 1
                    && str_contains($ru, $matches[0][0]) && str_contains($ka, $matches[0][0])) {
                    $input['protected_name'] = $matches[0][0];
                    $changes[] = 'collection';
                    break;
                }
            }
        }
        $ruFlags = $this->translator->previewFlags($input, $ru, 'ru', false);
        $kaFlags = $this->translator->previewFlags($input, $ka, 'ka', in_array('ambiguous', $row['strict'], true));
        $directFlags = $this->translator->previewFlags($input, $direct, 'ka', false);
        $rechecked = ['mixed'];
        if (in_array('sku', $changes, true)) {
            array_push($rechecked, 'added_model', 'numbers');
        }
        if (in_array('brand', $changes, true)) {
            $rechecked[] = 'added_brand';
        }
        $ruFlags = array_values(array_unique([...$ruFlags, ...array_diff($row['ru_reasons'], $rechecked)]));
        if (in_array('placeholders', $row['strict'], true)) {
            $kaFlags[] = 'placeholders';
        }
        if (str_contains($ka, 'კროსოვერები')) {
            $kaFlags[] = 'terminology';
        }

        return ['sku' => $row['sku'], 'source' => $row['source'], 'ru' => $ru, 'direct' => $direct, 'pivot' => $ka, 'changes' => $changes,
            'ru_flags' => $ruFlags, 'pivot_flags' => $kaFlags, 'direct_flags' => $directFlags];
    }
}
