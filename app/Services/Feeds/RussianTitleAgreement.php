<?php

namespace App\Services\Feeds;

use Illuminate\Support\Str;

final class RussianTitleAgreement
{
    private const NOUNS = [
        'm' => 'бомбер свитшот блейзер кошелёк кошелек свитер пуловер кардиган ремень пиджак костюм жилет рюкзак шарф комбинезон лонгслив топ бюстгальтер',
        'f' => 'футболка куртка рубашка юбка обувь сумка кепка толстовка пижама блузка шапка ветровка парка оправа',
        'n' => 'худи поло платье пальто боди',
        'p' => 'брюки шорты джинсы носки кроссовки лоферы легинсы сандалии ботинки сапоги очки серьги кеды плавки трусы перчатки колготки тапочки',
    ];

    /** @param string $masked Title with protected identifiers replaced by byte-length placeholders. */
    public static function apply(string $title, string $masked, string $translation): ?string
    {
        if (! preg_match_all('~[\p{Cyrillic}-]*\p{Cyrillic}~u', $masked, $words, PREG_OFFSET_CAPTURE)) {
            return $title;
        }

        $form = self::nounForm($translation);
        if ($form === null || count($words[0]) > 2 || preg_match('~^(?:мужск|женск|детск)~iu', $translation)) {
            return null;
        }

        foreach (array_reverse($words[0]) as [$word, $offset]) {
            $lower = mb_strtolower($word);
            if (preg_match('~^(мужск|женск|детск|подростков|(?:тёмно-|темно-|светло-)?(?:бел|чёрн|черн|сер|зелён|зелен|красн|жёлт|желт|розов|бежев|фиолетов|оранжев|бордов|коричнев|голуб|кремов|многоцветн|разноцветн|золотист|серебрист|бронзов|черепахов))(?:ой|ий|ый|ая|ое|ые|ие)$~uD', $lower, $parts)) {
                $stem = $parts[1];
                $soft = str_ends_with($stem, 'ск');
                $replacement = $stem.match ($form) {
                    'm' => match (true) {
                        $stem === 'мужск', str_ends_with($stem, 'голуб') => 'ой',
                        $soft => 'ий',
                        default => 'ый',
                    },
                    'f' => 'ая',
                    'n' => 'ое',
                    'p' => $soft ? 'ие' : 'ые',
                };
            } elseif (preg_match('~^((?:тёмно-|темно-|светло-)?син)(?:ий|яя|ее|ие)$~uD', $lower, $parts)) {
                $replacement = $parts[1].['m' => 'ий', 'f' => 'яя', 'n' => 'ее', 'p' => 'ие'][$form];
            } else {
                return null;
            }
            $title = substr_replace($title, $offset === 0 ? Str::ucfirst($replacement) : $replacement, $offset, strlen($word));
        }

        return $title;
    }

    public static function nounForm(string $translation): ?string
    {
        foreach (explode(' ', mb_strtolower($translation)) as $word) {
            foreach (self::NOUNS as $form => $nouns) {
                if (str_contains(' '.$nouns.' ', ' '.$word.' ')) {
                    return $form;
                }
            }
        }

        return null;
    }
}
