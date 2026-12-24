<?php

namespace App\Services\Feeds;

final class CatalogNameRecognizer
{
    /**
     * The same intact source span must account for all remaining Latin words in both titles.
     *
     * @param  list<string>  $terms
     */
    public function sharedName(string $source, string $brand, string $ka, string $ru, array $terms): ?string
    {
        $name = $this->latinSpan($ka);
        if ($name === null || $name !== $this->latinSpan($ru)) {
            return null;
        }

        $pattern = '~(?<![\pL\pN])'.preg_quote($name, '~').'(?![\pL\pN])~u';
        $outside = preg_replace($pattern, ' ', $source, -1, $matches);
        if ($matches !== 1 || $this->containsDescription($name, $terms)) {
            return null;
        }

        if (preg_match('/\p{Latin}{3}/u', $outside)
            || preg_match('~[“"‘\']'.preg_quote($name, '~').'[”"’\']~u', $source)
            || preg_match('~\d+ *\+ *\p{Lu}~u', $name)) {
            return $name;
        }

        if (preg_match('~^.+ [Bb]y (.+)$~uD', $name, $parts)
            && preg_match('~^'.preg_quote($parts[1], '~').'(?![\pL\pN])~iu', $brand)
            && preg_match('/\p{Latin}{3}/u', $parts[1])) {
            return $name;
        }

        return null;
    }

    private function latinSpan(string $text): ?string
    {
        if (preg_match_all("~\p{Latin}[\p{Latin}0-9]*(?:[ ’'.:+-]+[\p{Latin}0-9]+)*~u", $text, $matches) !== 1) {
            return null;
        }
        $span = $matches[0][0];
        $word = '(?:\p{Lu}[\p{Latin}0-9]*|[0-9]+|of|de|the|by)';

        return preg_match("~^(?:x )?\p{Lu}[\p{Latin}0-9]*(?:(?: +| *[:+] *|[’'.-]){$word}){0,7}$~uD", $span) ? $span : null;
    }

    /** @param  list<string>  $terms */
    private function containsDescription(string $name, array $terms): bool
    {
        if (preg_match('/\b(?:fit|regular|slim|tapered|relaxed|oversized|classic|straight|short|long|sleeve|cotton|leather|wool|logo|monogram|oxford)\b/iu', $name)) {
            return true;
        }
        preg_match_all('/\p{Latin}{3,}/u', mb_strtolower(implode(' ', $terms)), $words);
        preg_match_all('/\p{Latin}{3,}/u', mb_strtolower($name), $tokens);

        return (bool) array_intersect($words[0], $tokens[0]);
    }
}
