<?php

namespace App\Console\Commands;

use App\Models\FeedProduct;
use App\Services\Feeds\FeedEntityLocalizer;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;

#[Signature('translations:audit {--locale=ka} {--feed=} {--examples=2 : Examples per feed (0-5)}')]
#[Description('Read-only audit of localized catalog titles and search translation differences')]
class AuditTranslationQuality extends Command
{
    private const SCRIPTS = ['ka' => '/\p{Georgian}/u', 'ru' => '/\p{Cyrillic}/u', 'en' => '/\p{Latin}/u'];

    public function handle(FeedEntityLocalizer $localizer): int
    {
        $locale = $this->option('locale');
        $feed = $this->option('feed');
        if (! isset(self::SCRIPTS[$locale]) || ! preg_match('/^[0-5]$/D', (string) $this->option('examples'))
            || ($feed !== null && ! preg_match('/^[a-z0-9_-]+$/D', $feed))) {
            $this->error('Use --locale=ka|ru|en, --examples=0..5 and an optional feed slug.');

            return self::INVALID;
        }

        $catalog = FeedProduct::query()->visible()->where('in_stock', true);
        if ($feed !== null) {
            $catalog->where('feed', $feed);
        }
        $feeds = (clone $catalog)->distinct()->orderBy('feed')->pluck('feed');
        if ($feeds->isEmpty()) {
            $this->error('No visible in-stock products found.');

            return self::FAILURE;
        }

        $dictionary = FeedProduct::loadTranslationDictionary($locale, stream: true);
        $this->info("Locale={$locale} feeds={$feeds->count()} | Signals for review, not confirmed errors.");
        $total = [];
        $seen = [];
        $characters = 0;
        foreach ($feeds as $slug) {
            $stats = ['products' => 0, 'greek' => 0, 'missing_script' => 0, 'mixed' => 0, 'search_diff' => 0, 'review' => 0];
            $terms = $examples = [];
            $products = (clone $catalog)->where('feed', $slug)
                ->select(['id', 'feed', 'name', 'brand', 'model_code', 'sku', 'category_id', 'colour', 'specs', 'category_path'])
                ->lazyById(500);
            foreach ($products as $product) {
                $stats['products']++;
                $raw = (string) $product->name;
                $title = $localizer->localizeProduct($product, $locale, $dictionary)['title'];
                $indexed = FeedEntityLocalizer::translateTextWithDictionary(trim($raw), $locale, $dictionary);
                $description = $this->withoutIdentifiers($title, $product);
                $target = preg_match(self::SCRIPTS[$locale], $description);
                $latin = preg_match_all('/(?<![\pL\pN-])[a-z]{3,}(?:-[a-z]+)*(?![\pL\pN-])/iu', $description, $matches);
                $signals = [
                    'greek' => FeedEntityLocalizer::containsGreek($description),
                    'missing_script' => ! $target && (bool) preg_match('/\pL/u', $description),
                    'mixed' => $target && ($locale === 'en' ? preg_match('/[\p{Georgian}\p{Cyrillic}]/u', $description) : $latin > 0),
                    'search_diff' => trim($title) !== trim($indexed),
                ];
                $flags = array_keys(array_filter($signals));
                if ($flags === []) {
                    continue;
                }
                $stats['review']++;
                foreach ($flags as $flag) {
                    $stats[$flag]++;
                }
                if ($locale !== 'en') {
                    foreach (array_unique(array_map('strtolower', $matches[0])) as $word) {
                        $terms[$word] = ($terms[$word] ?? 0) + 1;
                    }
                }
                $key = hash('sha256', serialize([$raw, $product->brand, $product->category_id, $product->model_code]), true);
                if (! isset($seen[$key])) {
                    $seen[$key] = true;
                    $characters += mb_strlen($raw);
                }
                if ($this->option('examples') !== '0') {
                    $priority = match (true) {
                        $signals['search_diff'] => 0,
                        $signals['greek'] => 1,
                        $signals['missing_script'] => 2,
                        default => 3,
                    };
                    $examples[$priority] ??= $product->id.' '.implode(',', $flags).' | '.$this->excerpt($raw).' => '.$this->excerpt($title)
                        .($signals['search_diff'] ? ' | search: '.$this->excerpt($indexed) : '');
                }
            }
            foreach ($stats as $name => $count) {
                $total[$name] = ($total[$name] ?? 0) + $count;
            }
            $this->report($slug, $stats);
            arsort($terms);
            if ($terms !== []) {
                $this->line('  Latin words: '.json_encode(array_slice($terms, 0, 10, true)));
            }
            ksort($examples);
            foreach (array_slice($examples, 0, (int) $this->option('examples')) as $example) {
                $this->line('  '.OutputFormatter::escape($example));
            }
        }
        $this->report('TOTAL', $total);
        $this->line('Unique review inputs='.count($seen).' source characters='.$characters);

        return self::SUCCESS;
    }

    private function withoutIdentifiers(string $title, FeedProduct $product): string
    {
        foreach ([$product->brand, $product->sku, $product->model_code] as $identifier) {
            $value = trim((string) $identifier);
            if ($value !== '') {
                $title = preg_replace('~(?<![\pL\pN])'.preg_quote($value, '~').'(?![\pL\pN])~iu', ' ', $title);
            }
        }

        return $title;
    }

    private function excerpt(string $text): string
    {
        $text = preg_replace('~https?://\S+~iu', '[url]', $text);

        return mb_substr(preg_replace('/\pC/u', ' ', $text), 0, 140);
    }

    /** @param array<string,int> $stats */
    private function report(string $label, array $stats): void
    {
        $fields = [];
        foreach ($stats as $name => $count) {
            $fields[] = $name.'='.$count;
        }
        $this->line($label.' | '.implode(' ', $fields));
    }
}
