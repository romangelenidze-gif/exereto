<?php

namespace App\Services\Feeds;

final class ModivoProductTitle
{
    /** Read only the model segment of a matching merchant path, after translation. */
    public static function withModel(string $title, string $sku, string $url, string $feedModel = ''): string
    {
        if ($title === '' || ! preg_match('/^\d+-(\d{13})$/D', $sku, $item)) {
            return $title;
        }

        if (parse_url($url, PHP_URL_HOST) === 'go.linkwi.se') {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $params);
            $url = is_string($params['lnkurl'] ?? null) ? $params['lnkurl'] : '';
        }

        if (! in_array(parse_url($url, PHP_URL_HOST), ['modivo.gr', 'www.modivo.gr'], true)) {
            return $title;
        }

        $path = (string) parse_url($url, PHP_URL_PATH);
        $feedModel = trim((string) preg_replace('/\s+/', ' ', $feedModel));
        if (preg_match('~^/p/([a-z0-9-]+)-'.$item[1].'/?$~iD', $path, $slug)
            && ! str_starts_with(strtolower($feedModel), FeedVariantGrouper::GENERATED_PREFIX)
            && self::isModelCode($feedModel)
            && str_contains('-'.strtolower($slug[1]).'-', '-'.strtolower(str_replace(' ', '-', $feedModel)).'-')) {
            $code = str_replace([' ', '-'], '', strtolower($feedModel));
            $existing = strtolower((string) preg_replace('/[\s-]+/', '', $title));
            if (str_contains($existing, $code)) {
                return $title;
            }

            if (preg_match('/^([a-z]{3,16}) (\d{8})$/iD', $feedModel, $named)
                && preg_match('/\b'.$named[1].'$/iD', rtrim($title))) {
                return rtrim($title).' '.$named[2];
            }

            return rtrim($title).' '.$feedModel;
        }

        if (! preg_match('~^/p/[a-z0-9-]+-([a-z][a-z0-9]{5,15})-[a-z]+-(\d{13})/?$~iD', $path, $parts)
            || $parts[2] !== $item[1] || ! preg_match('/\d{3}/', $parts[1])) {
            return $title;
        }

        $model = strtoupper($parts[1]);
        if (stripos($title, $model) !== false || preg_match('/[a-z]+\d{3}/i', $title)) {
            return $title;
        }

        return rtrim($title).' '.$model;
    }

    private static function isModelCode(string $model): bool
    {
        if (preg_match('/^(?:CEO-[A-Z]{3,6}-[A-Z]-\d{3}-\d{2}|[a-z]{3,16} \d{8})$/iD', $model)) {
            return true;
        }

        return strlen($model) >= 6
            && preg_match('/^[a-z0-9]{2,16}(?:[ -][a-z0-9]{2,16}){0,3}$/iD', $model)
            && preg_match('/[a-z]\d|\d[a-z]/i', $model)
            && preg_match('/\d.*\d/', $model)
            && ! preg_match('/\d{12,}/', $model);
    }
}
