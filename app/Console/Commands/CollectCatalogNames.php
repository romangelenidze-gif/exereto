<?php

namespace App\Console\Commands;

use App\Models\FeedProduct;
use App\Services\Feeds\CatalogModelCandidates;
use App\Services\Feeds\CatalogModelRegistry;
use App\Services\Feeds\CatalogTitleMemory;
use App\Services\Feeds\FeedVariantGrouper;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;

#[Signature('translations:names {--min=2 : Minimum visible products per brand and candidate in the model CSV}
    {--rank : Build a review shortlist from the saved model CSV without rescanning the catalog}
    {--verify : Preview up to 20 unclassified brand and model pairs from the shortlist}
    {--run-free : With --verify, classify one batch on the free pilot and save the decisions}')]
#[Description('Collect, rank or verify model candidates without changing catalog titles')]
class CollectCatalogNames extends Command
{
    private const HEADERS = ['brand', 'candidate', 'products', 'distinct_titles', 'distinct_codes', 'feed_count', 'feeds',
        'code_matches_name', 'editor_retained', 'automatic_retained', 'mixed_review', 'example'];

    public function handle(): int
    {
        if (($this->option('run-free') && ! $this->option('verify'))
            || ($this->option('verify') && ($this->option('rank') || $this->input->hasParameterOption('--min')))) {
            $this->error('Use --verify alone or with --run-free.');

            return self::INVALID;
        }
        if ($this->option('verify')) {
            return $this->verify(app(CatalogModelRegistry::class));
        }
        $minimum = filter_var($this->option('min'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (! $minimum) {
            $this->error('Minimum must be a positive integer.');

            return self::INVALID;
        }

        if ($this->option('rank')) {
            return $this->rank($minimum);
        }

        $names = app(CatalogModelCandidates::class);
        $feeds = $brands = $partitions = [];
        $products = FeedProduct::query()->visible()->where('in_stock', true)
            ->select(['id', 'feed', 'sku', 'brand', 'model_code', 'name', 'colour'])->toBase();
        foreach ($products->lazyById(500)->chunk(500) as $chunk) {
            $keys = [];
            foreach ($chunk as $product) {
                foreach (['ka', 'ru'] as $locale) {
                    $keys[] = CatalogTitleMemory::identity($product->feed, $product->sku, $locale);
                }
            }
            $memory = DB::table('catalog_title_memories')->whereIn('current_key', $keys)
                ->get(['current_key', 'source', 'title', 'status', 'reasons'])->keyBy('current_key');
            foreach ($chunk as $product) {
                $feed = $product->feed;
                $feeds[$feed] ??= ['products' => 0, 'branded' => 0, 'candidates' => 0];
                $feeds[$feed]['products']++;
                $brand = $names->brand((string) $product->brand);
                if ($brand === '') {
                    continue;
                }
                $feeds[$feed]['branded']++;
                $key = mb_strtolower($brand);
                $brands[$key] ??= ['brand' => $brand, 'products' => 0, 'feeds' => [], 'candidates' => 0];
                $brands[$key]['products']++;
                $brands[$key]['feeds'][$feed] = true;
                $title = $names->clean((string) $product->name);
                $code = $names->clean((string) $product->model_code);
                if (str_starts_with($code, FeedVariantGrouper::GENERATED_PREFIX)) {
                    $code = '';
                }
                $model = $names->extract($title, $brand, $code, $product->sku, $names->clean((string) $product->colour));
                if ($model === null) {
                    continue;
                }
                $feeds[$feed]['candidates']++;
                $brands[$key]['candidates']++;
                $evidence = [];
                foreach (['ka', 'ru'] as $locale) {
                    $row = $memory->get(CatalogTitleMemory::identity($feed, $product->sku, $locale));
                    if ($row && $row->source === $product->name && $names->contains($row->title, $model)) {
                        if ($row->status !== 'review' || in_array('mixed', json_decode($row->reasons, true, flags: JSON_THROW_ON_ERROR), true)) {
                            $evidence[$row->status] = true;
                        }
                    }
                }

                // Identical brand/model pairs share a partition, so only one part of the catalog is aggregated in memory.
                $bucket = crc32($key."\t".mb_strtolower($model)) & 63;
                $file = $partitions[$bucket] ??= tmpfile();
                $line = json_encode([$key, $model, $feed, $title, $code, $evidence], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
                if (! $file || fwrite($file, $line) !== strlen($line)) {
                    throw new RuntimeException('Cannot write model statistics.');
                }
            }
        }
        if (! $feeds) {
            $this->error('No visible in-stock products found.');

            return self::FAILURE;
        }

        ksort($feeds);
        foreach ($feeds as $feed => $stats) {
            $this->line("Feed={$feed} Products={$stats['products']} Branded={$stats['branded']} Candidates={$stats['candidates']}");
        }
        $models = $this->csv(self::HEADERS);
        $exported = $distinct = $multipleFeeds = $covered = $multipleTitles = 0;
        $top = [];
        ksort($partitions);
        foreach ($partitions as $file) {
            foreach ($this->groups($file) as $group) {
                $distinct++;
                if ($group['products'] < $minimum) {
                    continue;
                }
                $brand = $brands[$group['brand']]['brand'];
                $count = $group['products'];
                $titles = count($group['titles']);
                $stores = count($group['feeds']);
                $exported++;
                $covered += $count;
                $multipleFeeds += (int) ($stores > 1);
                $multipleTitles += (int) ($titles > 1);
                $this->write($models, [$brand, $group['model'], $count, $titles, count($group['codes']),
                    $stores, implode(',', array_keys($group['feeds'])), $group['matches'], $group['confirmed'],
                    $group['automatic'], $group['review'], $group['example']]);
                $top[] = ['products' => $count, 'titles' => $titles, 'feeds' => $stores, 'brand' => $brand, 'model' => $group['model'],
                    'editor_retained' => $group['confirmed'], 'mixed_review' => $group['review']];
                if (count($top) > 20) {
                    rsort($top);
                    $top = array_slice($top, 0, 10);
                }
            }
            fclose($file);
        }

        $directory = $this->csv(['brand', 'products', 'feed_count', 'feeds', 'products_with_candidate']);
        ksort($brands);
        foreach ($brands as $row) {
            $this->write($directory, [$row['brand'], $row['products'], count($row['feeds']), implode(',', array_keys($row['feeds'])), $row['candidates']]);
        }
        $disk = Storage::disk('local');
        foreach (['brands' => $directory, 'models' => $models] as $name => $stream) {
            $path = "translations/catalog-{$name}.csv";
            if (! rewind($stream) || ! $disk->put($path, $stream)) {
                throw new RuntimeException("Cannot export {$path}.");
            }
            fclose($stream);
            $this->line($disk->path($path));
        }
        rsort($top);
        foreach (array_slice($top, 0, 10) as $sample) {
            $this->line(json_encode($sample, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), null, OutputInterface::OUTPUT_RAW);
        }
        $this->info('Feeds='.count($feeds).' Products='.array_sum(array_column($feeds, 'products')).' Brands='.count($brands)
            ." DistinctPairs={$distinct} Exported={$exported} MultiFeed={$multipleFeeds} MultiTitle={$multipleTitles} CoveredProducts={$covered} Requests=0");

        return self::SUCCESS;
    }

    private function verify(CatalogModelRegistry $registry): int
    {
        $lock = Cache::lock('translations:pilot:ka-v2', 600);
        if (! $lock->get()) {
            $this->error('Another translation pilot is running.');

            return self::FAILURE;
        }
        try {
            $input = Storage::disk('local')->readStream('translations/catalog-models-review.csv');
            if (! $input) {
                $this->error('Run translations:names --rank first.');

                return self::FAILURE;
            }
            $batch = $registry->pending($this->modelRows($input));
            $run = $batch && $this->option('run-free');
            $rows = $run ? $registry->verify($batch) : $batch;
            foreach ($rows as $row) {
                $this->line(json_encode(array_intersect_key($row, array_flip(['brand', 'candidate', 'decision', 'example'])),
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), null, OutputInterface::OUTPUT_RAW);
            }
            $this->info('Pairs='.count($rows).' Requests='.(int) $run.' Saved='.($run ? count($rows) : 0)
                .' Decisions='.json_encode(array_count_values(array_column($rows, 'decision')), JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (RuntimeException|\JsonException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        } finally {
            if (isset($input) && is_resource($input)) {
                fclose($input);
            }
            $lock->release();
        }
    }

    private function rank(int $minimum): int
    {
        $disk = Storage::disk('local');
        $input = $disk->readStream('translations/catalog-models.csv');
        if (! $input) {
            $this->error('Run translations:names first.');

            return self::FAILURE;
        }
        $brands = [];
        $mixed = 0;
        foreach ($this->modelRows($input) as $row) {
            $brands[mb_strtolower($row['candidate'])][mb_strtolower($row['brand'])] = true;
            $mixed += $row['mixed_review'];
        }

        $counts = ['BrandPart' => 0, 'Shared' => 0, 'LowDiversity' => 0, 'SingleFeed' => 0];
        $ranked = [];
        foreach ($this->modelRows($input) as $row) {
            $model = $row['candidate'];
            if (preg_match('~(?<![\pL\pN])'.preg_quote($model, '~').'(?![\pL\pN])~iu', $row['brand'])) {
                $counts['BrandPart']++;
            } elseif (count($brands[mb_strtolower($model)]) > 1) {
                $counts['Shared']++;
            } elseif ($row['products'] < $minimum || $row['distinct_titles'] < 2) {
                $counts['LowDiversity']++;
            } elseif ($row['feed_count'] < 2 && ! $row['editor_retained'] && ! $row['code_matches_name'] && ! $row['mixed_review']) {
                $counts['SingleFeed']++;
            } else {
                $ranked[] = $row;
            }
        }
        fclose($input);
        unset($brands);
        usort($ranked, static function (array $a, array $b): int {
            foreach (['mixed_review', 'editor_retained', 'feed_count', 'code_matches_name', 'distinct_titles', 'products'] as $field) {
                if ($a[$field] !== $b[$field]) {
                    return $b[$field] <=> $a[$field];
                }
            }

            return [$a['brand'], $a['candidate']] <=> [$b['brand'], $b['candidate']];
        });

        $output = $this->csv(self::HEADERS);
        foreach ($ranked as $row) {
            $this->write($output, array_values($row));
        }
        $path = 'translations/catalog-models-review.csv';
        if (! rewind($output) || ! $disk->put($path, $output)) {
            throw new RuntimeException("Cannot export {$path}.");
        }
        fclose($output);
        $this->line($disk->path($path));
        foreach (array_slice($ranked, 0, 10) as $row) {
            $sample = array_intersect_key($row, array_flip(['brand', 'candidate', 'products', 'distinct_titles', 'feed_count', 'mixed_review']));
            $this->line(json_encode($sample, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), null, OutputInterface::OUTPUT_RAW);
        }
        $this->info('Pairs='.(count($ranked) + array_sum($counts)).' Shortlisted='.count($ranked)
            .' MixedProducts='.array_sum(array_column($ranked, 'mixed_review'))."/{$mixed} Excluded=".json_encode($counts, JSON_THROW_ON_ERROR).' Requests=0');

        return self::SUCCESS;
    }

    /**
     * @param  resource  $input
     * @return \Generator<int,array<string,string|int>>
     */
    private function modelRows($input): \Generator
    {
        if (! rewind($input) || fread($input, 3) !== "\xEF\xBB\xBF" || fgetcsv($input, 0, ';', '"', '') !== self::HEADERS) {
            throw new RuntimeException('Unexpected catalog model CSV format. Run translations:names again.');
        }
        while (($fields = fgetcsv($input, 0, ';', '"', '')) !== false) {
            if (count($fields) !== count(self::HEADERS) || trim($fields[0]) === '' || trim($fields[1]) === '') {
                throw new RuntimeException('Invalid catalog model CSV row.');
            }
            $row = array_combine(self::HEADERS, $fields);
            foreach (['products', 'distinct_titles', 'distinct_codes', 'feed_count', 'code_matches_name', 'editor_retained', 'automatic_retained', 'mixed_review'] as $field) {
                if (! ctype_digit($row[$field])) {
                    throw new RuntimeException("Invalid count for {$field}.");
                }
                $row[$field] = (int) $row[$field];
            }
            yield $row;
        }
        if (! feof($input)) {
            throw new RuntimeException('Cannot read catalog model CSV.');
        }
    }

    /**
     * @param  resource  $file
     * @return \Generator<int,array<string,mixed>>
     */
    private function groups($file): \Generator
    {
        rewind($file);
        $groups = [];
        while (($line = fgets($file)) !== false) {
            [$brand, $model, $feed, $title, $code, $evidence] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            $key = $brand."\t".mb_strtolower($model);
            $groups[$key] ??= ['brand' => $brand, 'model' => $model, 'example' => $title, 'products' => 0,
                'matches' => 0, 'confirmed' => 0, 'automatic' => 0, 'review' => 0, 'titles' => [], 'codes' => [], 'feeds' => []];
            $groups[$key]['products']++;
            $groups[$key]['feeds'][$feed] = true;
            $groups[$key]['titles'][mb_strtolower($title)] = true;
            if ($code !== '') {
                $groups[$key]['codes'][mb_strtolower($code)] = true;
                $groups[$key]['matches'] += (int) (mb_strtolower($code) === mb_strtolower($model));
            }
            foreach (['confirmed', 'automatic', 'review'] as $status) {
                $groups[$key][$status] += (int) isset($evidence[$status]);
            }
        }
        if (! feof($file)) {
            throw new RuntimeException('Cannot read model statistics.');
        }
        yield from array_values($groups);
    }

    /**
     * @param  list<string>  $headers
     * @return resource
     */
    private function csv(array $headers)
    {
        $stream = tmpfile();
        if (! $stream || fwrite($stream, "\xEF\xBB\xBF") !== 3) {
            throw new RuntimeException('Cannot initialize CSV.');
        }
        $this->write($stream, $headers);

        return $stream;
    }

    /**
     * @param  resource  $stream
     * @param  list<string|int>  $fields
     */
    private function write($stream, array $fields): void
    {
        foreach ($fields as &$value) {
            if (is_string($value) && preg_match('/^\s*[=+@-]/u', $value)) {
                $value = "'".$value;
            }
        }
        if (fputcsv($stream, $fields, ';', '"', '') === false) {
            throw new RuntimeException('Cannot write CSV.');
        }
    }
}
