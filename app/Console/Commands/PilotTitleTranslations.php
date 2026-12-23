<?php

namespace App\Console\Commands;

use App\Models\FeedProduct;
use App\Services\Feeds\CatalogTitleTranslator;
use App\Services\Feeds\FeedEntityLocalizer;
use App\Services\Feeds\FeedVariantGrouper;
use App\Services\Feeds\TranslationPilotQuota;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use SplPriorityQueue;
use Symfony\Component\Console\Formatter\OutputFormatter;

#[Signature('translations:pilot {--run-free : Confirm Free Tier for GEMINI_FREE_API_KEY or the configured GEMINI_API_KEY} {--batches=1 : Maximum new requests (1-25)} {--show : Print new batches or the last saved batch when offline}')]
#[Description('Compare Georgian titles on a frozen sample of up to 500 products. Offline by default.')]
class PilotTitleTranslations extends Command
{
    private const DIRECTORY = 'translations/ka-v2';

    public function handle(FeedEntityLocalizer $localizer, CatalogTitleTranslator $translator): int
    {
        $lock = Cache::lock('translations:pilot:ka-v2', 3600);
        if (! $lock->get()) {
            $this->error('Another translation pilot is already running.');

            return self::FAILURE;
        }
        try {
            return $this->runPilot($localizer, $translator);
        } finally {
            $lock->release();
        }
    }

    private function runPilot(FeedEntityLocalizer $localizer, CatalogTitleTranslator $translator): int
    {
        $limit = filter_var($this->option('batches'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 25]]);
        $run = $this->option('run-free');
        $key = $run ? trim((string) getenv('GEMINI_FREE_API_KEY')) : '';
        if ($run && $key === '') {
            $key = trim((string) config('services.gemini.api_key'));
        }
        if ($limit === false || ($run && $key === '')) {
            $this->error('Use --batches=1..25. For --run-free configure GEMINI_API_KEY or set GEMINI_FREE_API_KEY for a Free Tier project.');

            return self::INVALID;
        }

