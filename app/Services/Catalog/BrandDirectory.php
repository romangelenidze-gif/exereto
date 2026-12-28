<?php

namespace App\Services\Catalog;

use App\Services\FeedCategoryTiles;

final class BrandDirectory
{
    /** @var array<string, non-empty-list<string>> First name is the display label. */
    private const BRANDS = [
        'adidas' => ['Adidas', 'adidas'],
        'apple' => ['Apple', 'APPLE'],
        'gucci' => ['Gucci', 'GUCCI'],
        'jordan' => ['Jordan'],
        'jordan-oral-care' => ['Jordan Oral Care'],
        'lego' => ['LEGO', 'LEGO toys'],
        'michael-kors' => ['Michael Kors', 'MICHAEL KORS'],
        'prada' => ['Prada', 'PRADA'],
        'salomon' => ['Salomon'],
        'the-north-face' => ['The North Face', 'THE NORTH FACE'],
        'ugg' => ['UGG'],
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
        'energiers' => ['Energiers'],
        'united-colors-of-benetton' => ['United Colors Of Benetton'],
        'marc-o-polo' => ["Marc O'Polo", 'Marc O’Polo'],
        'armani-exchange' => ['Armani Exchange'],
        'nyx-professional-makeup' => ['NYX PROFESSIONAL MAKEUP'],
        'gant' => ['Gant'],
        'ovs-kids' => ['OVS KIDS'],
        'mac-cosmetics' => ['MAC Cosmetics', 'MAC'],
        'dior' => ['DIOR'],
        'polo-ralph-lauren' => ['Polo Ralph Lauren'],
        'allsaints' => ['AllSaints'],
        'lasocki' => ['Lasocki'],
        'twinset' => ['TWINSET'],
        'pinko' => ['PINKO'],
        'patrizia-pepe' => ['Patrizia Pepe'],
        'karl-lagerfeld' => ['KARL LAGERFELD'],
        'michael-michael-kors' => ['MICHAEL Michael Kors'],
        'lauren-ralph-lauren' => ['LAUREN RALPH LAUREN'],
        'mayoral' => ['Mayoral'],
        'estee-lauder' => ['ESTÉE LAUDER', 'Estee Lauder'],
        'bobbi-brown' => ['BOBBI BROWN'],
        'clarins' => ['CLARINS'],
        'lancome' => ['LANCÔME', 'Lancome'],
        'beverly-hills-polo-club' => ['Beverly Hills Polo Club'],
        'guerlain' => ['GUERLAIN'],
        'seventeen' => ['SEVENTEEN'],
        'shiseido' => ['SHISEIDO'],
        'g-star' => ['G-STAR'],
        'hugo' => ['HUGO'],
        'liu-jo' => ['Liu Jo'],
        'pupa-milano' => ['PUPA MILANO'],
        'nine-west' => ['NINE WEST'],
        'loreal-paris' => ['L’Oréal Paris', "L'Oréal Paris", "L'Oreal Paris", 'L’Oreal Paris'],
        'jack-jones' => ['Jack & Jones'],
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
