<?php

namespace App\Services\Catalog;

use App\Services\FeedCategoryTiles;

final class BrandDirectory
{
    /** @var array<string, non-empty-list<string>> First name is the display label. */
    private const BRANDS = [
        'adidas' => ['Adidas', 'adidas'],
        'nike' => ['Nike'],
        'guess' => ['GUESS', 'Guess'],
        'guess-jeans' => ['GUESS JEANS'],
        'boss' => ['BOSS'],
        'lacoste' => ['LACOSTE', 'Lacoste'],
        'new-balance' => ['New Balance', 'NEW BALANCE'],
        'stradivarius' => ['Stradivarius'],
        'puma' => ['PUMA', 'Puma'],
        'samsonite' => ['SAMSONITE', 'Samsonite'],
        'ray-ban' => ['Ray-Ban', 'RAY BAN'],
        'tommy-hilfiger' => ['TOMMY HILFIGER'],
        'tommy-jeans' => ['TOMMY JEANS'],
        'calvin-klein' => ['CALVIN KLEIN'],
        'calvin-klein-jeans' => ['CALVIN KLEIN JEANS'],
        'converse' => ['Converse'],
        'birkenstock' => ['Birkenstock'],
        'geox' => ['Geox'],
        'reebok' => ['Reebok'],
        'crocs' => ['CROCS'],
        'asics' => ['Asics'],
        'vans' => ['VANS'],
        'skechers' => ['Skechers'],
        'clinique' => ['CLINIQUE'],
    ];

    /** @return non-empty-list<string>|null */
    public static function names(string $slug): ?array
    {
        return self::BRANDS[$slug] ?? null;
    }

    /** @return array<string,string> */
    public static function slugsByName(): array
    {
        $map = [];
        foreach (self::BRANDS as $slug => $names) {
            foreach ($names as $name) {
                $map[mb_strtolower($name)] = $slug;
            }
        }

        return $map;
    }

    public static function urlFor(?string $name): ?string
    {
        $slug = self::slugsByName()[mb_strtolower(trim((string) $name))] ?? null;

        return $slug ? route('brand.show', ['slug' => $slug]) : null;
    }

    /** @return list<string> */
    public static function populatedSlugs(FeedCategoryTiles $tiles): array
    {
        $slugs = [];
        foreach (self::BRANDS as $slug => $names) {
            if ($tiles->baseActiveQuery()->where('cascade_hidden', false)->whereIn('brand', $names)->exists()) {
                $slugs[] = $slug;
            }
        }

        return $slugs;
    }
}