        $disk = Storage::disk('local');
        $sample = self::DIRECTORY.'/sample.json';
        if (! $disk->exists($sample)) {
            $rows = $this->sample($localizer, $translator);
            if (! $rows || ! $disk->put($sample, json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))) {
                $this->error('Empty catalog or sample write failed.');

                return self::FAILURE;
            }
        }
        $rows = json_decode($disk->get($sample), true, flags: JSON_THROW_ON_ERROR);
        $this->info('Sample='.count($rows).' feeds='.count(array_unique(array_column($rows, 'feed'))).' path='.$disk->path($sample));
        if ($run) {
            $this->line('20 titles/request, interval '.TranslationPilotQuota::INTERVAL_SECONDS.'s, pilot daily cap: '.TranslationPilotQuota::dailyLimit());
        }
        $requests = $compared = $changed = $before = $after = 0;
        $newSignals = [];
        $signals = ['current' => [], 'candidate' => []];
        $newTitles = 0;
        foreach (array_chunk($rows, 20) as $index => $batch) {
            $path = self::DIRECTORY.'/revision-2/batch-'.$index.'.json';
            $newBatch = ! $disk->exists($path);
            if ($newBatch) {
                if (! $run || $requests >= $limit) {
                    break;
                }
                $inputs = array_column($batch, 'input');
                for ($attempt = 1; ; $attempt++) {
                    try {
                        $requests++;
                        $results = $translator->translate($inputs, $key, $attempt);
                        break;
                    } catch (RuntimeException $error) {
                        if ($error->getCode() === TranslationPilotQuota::RETRYABLE && $attempt < 3 && $requests < $limit) {
                            $this->warn($error->getMessage()." Retrying batch {$index}.");

                            continue;
                        }
                        $this->error($error->getMessage().' Batch '.$index.' not saved. Previous batches retained.');
                        $this->line("Saved={$compared} remaining=".(count($rows) - $compared));

                        return self::FAILURE;
                    }
                }
                foreach ($batch as &$row) {
                    $row['candidate'] = $results[$row['input']['id']];
                }
                unset($row);
                if (! $disk->put($path, json_encode($batch, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR))) {
                    $this->error('Cannot write '.$path);

                    return self::FAILURE;
                }
            }
            $show = $this->option('show') && ($newBatch || (! $run && ! $disk->exists(self::DIRECTORY.'/revision-2/batch-'.($index + 1).'.json')));
            foreach (json_decode($disk->get($path), true, flags: JSON_THROW_ON_ERROR) as $row) {
                $compared++;
                $input = $row['input'];
                foreach (['current', 'candidate'] as $side) {
                    $flags = $translator->signals($input['source'], $row[$side]['title'], $input['brand'], $input['model']);
                    if (in_array('ambiguous', $row[$side]['flags'], true)) {
                        $flags[] = 'ambiguous';
                    }
                    $row[$side]['flags'] = $flags;
                    foreach ($flags as $flag) {
                        $signals[$side][$flag] = ($signals[$side][$flag] ?? 0) + 1;
                    }
                }
                if ($newBatch) {
                    $newTitles++;
                    foreach ($row['candidate']['flags'] as $flag) {
                        $newSignals[$flag] = ($newSignals[$flag] ?? 0) + 1;
                    }
                }
                if ($show) {
                    $this->line(OutputFormatter::escape(json_encode([
                        'feed' => $row['feed'], 'source' => $row['input']['source'],
                        'before' => $row['current']['title'], 'after' => $row['candidate']['title'],
                        'flags' => $row['candidate']['flags'],
                    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)));
                }
                $changed += (int) ($row['current']['title'] !== $row['candidate']['title']);
                $before += (int) ($row['current']['flags'] !== []);
                $after += (int) ($row['candidate']['flags'] !== []);
            }
        }
        $this->info("Requests={$requests} compared={$compared} changed={$changed} flagged_before={$before} flagged_after={$after}");
        foreach ($signals as $side => $counts) {
            $this->line("All {$side} flags=".json_encode((object) $counts, JSON_THROW_ON_ERROR));
        }
        if ($newTitles > 0) {
            $this->line("New titles={$newTitles} flags=".json_encode((object) $newSignals, JSON_THROW_ON_ERROR));
        }
        $this->line('Review flags are signals only. No catalog changes.');

        return self::SUCCESS;
    }

    /** @return list<array{feed:string,input:array{id:int,source:string,brand:string,model:string,category:string},current:array{title:string,flags:list<string>}}> */
    private function sample(FeedEntityLocalizer $localizer, CatalogTitleTranslator $translator): array
    {
        $catalog = FeedProduct::query()->visible()->where('in_stock', true)->where('name', '!=', '');
        $pools = [];
        foreach ((clone $catalog)->select(['id', 'feed'])->toBase()->lazyById(2000) as $product) {
            $pool = $pools[$product->feed] ??= new SplPriorityQueue;
            $pool->insert($product->id, hash('sha256', 'ka-v2:'.$product->id));
            if ($pool->count() > 500) {
                $pool->extract();
            }
        }
        ksort($pools);
        foreach ($pools as $feed => $pool) {
            $pools[$feed] = iterator_to_array($pool, false);
        }
        $ids = [];
        while ($pools && count($ids) < 500) {
            foreach (array_keys($pools) as $feed) {
                $ids[] = array_pop($pools[$feed]);
                if (! $pools[$feed]) {
                    unset($pools[$feed]);
                }
                if (count($ids) === 500) {
                    break;
                }
            }
        }
        $products = $catalog->whereIn('id', $ids)->get(['id', 'feed', 'name', 'brand', 'model_code', 'category_path', 'colour', 'specs'])->keyBy('id');
        $dictionary = FeedProduct::loadTranslationDictionary('ka', stream: true);
        $rows = [];
        foreach ($ids as $id) {
            $product = $products->get($id);
            if (! $product) {
                continue;
            }
            $title = $localizer->localizeProduct($product, 'ka', $dictionary)['title'];
            $source = html_entity_decode(trim($product->name), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $brand = trim((string) $product->brand);
            $model = trim((string) $product->model_code);
            if (str_starts_with($model, FeedVariantGrouper::GENERATED_PREFIX)) {
                $model = '';
            }
            $rows[] = [
                'feed' => $product->feed,
                'input' => ['id' => (int) $id, 'source' => $source, 'brand' => $brand, 'model' => $model, 'category' => (string) $product->category_path],
                'current' => ['title' => $title, 'flags' => $translator->signals($source, $title, $brand, $model)],
            ];
        }

        return $rows;
    }
}
