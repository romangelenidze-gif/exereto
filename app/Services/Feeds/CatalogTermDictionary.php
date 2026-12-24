<?php

namespace App\Services\Feeds;

use App\Models\EntityTranslation;
use App\Models\FeedProduct;
use Illuminate\Support\Facades\DB;

final class CatalogTermDictionary
{
    public const TYPE = 'title_term';

    /** Georgian draft terminology. Only entries reaching the inventory threshold are imported. */
    public const TERMS = [
        'full zip hoodie' => 'ჰუდი მთელ სიგრძეზე ელვაშესაკრავით',
        'zip hoodie' => 'ჰუდი ელვაშესაკრავით',
        'full zip' => 'მთელ სიგრძეზე ელვაშესაკრავით',
        'heart logo t-shirt' => 'მაისური გულის ფორმის ლოგოთი',
        'heart logo sweatshirt' => 'სვიტშოტი გულის ფორმის ლოგოთი',
        'heart patch t-shirt' => 'მაისური გულის ფორმის აპლიკაციით',
        'graphic t-shirt' => 'მაისური პრინტით',
        'polo shirt' => 'პოლოს მაისური',
        'bomber jacket' => 'ბომბერის ტიპის ქურთუკი',
        'leather wallet' => 'ტყავის საფულე',
        'running shoes' => 'სარბენი ფეხსაცმელი',
        'hiking shoes' => 'სალაშქრო ფეხსაცმელი',
        'tennis shoes' => 'ჩოგბურთის ფეხსაცმელი',
        'golf shoes' => 'გოლფის ფეხსაცმელი',
        'indoor shoes' => 'დარბაზის ფეხსაცმელი',
        'elastic lace shoes' => 'ფეხსაცმელი ელასტიკური თასმებით',
        'elastic laces shoes' => 'ფეხსაცმელი ელასტიკური თასმებით',
        'graphic tee' => 'მაისური პრინტით',
        'long sleeve tee' => 'გრძელმკლავიანი მაისური',
        'training tee' => 'სავარჯიშო მაისური',
        'logo tee' => 'მაისური ლოგოთი',
        'logo hoodie' => 'ჰუდი ლოგოთი',
        'small logo hoodie' => 'ჰუდი პატარა ლოგოთი',
        'loose hoodie' => 'თავისუფალი ჭრის ჰუდი',
        'fleece hoodie' => 'ფლისის ჰუდი',
        'crew socks' => 'საშუალო სიგრძის წინდები',
        'ankle socks' => 'კოჭამდე წინდები',
        'track pants' => 'სპორტული შარვალი',
        'sweat pants' => 'სპორტული შარვალი',
        'training pants' => 'სავარჯიშო შარვალი',
        'training shorts' => 'სავარჯიშო შორტი',
        'swim shorts' => 'საცურაო შორტი',
        'training jacket' => 'სავარჯიშო ქურთუკი',
        'track jacket' => 'სპორტული ქურთუკი',
        'home jersey' => 'საშინაო ფორმის მაისური',
        'away jersey' => 'გასვლითი ფორმის მაისური',
        'training jersey' => 'სავარჯიშო მაისური',
        'football boots' => 'ფეხბურთის ბუცები',
        'ankle boots' => 'კოჭამდე ჩექმები',
        'hoodie' => 'ჰუდი', 'sweatshirt' => 'სვიტშოტი', 't-shirt' => 'მაისური',
        'tee' => 'მაისური', 'shirt' => 'პერანგი', 'jacket' => 'ქურთუკი',
        'sweater' => 'სვიტერი', 'cardigan' => 'კარდიგანი', 'shorts' => 'შორტი',
        'trousers' => 'შარვალი', 'jeans' => 'ჯინსი', 'leggings' => 'ლეგინსები',
        'skirt' => 'ქვედაბოლო', 'dress' => 'კაბა', 'socks' => 'წინდები',
        'shoes' => 'ფეხსაცმელი', 'sneakers' => 'სპორტული ფეხსაცმელი',
        'sandals' => 'სანდლები', 'backpack' => 'ზურგჩანთა', 'wallet' => 'საფულე',
    ];

