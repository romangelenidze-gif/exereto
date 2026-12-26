<?php

namespace App\Services\Feeds;

use Illuminate\Support\Facades\DB;

final class CatalogTitleRules
{
    /** Only complete, brand-specific names. Unmatched Latin text still needs review. */
    private const COLLECTIONS = [
        'salomon' => ['ACS PRO Sportstyle'],
        'adidas' => ['CAMPUS 00s', 'Real Madrid Tiro 24', 'TENNIS CLASSICS CLIMACOOL', 'Designed 2 Move', 'Celtic FC 25/26', 'Tennis Classics CLIMACOOL 3-Stripes', 'Classics Climacool', 'Squadra 25', 'Tiro 25 Competition Match', 'Predator Elite', 'ASTRASTAR', 'ADISTAR HRMY', '3-Stripes'],
        'organic shop' => ['Festive Confection'],
        'therabody' => ['TheraFace SkinSpa Pro'],
        'thd' => ['Le Maioliche Pesca Sublime', 'Le Maioliche Vino Rosso', 'Le Maioliche Lavanda Francese', 'Le Maioliche Vaniglia Nera', 'Le Maioliche Peonia e Fico'],
    ];

    public function __construct(private readonly CatalogTitleTranslator $translator) {}

    /** @param array<string,mixed> $input */
    public static function collection(array $input): ?string
    {
        foreach (self::COLLECTIONS[mb_strtolower($input['brand'])] ?? [] as $name) {
            $pattern = '~(?<![\pL\pN-])'.preg_quote($name, '~').'(?![\pL\pN-])~iu';
            if (preg_match_all($pattern, $input['source'], $matches) === 1) {
                return $matches[0][0];
            }
        }

        return null;
    }

    /**
     * @param  array<string,mixed>  $input
     * @param  array<string,array{title:string,flags:list<string>}>  $pair
     * @return array<string,array{title:string,flags:list<string>}>
     */
    public function check(array $input, string $sku, array $pair): array
    {
        $input['protected_name'] ??= self::collection($input);
        $brand = $input['brand'];
        $model = $input['model'];
        $ru = $pair['ru']['title'];
        $ka = $pair['ka']['title'];
        $brandPattern = '~(?<![\pL\pN])'.preg_quote($brand, '~').'(?![\pL\pN])~iu';
        if ($brand !== '' && ! preg_match($brandPattern, $input['source'])
            && preg_match_all($brandPattern, $ru) === 1 && preg_match_all($brandPattern, $ka) === 1) {
            $input['source'] = $brand.' '.$input['source'];
        }
        $prefix = '~^('.preg_quote($brand, '~').')\s+'.preg_quote($model, '~').'\s+(?=\S)~iu';
        if ($brand !== '' && preg_match('/^\d{4,}$/D', $model) && str_ends_with($sku, '-'.$model)
            && ! str_contains($input['source'], $model) && preg_match($prefix, $ru) && preg_match($prefix, $ka)) {
            foreach (['ka', 'ru'] as $locale) {
                $pair[$locale]['title'] = preg_replace($prefix, '$1 ', $pair[$locale]['title']);
            }
        }
        $sneakers = preg_match('/\bкроссовки\b/iu', $ru);
        if ($sneakers && preg_match('/\bკროსოვერები\b/u', $ka)
            && preg_match('/sneakers?|αθλητικ|παπούτσια/iu', $input['category'].' '.$input['source'])) {
            $term = DB::table('entity_translations')->where('entity_type', CatalogTermDictionary::TYPE)
                ->where('source_text', 'sneakers')->where('text_ru', 'кроссовки')->value('text_ka');
            if ($term && preg_match('/^[\p{Georgian} -]+$/uD', $term)) {
                $pair['ka']['title'] = preg_replace('/\bკროსოვერები\b/u', $term, $pair['ka']['title']);
            }
        }
        $pair = $this->translator->recheckPair($input, $pair);
        if ($sneakers && ! preg_match('/ბოტას|ფეხსაცმელ|კედებ|სნიკერ/u', $pair['ka']['title'])) {
            $pair['ka']['flags'][] = 'missing:sneakers';
        }

        return $pair;
    }
}
