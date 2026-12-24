<?php

namespace App\Services\Feeds;

final class ApparelGlossary
{
    private const TOPS = 't-shirt shirt sweatshirt sweater cardigan dress';

    private const CLOTHING = self::TOPS.' hoodie jacket blazer trousers jeans shorts skirt scarf socks coat vest';

    private const LEATHER = 'jacket blazer trousers shorts skirt coat vest bag wallet backpack belt shoes sneakers loafers sandals';

    /** Modifier => allowed product types, Georgian template, Russian template. */
    private const MODIFIERS = [
        'cotton' => [self::CLOTHING, 'ბამბის %s', 'хлопков%s %s'],
        'organic cotton' => [self::CLOTHING, 'ორგანული ბამბის %s', '%s из органического хлопка'],
        'linen' => [self::CLOTHING, 'სელის %s', 'льнян%s %s'],
        'wool' => [self::CLOTHING, 'შალის %s', 'шерстян%s %s'],
        'wool blend' => [self::CLOTHING, 'შალის ნარევის %s', '%s с добавлением шерсти'],
        'cashmere' => [self::CLOTHING, 'ქაშმირის %s', 'кашемиров%s %s'],
        'knitted' => [self::CLOTHING, 'ნაქსოვი %s', 'вязан%s %s'],
        'denim' => ['shirt jacket dress skirt shorts vest', 'ჯინსის %s', 'джинсов%s %s'],
        'leather' => [self::LEATHER, 'ტყავის %s', 'кожан%s %s'],
        'suede' => [self::LEATHER, 'ზამშის %s', 'замшев%s %s'],
        'logo' => [self::CLOTHING.' sneakers bag backpack wallet belt', '%s ლოგოთი', '%s с логотипом'],
        'embroidered logo' => [self::CLOTHING.' bag backpack', '%s ამოქარგული ლოგოთი', '%s с вышитым логотипом'],
        'oversized' => [self::CLOTHING.' sneakers', 'ოვერსაიზ %s', '%s оверсайз'],
        'hooded' => ['jacket coat sweatshirt vest', 'კაპიუშონიანი %s', '%s с капюшоном'],
        'crew neck' => [self::TOPS, '%s მრგვალი საყელოთი', '%s с круглым вырезом'],
        'v neck' => [self::TOPS, '%s სოლისებრი ჭრილით', '%s с треугольным вырезом'],
        'long sleeve' => [self::TOPS, 'გრძელმკლავიანი %s', '%s с длинными рукавами'],
        'short sleeve' => [self::TOPS, 'მოკლემკლავიანი %s', '%s с короткими рукавами'],
        'single breasted' => ['coat blazer jacket', 'ერთბორტიანი %s', 'однобортн%s %s'],
        'double breasted' => ['coat blazer jacket', 'ორბორტიანი %s', 'двубортн%s %s'],
        'slim' => ['jeans trousers shirt blazer', 'ვიწრო ჭრის %s', '%s узкого кроя'],
        'regular tapered' => ['jeans trousers', 'სტანდარტული ჭრის, ბოლოში შევიწროებული %s', '%s стандартного кроя, зауженные книзу'],
    ];

    /** @param array<string,string> $terms */
    public static function compose(string $phrase, string $locale, array $terms): ?string
    {
        $split = strrpos($phrase, ' ');
        if ($split === false) {
            return null;
        }
        $noun = substr($phrase, $split + 1);
        $prefix = str_replace('-', ' ', substr($phrase, 0, $split));
        $modifier = match ($prefix) {
            'crewneck', 'round neck' => 'crew neck',
            'long sleeved' => 'long sleeve',
            'short sleeved' => 'short sleeve',
            'slim fit' => 'slim',
            'oversize' => 'oversized',
            default => $prefix,
        };
        $rule = self::MODIFIERS[$modifier] ?? null;
        if (! $rule || ! isset($terms[$noun]) || ! in_array($noun, explode(' ', $rule[0]), true)) {
            return null;
        }

        $base = $terms[$noun];
        if ($locale === 'ka') {
            return sprintf($rule[1], $base);
        }
        if (substr_count($rule[2], '%s') === 1) {
            return sprintf($rule[2], $base);
        }
        $ending = match (RussianTitleAgreement::nounForm($base)) {
            'm' => $modifier === 'wool' ? 'ой' : 'ый',
            'f' => 'ая',
            'n' => 'ое',
            'p' => 'ые',
            default => null,
        };

        return $ending === null ? null : sprintf($rule[2], $ending, $base);
    }
}