    private function identifiers(FeedProduct $product): string
    {
        $parts = [];
        foreach ([$product->brand, $product->model_code, $product->sku] as $value) {
            $value = trim((string) $value);
            if ($value !== '' && ! str_starts_with($value, FeedVariantGrouper::GENERATED_PREFIX)) {
                $parts[] = preg_quote($value, '~');
            }
        }
        usort($parts, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $parts ? '(?<![\pL\pN])(?:'.implode('|', $parts).')(?![\pL\pN])' : '(?!)';
    }

    private function normalize(string $text): string
    {
        $text = preg_replace('/(?<!\pL)full[\s‐‑–-]+zip(?!\pL)/iu', 'full zip', $text);

        return EntityTranslation::normalizeKey($text);
    }

    public function description(FeedProduct $product): string
    {
        $source = html_entity_decode($product->name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $source = preg_replace('~'.$this->identifiers($product).'~iu', ' | ', $source);

        return $this->normalize(preg_replace("/[^\pL\pM\pN\s’'-]+/u", ' | ', str_replace(['‐', '‑', '–'], '-', $source)));
    }

    /** @param array<string,int> $terms */
    public function install(array $terms): int
    {
        $rows = [];
        foreach (array_intersect_key(self::TERMS, $terms) as $source => $translation) {
            $rows[] = [
                'entity_type' => self::TYPE, 'source_hash' => EntityTranslation::hash($source),
                'source_text' => $source, 'text_ka' => $translation, 'created_at' => now(), 'updated_at' => now(),
            ];
        }

        return $rows ? DB::table('entity_translations')->insertOrIgnore($rows) : 0;
    }

    /** @param array<string,string> $terms */
    public function completeTitle(FeedProduct $product, string $title, string $locale, array $terms): ?string
    {
        return $this->assessTitle($product, $title, $locale, $terms)['title'] ?? null;
    }

    /**
     * @param  array<string,string>  $terms
     * @return array{reason:string,title?:string,phrase?:string}
     */
    public function assessTitle(FeedProduct $product, string $title, string $locale, array $terms): array
    {
        $script = match ($locale) {
            'ka' => '\p{Georgian}',
            'ru' => '\p{Cyrillic}',
            default => null,
        };
        if ($script === null) {
            return ['reason' => 'unsupported_locale'];
        }

        $source = html_entity_decode($product->name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $brand = trim((string) $product->brand);
        $brandPattern = '~(?<![\pL\pN])'.preg_quote($brand, '~').'(?![\pL\pN])~iu';
        $brandCount = $brand === '' ? 0 : preg_match_all($brandPattern, $title);
        if ($brandCount > 1 && ($brandCount !== 2 || preg_match_all($brandPattern, $source) !== 2)) {
            return ['reason' => 'duplicate_brand'];
        }
        $identifiers = '~'.$this->identifiers($product).'|\d+(?:[.,]\d+)?~iu';
        preg_match_all($identifiers, $source, $original);
        preg_match_all($identifiers, $title, $current);
        if ($original[0] !== $current[0]) {
            return ['reason' => 'changed_identifiers'];
        }
        if ($brandCount === 2) {
            return ['reason' => 'repeated_source_brand'];
        }

        // Only one whole untranslated phrase may remain outside protected identifiers.
        $masked = preg_replace_callback($identifiers, static fn (array $match): string => str_repeat('|', strlen($match[0])), $title);
        $pattern = '~[\p{Latin}\p{Greek}]+(?:[\s‐‑–-]+[\p{Latin}\p{Greek}]+)*~u';
        $count = preg_match_all($pattern, $masked, $matches, PREG_OFFSET_CAPTURE);
        if ($count !== 1) {
            return ['reason' => $count === 0 ? 'no_latin_or_greek' : 'multiple_fragments'];
        }
        [$phrase, $offset] = $matches[0][0];
        $key = $this->normalize(str_replace(['‐', '‑', '–'], '-', $phrase));
        $translation = $terms[$key] ?? ApparelGlossary::compose($key, $locale, $terms);
        if (! $translation) {
            return ['reason' => 'missing_phrase', 'phrase' => $key];
        }
        if (! preg_match('~['.$script.']~u', $translation)
            || ! in_array($key, TitlePhraseCoverage::terms($this->description($product)), true)) {
            return ['reason' => 'invalid_term_or_source'];
        }

        $candidate = substr_replace($title, $translation, $offset, strlen($phrase));
        if ($locale === 'ru') {
            $candidate = RussianTitleAgreement::apply($candidate, substr_replace($masked, str_repeat('|', strlen($translation)), $offset, strlen($phrase)), $translation);
            if ($candidate === null) {
                return ['reason' => 'agreement'];
            }
        }
        preg_match_all($identifiers, $candidate, $result);
        $remaining = preg_replace($identifiers, ' ', $candidate);
        if ($original[0] !== $result[0] || preg_match('~(?!'.$script.')\p{L}|[/<>]~u', $remaining)) {
            return ['reason' => 'unsafe_result'];
        }

        return ['reason' => 'candidate', 'title' => $candidate];
    }

    public function draft(FeedProduct $product, string $title, string $locale = 'ka'): string
    {
        if (! in_array($locale, ['ka', 'ru'], true)) {
            return $title;
        }
        $sources = TitlePhraseCoverage::terms($this->description($product));
        $phrases = array_map(EntityTranslation::hash(...), $sources);
        if (! $phrases) {
            return $title;
        }

        $terms = DB::table('entity_translations')->where('entity_type', self::TYPE)
            ->whereIn('source_hash', $phrases)->whereNotNull('text_'.$locale)
            ->pluck('text_'.$locale, 'source_text')->filter()->all();
        if (! $terms) {
            return $title;
        }

        foreach ($sources as $source) {
            if (! isset($terms[$source])) {
                $translation = ApparelGlossary::compose($source, $locale, $terms);
                if ($translation !== null) {
                    $terms[$source] = $translation;
                }
            }
        }

        $patterns = [];
        foreach (array_keys($terms) as $source) {
            $pattern = strtr(preg_quote($source, '~'), [
                'α' => '[αά]', 'ε' => '[εέ]', 'η' => '[ηή]', 'ι' => '[ιίϊΐ]',
                'ο' => '[οό]', 'υ' => '[υύϋΰ]', 'ω' => '[ωώ]', 'σ' => '[σς]',
            ]);
            $patterns[] = str_replace(['full zip', ' '], ['full[\s‐‑–-]+zip', '\s+'], $pattern);
        }
        usort($patterns, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $pattern = '~'.$this->identifiers($product).'(*SKIP)(*F)|(?<![\pL\pN-])(?:'.implode('|', $patterns).')(?![\pL\pN-])~iu';

        return preg_replace_callback($pattern, fn (array $match): string => $terms[$this->normalize($match[0])] ?? $match[0], $title);
    }
}
