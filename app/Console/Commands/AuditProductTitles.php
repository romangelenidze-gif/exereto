<?php

namespace App\Console\Commands;

use App\Models\FeedProduct;
use App\Services\Feeds\FeedEntityLocalizer;
use App\Services\Feeds\FeedVariantGrouper;
use App\Services\Feeds\ModivoProductTitle;
use App\Services\Feeds\ProductSeo;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;

#[Signature('seo:audit-titles {--locale=en : en, ru or ka} {--feed= : Single feed slug} {--examples=2 : Largest duplicate groups per feed (0-5)}')]
#[Description('Compare raw and localized product title duplicates within each visible, in-stock feed without writing changes')]
class AuditProductTitles extends Command
{
    public function handle(FeedEntityLocalizer $localizer, ProductSeo $seo): int
    {
        $locale = $this->option('locale');
        $selected = $this->option('feed');
        if (! in_array($locale, ['en', 'ru', 'ka'], true)
            || ! preg_match('/^[0-5]$/D', (string) $this->option('examples'))) {
            $this->error('Use --locale=en|ru|ka and --examples=0..5.');

            return self::INVALID;
        }

        $feeds = FeedProduct::query()->visible()->where('in_stock', true)
            ->distinct()->orderBy('feed')->pluck('feed')
            ->filter(fn (string $feed): bool => preg_match('/^[a-z0-9-]+$/D', $feed)
                && ($selected === null || $feed === $selected));
        if ($feeds->isEmpty()) {
            $this->error('No matching visible feeds.');

            return self::FAILURE;
        }

        $dictionary = FeedProduct::loadTranslationDictionary($locale, stream: true);
        $totals = [];
        $this->info("Locale={$locale} | feeds={$feeds->count()} | duplicates within each feed");
        foreach ($feeds as $feed) {
            $stats = $this->auditFeed($feed, $locale, $dictionary, $localizer, $seo);
            foreach ($stats as $key => $value) {
                $totals[$key] = ($totals[$key] ?? 0) + $value;
            }
        }
        $this->report('TOTAL', $totals);

        return self::SUCCESS;
    }

    /**
     * @param  array<string, array<string, string>>  $dictionary
     * @return array<string, int>
     */
    private function auditFeed(string $feed, string $locale, array $dictionary, FeedEntityLocalizer $localizer, ProductSeo $seo): array
    {
        $columns = ['id', 'sku', 'feed', 'brand', 'name', 'colour', 'variant_label', 'category_path', 'specs', 'model_code', 'ean'];
        if ($feed === 'modivo') {
            $columns[] = 'deep_link';
        }
        $products = FeedProduct::query()->visible()->where('in_stock', true)->where('feed', $feed)
            ->select($columns)->lazyById(1000);
        $raw = $titles = $first = $second = $models = $eans = [];
        $skipped = 0;
        foreach ($products as $product) {
            if (! preg_match('/^[A-Za-z0-9_.-]+$/D', (string) $product->sku)
                || in_array($product->sku, ['.', '..'], true)) {
                $skipped++;

                continue;
            }

            $name = $this->normalize((string) $product->name);
            $raw[$name] = ($raw[$name] ?? 0) + 1;
            $localized = $localizer->localizeProduct($product, $locale, $dictionary);
            $title = $localized['title'];
            if ($feed === 'modivo') {
                $title = ModivoProductTitle::withModel($title, $product->sku, (string) $product->deep_link);
            }
            $key = $this->normalize($seo->productName($product, $title, $localized['colour']));
            $titles[$key] = ($titles[$key] ?? 0) + 1;
            if ($titles[$key] === 1) {
                $first[$key] = $product->id;
            } elseif ($titles[$key] === 2) {
                $second[$key] = $product->id;
            }
            $model = $this->normalize((string) $product->model_code);
            if (! str_starts_with($model, FeedVariantGrouper::GENERATED_PREFIX)) {
                $this->trackDistinct($models, $key, $model);
            }
            $this->trackDistinct($eans, $key, trim((string) $product->ean));
        }

        $rawDuplicates = array_filter($raw, static fn (int $count): bool => $count > 1);
        $duplicates = array_filter($titles, static fn (int $count): bool => $count > 1);
        $stats = [
            'products' => array_sum($titles), 'skipped' => $skipped,
            'raw_groups' => count($rawDuplicates), 'raw_rows' => array_sum($rawDuplicates),
            'seo_groups' => count($duplicates), 'seo_rows' => array_sum($duplicates),
            'different_models' => count(array_keys($models, true, true)),
            'different_eans' => count(array_keys($eans, true, true)),
        ];
        $this->report($feed, $stats);
        arsort($duplicates);
        foreach (array_slice($duplicates, 0, (int) $this->option('examples'), true) as $key => $count) {
            $label = preg_replace('~https?://\S+~iu', '[url]', (string) $key);
            $label = preg_replace('/\p{C}/u', '', $label);
            $this->line("  count={$count} ids={$first[$key]},{$second[$key]} ".OutputFormatter::escape(mb_substr($label, 0, 100)));
        }

        return $stats;
    }

    private function normalize(string $text): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text)));
    }

    /** @param  array<array-key, string|true>  $seen */
    private function trackDistinct(array &$seen, string $key, string $value): void
    {
        if ($value !== '') {
            $seen[$key] ??= $value;
            if ($seen[$key] !== $value) {
                $seen[$key] = true;
            }
        }
    }

    /** @param  array<string, int>  $stats */
    private function report(string $feed, array $stats): void
    {
        $fields = [];
        foreach ($stats as $key => $value) {
            $fields[] = "{$key}={$value}";
        }
        $this->line($feed.' | '.implode(' ', $fields).sprintf(' seo_pct=%.2f', 100 * $stats['seo_rows'] / max(1, $stats['products'])));
    }
}
