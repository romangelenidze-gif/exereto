<?php

namespace App\Console\Commands;

use App\Services\Feeds\AwinFeedImporter;
use App\Services\Feeds\FeedCsvReader;
use App\Services\Feeds\FeedImportGatekeeper;
use App\Services\Feeds\FeedSource;
use App\Services\Feeds\FeedText;
use App\Services\Feeds\LinkwiseRowMapper;
use App\Services\Feeds\LinkwiseVariantMerger;
use Generator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CompareFeedSearchText extends Command
{
    protected $signature = 'feeds:compare-search-text {feed*}';

    protected $description = 'Сравнить поисковый текст Linkwise с БД и проверить зависимость от порядка строк без записи';

    public function handle(FeedSource $source, FeedCsvReader $reader, FeedImportGatekeeper $gatekeeper): int
    {
        $feeds = config('feeds.feeds', []);
        foreach (array_unique($this->argument('feed')) as $feed) {
            $config = $feeds[$feed] ?? [];
            if (strtolower($config['network'] ?? '') !== 'linkwise' || empty($config['url']) || empty($config['enabled'])
                || ! ($config['merge_variants'] ?? true) || ! config("feed_rules.stores.{$feed}.enabled", true)) {
                $this->error('Нужен включённый фид Linkwise с объединением вариантов.');

                return self::INVALID;
            }

            $counts = $source->withFile($config['url'], function (string $path) use ($feed, $config, $reader, $gatekeeper): array {
                $rows = fn (): Generator => $reader->rows($path, 'linkwise');
                $normal = $this->simulate($rows, $feed, $config, $gatekeeper);
                $reordered = $this->simulate(fn (): Generator => $this->reordered($rows()), $feed, $config, $gatekeeper);
                if ($normal === []) {
                    throw new \RuntimeException('Нет строк для сравнения.');
                }

                $common = 0;
                $legacy = 0;
                $current = 0;
                $changedFormat = 0;
                foreach ($normal as $sku => [$old, $new]) {
                    $changedFormat += (int) ($old !== $new);
                    if (isset($reordered[$sku])) {
                        $common++;
                        $legacy += (int) ($old !== $reordered[$sku][0]);
                        $current += (int) ($new !== $reordered[$sku][1]);
                    }
                }
                $keyChanges = count($normal) + count($reordered) - 2 * $common;
                unset($reordered);

                $matched = 0;
                $dbOldOnly = 0;
                $dbNewOnly = 0;
                $dbNeither = 0;
                $dbMissing = 0;
                $products = DB::table('feed_products')->where('feed', $feed)->where('is_active', true)
                    ->where('cascade_hidden', false)->select('id', 'sku', 'search_text')->lazyById(1000);
                foreach ($products as $product) {
                    if (! isset($normal[$product->sku])) {
                        $dbMissing++;

                        continue;
                    }
                    $matched++;
                    [$old, $new] = $normal[$product->sku];
                    $stored = self::digest($product->search_text);
                    $dbOldOnly += (int) ($stored === $old && $old !== $new);
                    $dbNewOnly += (int) ($stored === $new && $old !== $new);
                    $dbNeither += (int) ($stored !== $old && $stored !== $new);
                }

                return compact('common', 'keyChanges', 'legacy', 'current', 'changedFormat', 'matched',
                    'dbOldOnly', 'dbNewOnly', 'dbNeither', 'dbMissing');
            });
            $this->line($feed.' '.json_encode($counts, JSON_THROW_ON_ERROR));
        }

        return self::SUCCESS;
    }

    /**
     * @return array<int|string,array{string,string}>
     */
    private function simulate(callable $rows, string $feed, array $config, FeedImportGatekeeper $gatekeeper): array
    {
        $merger = new LinkwiseVariantMerger($feed, $gatekeeper);
        $result = [];
        $now = now()->toDateTimeString();
        if ($feed === 'notos') {
            $merger->prepareNotosSkus($rows(), $config, $now);
        }
        foreach ($rows() as $raw) {
            $row = AwinFeedImporter::mapRow($raw, $feed, $config, $now, $gatekeeper);
            if ($row === null) {
                continue;
            }
            // Before 465f767 the final accepted row supplied the merged search text.
            $merged = $merger->merge($row, LinkwiseRowMapper::rawSku($raw));
            $result[$merged['sku']] = [self::digest($row['search_text']), self::digest($merged['search_text'])];
        }

        return $result;
    }

    private static function digest(string $text): string
    {
        return hash('sha256', FeedText::normalize($text), true);
    }

    /** Reverse bounded batches, preserving all rows including the final partial batch. */
    private function reordered(Generator $rows): Generator
    {
        $batch = [];
        foreach ($rows as $row) {
            $batch[] = $row;
            if (count($batch) === 500) {
                yield from array_reverse($batch);
                $batch = [];
            }
        }
        yield from array_reverse($batch);
    }
}
