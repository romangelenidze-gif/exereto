<?php

namespace App\Services\Feeds;

final class CatalogNameRecognizer
{
    public function retainedInName(string $source, string $title, string $term): bool
    {
        if (! preg_match('~^[a-z]+$~D', $term) || ! preg_match('~\p{Greek}~u', $source)) {
            return false;
        }
        $word = '\p{Lu}\p{Latin}+';
        $token = '(?i:'.preg_quote($term, '~').')';
        $pair = '~(?<!\pL)(?:'.$token.'(?: \+)? '.$word.'|'.$word.'(?: \+)? '.$token.')(?!\pL)~u';
        if (preg_match_all($pair, $source, $matches) === 1) {
            $name = $matches[0][0];
            if ($this->isNameCandidate(str_replace(' + ', ' ', $name)) && str_contains($title, $name)) {
                return true;
            }
        }

        return preg_match('~\| ('.$token.' \p{Latin}+)$~uD', $source, $shade) && str_ends_with($title, $shade[0]);
    }

    public function isNameCandidate(string $span): bool
    {
        return $this->latinSpan($span) === $span && ! $this->containsDescription($span, []);
    }

    /**
     * A Greek description can surround a single Latin model and article block.
     * Inspect it before masking the catalog model, which may be the numeric suffix.
     *
     * @param  list<string>  $terms
     */
    public function structuredName(string $source, string $ka, string $ru, array $terms): ?string
    {
        if (! preg_match('~\p{Greek}{3}~u', $source)) {
            return null;
        }
        $name = $this->latinSpan($ka);
        if ($name === null || $name !== $this->latinSpan($ru) || $this->containsDescription($name, $terms)) {
            return null;
        }
        $outside = preg_replace('~(?<![\pL\pN-])'.preg_quote($name, '~').'(?![\pL\pN-])~u', ' ', $source, -1, $matches);
        if ($matches !== 1 || preg_match('~\p{Latin}~u', $outside)) {
            return null;
        }
        if (preg_match('~\d{3,}|[A-Z]\d+[A-Z-]|^[A-Z]-\p{Lu}\p{Ll}+|^[A-Z]{3,}$~u', $name)) {
            return preg_replace('~ (?:[A-Z0-9-]*\d[A-Z0-9-]*)(?: [A-Z0-9-]+)*$~D', '', $name);
        }

        return null;
    }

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
        $word = '(?:\p{Lu}[\p{Latin}0-9]*|[0-9][A-Z0-9]*|of|de|the|by)';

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
