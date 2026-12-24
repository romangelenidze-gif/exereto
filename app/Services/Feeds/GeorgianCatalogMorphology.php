<?php

namespace App\Services\Feeds;

final class GeorgianCatalogMorphology
{
    /** Genitive and instrumental stems with vowel loss. */
    private const OBLIQUE_STEMS = [
        'ბეჭედი' => 'ბეჭდ',
        'ნიღაბი' => 'ნიღბ',
        'სანთელი' => 'სანთლ',
        'ფანქარი' => 'ფანქრ',
        'ფეხსაცმელი' => 'ფეხსაცმლ',
        'ქამარი' => 'ქამრ',
        'შარვალი' => 'შარვლ',
        'წყალი' => 'წყლ',
    ];

    public function containsTerm(string $title, string $term): bool
    {
        if ($this->matches($title, preg_quote($term, '~'))) {
            return true;
        }
        if ($this->matches($title, 'გარეშე|არა')) {
            return false;
        }
        if ($term === 'ჯიბე' && $this->matches($title, 'ჯიბეებ(?:ით|ი|ის)|(?:ორ|სამ|ოთხ|ხუთ|ექვს)?ჯიბიანი')) {
            return true;
        }

        if (! preg_match('~^(.* )?(\p{Georgian}{3,})$~uD', $term, $parts)) {
            return false;
        }
        [, $prefix, $noun] = $parts;
        $stem = mb_substr($noun, 0, -1);
        $ending = mb_substr($noun, -1);
        $oblique = match ($ending) {
            'ი' => self::OBLIQUE_STEMS[$noun] ?? $stem,
            'ა' => in_array($noun, ['ვერა', 'ზედა', 'ბრჭყვიალა'], true) ? null : $stem,
            'ე' => in_array($noun, ['ჯიბე', 'საფულე', 'სათვალე', 'რძე', 'ხე'], true) ? $stem : null,
            default => null,
        };
        if ($oblique !== null && $this->matches($title, preg_quote($prefix.$oblique, '~').'(?:ის|ით)')) {
            return true;
        }
        if ($ending === 'ო') {
            return $this->matches($title, preg_quote($term, '~').'(?:ს|თი)');
        }

        // Dative can change the preceding adjective, so only check isolated nouns.
        return $prefix === '' && $ending === 'ი'
            && $this->matches($title, $stem.'(?:ს|(?=-\p{Georgian}))');
    }

    private function matches(string $title, string $pattern): bool
    {
        return (bool) preg_match('~(?<![\pL\pN])(?:'.$pattern.')(?![\pL\pN])~iu', $title);
    }
}
