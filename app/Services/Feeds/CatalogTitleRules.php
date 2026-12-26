<?php

namespace App\Services\Feeds;

final class CatalogTitleRules
{
    private const BLOCKING_FLAGS = [
        'invalid_title', 'greek', 'wrong_script', 'numbers', 'codes', 'units', 'brand', 'optical_identifiers',
    ];

    /** Only complete, brand-specific names. */
    private const COLLECTIONS = [
        'salomon' => ['ACS PRO Sportstyle'],
        'adidas' => ['CAMPUS 00s', 'Real Madrid Tiro 24', 'TENNIS CLASSICS CLIMACOOL', 'Designed 2 Move', 'Celtic FC 25/26', 'Tennis Classics CLIMACOOL 3-Stripes', 'Classics Climacool', 'Squadra 25', 'Tiro 25 Competition Match', 'Predator Elite', 'ASTRASTAR', 'ADISTAR HRMY', '3-Stripes'],
        'organic shop' => ['Festive Confection'],
        'therabody' => ['TheraFace SkinSpa Pro'],
        'thd' => ['Le Maioliche Pesca Sublime', 'Le Maioliche Vino Rosso', 'Le Maioliche Lavanda Francese', 'Le Maioliche Vaniglia Nera', 'Le Maioliche Peonia e Fico'],
    ];

    public function __construct(private readonly CatalogTitleTranslator $translator, private readonly RussianGeorgianGlossary $glossary) {}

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

    private function withoutExtraModel(string $title, string $source, string $model, string $sku): string
    {
        if (! preg_match('~^(?=(?:\D*\d){2})[a-z0-9][a-z0-9._/ -]{3,}$~iD', $model)
            || preg_match('~^\d+\s*(?:[./]\d+|ml|mg|mcg|g|gr|l|cm|mm|kg|iu|caps)$~iD', $model)
            || (preg_match('~^\d+-\d+$~D', $model) && ! str_ends_with($sku, '-'.$model))
            || mb_stripos($source, $model) !== false || mb_substr_count(mb_strtolower($title), mb_strtolower($model)) !== 1) {
            return $title;
        }

        $code = preg_quote($model, '~');
        if (preg_match('~\b(?:размер|size|spf|модель|model)\s+'.$code.'\b~iu', $title)) {
            return $title;
        }
        $pattern = '~(?:,\s+|\s+)'.$code.'(?=\s|$)(?!\s+(?:ml|mg|mcg|g|gr|l|cm|mm|kg|iu|units?|мкг|мл|мг|г|кг|л|см|мм|грамм|ме)\b)~iu';

        return preg_replace($pattern, '', $title);
    }

    /**
     * @param  list<string>  $flags
     * @return list<string>
     */
    private function publicationFlags(string $source, string $title, array $flags): array
    {
        $blocked = array_intersect($flags, self::BLOCKING_FLAGS);
        if (trim($title) === '' || mb_strlen($title) > max(100, 3 * mb_strlen($source))) {
            $blocked[] = 'invalid_title';
        }
        if (in_array('added_latin', $flags, true) || in_array('no_russian', $flags, true)) {
            preg_match_all('/\p{Latin}{3,}/u', mb_strtolower($source), $original);
            preg_match_all('/\p{Latin}{3,}/u', mb_strtolower($title), $translated);
            $added = array_unique(array_diff($translated[0], $original[0]));
            $removed = array_diff($original[0], $translated[0]);
            if (in_array('no_russian', $flags, true) && ($added || $removed || preg_match('/\p{Greek}{2,}/u', $source))) {
                $blocked[] = 'no_russian';
            } elseif (count($added) >= 4 || ($added && $removed)) {
                $blocked[] = 'added_latin';
            }
        }

        return array_values(array_unique($blocked));
    }

    /**
     * @param  array<string,mixed>  $input
     * @param  array<string,array{title:string,flags:list<string>}>  $pair
     * @return array<string,array{title:string,flags:list<string>}>
     */
    public function check(array $input, string $sku, array $pair, array &$repairs = [], bool $minimal = false): array
    {
        $repairs = [];
        $input['protected_name'] ??= self::collection($input);
        $brand = $input['brand'];
        if (! isset($pair['ka'])) {
            $model = $input['model'];
            foreach ($pair as $locale => $entry) {
                $context = $input;
                $entry['title'] = $this->withoutExtraModel($entry['title'], $input['source'], $model, $sku);
                $pattern = '~(?<![\pL\pN])'.preg_quote($brand, '~').'(?![\pL\pN])~iu';
                if ($brand !== '' && ! preg_match($pattern, $context['source']) && preg_match_all($pattern, $entry['title']) === 1) {
                    $context['source'] = $brand.' '.$context['source'];
                }
                $pair[$locale] = $this->translator->recheckPair($context, [$locale => $entry])[$locale];
                if ($minimal) {
                    $pair[$locale]['flags'] = $this->publicationFlags($context['source'], $entry['title'], $pair[$locale]['flags']);
                }
            }

            return $pair;
        }
        $model = $input['model'];
        $ru = $pair['ru']['title'];
        $ka = $pair['ka']['title'] ?? null;
        $brandPattern = '~(?<![\pL\pN])'.preg_quote($brand, '~').'(?![\pL\pN])~iu';
        if ($brand !== '' && ! preg_match($brandPattern, $input['source'])
            && preg_match_all($brandPattern, $ru) === 1 && ($ka === null || preg_match_all($brandPattern, $ka) === 1)) {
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
        $pair = $this->translator->recheckPair($input, $pair);
        if (! $pair['ru']['flags'] && $pair['ka']['flags']) {
            $recovered = $this->glossary->recover($input, $pair['ru']['title'], $pair['ka']['title'], $repairs);
            if ($recovered !== $pair['ka']['title']) {
                $pair['ka']['title'] = $recovered;
                $pair = $this->translator->recheckPair($input, $pair);
            }
        }
        if ($sneakers && ! preg_match('/ბოტას|ფეხსაცმელ|კედებ|სნიკერ/u', $pair['ka']['title'])) {
            $pair['ka']['flags'][] = 'missing:sneakers';
        }

        return $pair;
    }
}
