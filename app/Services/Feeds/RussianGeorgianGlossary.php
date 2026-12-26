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
        'поляризационные солнцезащитные очки' => 'პოლარიზებული მზის სათვალე',
        'поляризационные очки' => 'პოლარიზებული სათვალე',
        'оправа для очков' => 'სათვალის ჩარჩო',
        'очки' => 'სათვალე',
        'очков' => 'სათვალის',
        'поляризационные' => 'პოლარიზებული',
        'размер' => 'ზომა',
        'брюки' => 'შარვალი',
        'рубашка поло' => 'პოლოს მაისური',
        'поло' => 'პოლო',
        'мягкая игрушка' => 'რბილი სათამაშო',
        'игрушка' => 'სათამაშო',
        'комплект' => 'კომპლექტი',
        'с принтом' => 'პრინტით',
        'мужской' => 'მამაკაცის',
        'мужская' => 'მამაკაცის',
        'мужское' => 'მამაკაცის',
        'мужские' => 'მამაკაცის',
        'женский' => 'ქალის',
        'женская' => 'ქალის',
        'женское' => 'ქალის',
        'женские' => 'ქალის',
        'детский' => 'ბავშვის',
        'детская' => 'ბავშვის',
        'детское' => 'ბავშვის',
        'детские' => 'ბავშვის',
        'черный' => 'შავი',
        'черная' => 'შავი',
        'черное' => 'შავი',
        'черные' => 'შავი',
        'синий' => 'ლურჯი',
        'синяя' => 'ლურჯი',
        'синее' => 'ლურჯი',
        'синие' => 'ლურჯი',
        'коричневый' => 'ყავისფერი',
        'коричневая' => 'ყავისფერი',
        'коричневое' => 'ყავისფერი',
        'коричневые' => 'ყავისფერი',
        'подарочный набор' => 'სასაჩუქრე ნაკრები',
    ];

    public function __construct(private readonly GeorgianCatalogMorphology $morphology) {}

    public static function normalize(string $text): string
    {
        return str_replace('ё', 'е', mb_strtolower($text));
    }

    /**
     * @param  array<string,array{ru:string,ka:string}>  $terms
     * @return array<string,string>
     */
    public static function hints(string $russian, array $terms): array
    {
        $dictionary = self::TERMS;
        foreach ($terms as $term) {
            $dictionary[self::normalize($term['ru'])] ??= $term['ka'];
        }
        unset($dictionary['']);
        uksort($dictionary, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $remaining = self::normalize($russian);
        $hints = [];
        foreach ($dictionary as $ru => $ka) {
            $pattern = '~(?<![\pL\pN-])'.preg_quote($ru, '~').'(?![\pL\pN-])~u';
            $remaining = preg_replace($pattern, '|', $remaining, -1, $matches);
            if ($matches > 0) {
                $hints[$ru] = $ka;
            }
        }

        return $hints;
    }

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
