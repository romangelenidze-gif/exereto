<?php

namespace App\Services\Feeds;

final class ModivoProductTitle
{
    /** Read only the model segment of a matching merchant path, after translation. */
    public static function withModel(string $title, string $sku, string $url): string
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
}
