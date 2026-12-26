<?php

namespace App\Services\Feeds;

use App\Models\EntityTranslation;

final class RussianGeorgianGlossary
{
    /** Verified equivalents only. Frequency data never changes these mappings. */
    public const TERMS = [
        'кроссовки' => 'სპორტული ფეხსაცმელი',
        'тапочки' => 'ჩუსტები',
        'сандалии' => 'სანდლები',
        'шорты' => 'შორტი',
        'куртка' => 'ქურთუკი',
        'рубашка' => 'პერანგი',
        'футболка' => 'მაისური',
        'худи' => 'ჰუდი',
        'джинсы' => 'ჯინსი',
        'свитшот' => 'სვიტშოტი',
        'спортивный костюм' => 'სპორტული კოსტიუმი',
        'спортивные брюки' => 'სპორტული შარვალი',
        'шампунь' => 'შამპუნი',
        'крем для лица' => 'სახის კრემი',
        'увлажняющий крем' => 'დამატენიანებელი კრემი',
        'молочко для тела' => 'ტანის რძე',
        'губная помада' => 'ტუჩსაცხი',
        'ароматический диффузор' => 'არომატული დიფუზორი',
        'солнцезащитные очки' => 'მზის სათვალე',
        'подарочный набор' => 'სასაჩუქრე ნაკრები',
    ];

    public function __construct(private readonly GeorgianCatalogMorphology $morphology) {}

    /** @param array{source:string,category:string,brand:string,model:string,protected_name?:?string,terms?:array<string,array{ru:string,ka:string}>} $input */
    public function recover(array $input, string $ru, string $ka, array &$repairs): string
    {
        $protected = implode(' ', [$input['brand'], $input['model'], $input['protected_name'] ?? '']);
        if (preg_match('/\bкроссовки\b/iu', $ru) && preg_match('/\bკროსოვერები\b/u', $ka)
            && ! str_contains($protected, 'კროსოვერები')
            && preg_match('/sneakers?|αθλητικ|παπούτσια/iu', $input['category'].' '.$input['source'])) {
            $ka = preg_replace('/\bკროსოვერები\b/u', self::TERMS['кроссовки'], $ka);
            $repairs[] = 'terminology';
        }

        foreach ($input['terms'] ?? [] as $source => $term) {
            $target = self::TERMS[$term['ru']] ?? null;
            if ($target === null || $target !== $term['ka'] || ! preg_match('/^[a-z\p{Greek}][a-z\p{Greek} -]+$/uD', $source)
                || $this->morphology->containsTerm($ka, $target)) {
                continue;
            }
            $pattern = '~(?<![\pL\pN-])'.preg_quote($source, '~').'(?![\pL\pN-])~iu';
            if (preg_match($pattern, EntityTranslation::normalizeKey($protected))
                || preg_match_all($pattern, EntityTranslation::normalizeKey($input['source'])) !== 1
                || preg_match_all($pattern, EntityTranslation::normalizeKey($ka)) !== 1
                || ! preg_match('~(?<![\pL\pN-])'.preg_quote($term['ru'], '~').'(?![\pL\pN-])~iu', $ru)) {
                continue;
            }
            $words = explode(' ', $source);
            $tokens = array_map(static fn (string $word): string => '[\p{Latin}\p{Greek}-]{'.mb_strlen($word).'}', $words);
            preg_match_all('~(?<![\pL\pN-])(?=('.implode('\s+', $tokens).')(?![\pL\pN-]))~u', $ka, $matches);
            foreach ($matches[1] as $original) {
                if (EntityTranslation::normalizeKey($original) === $source) {
                    $ka = preg_replace('~(?<![\pL\pN-])'.preg_quote($original, '~').'(?![\pL\pN-])~u', $target, $ka, 1);
                    $repairs[] = 'term:'.$source;
                    break;
                }
            }
        }

        return $ka;
    }
}
