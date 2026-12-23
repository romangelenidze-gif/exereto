<?php

namespace App\Console\Commands;

use App\Models\FeedProduct;
use App\Services\Feeds\CatalogTitleReviewer;
use App\Services\Feeds\CatalogTitleTranslator;
use App\Services\Feeds\FeedVariantGrouper;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

#[Signature('translations:pilot-v3 {--stage=translate : translate, review or retry} {--only= : Comma-separated V2 export row numbers for review or retry} {--run-free : Confirm Free Tier} {--batches=1 : Maximum new requests (1-25)}')]
#[Description('Compare Georgian titles with the V2 export without writing to the catalog')]
class PilotGeorgianTitles extends Command
{
    public function handle(CatalogTitleTranslator $translator, CatalogTitleReviewer $reviewer): int
    {
        $stage = $this->option('stage');
        $limit = filter_var($this->option('batches'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 25]]);
        $run = $this->option('run-free');
        $key = $run ? trim((string) (getenv('GEMINI_FREE_API_KEY') ?: config('services.gemini.api_key'))) : '';
        if (! in_array($stage, ['translate', 'review', 'retry'], true) || ! $limit || ($run && $key === '')) {
            $this->error('Check stage, request limit and Free Tier key.');

            return self::INVALID;
        }
        $lock = Cache::lock('translations:pilot:ka-v2', 3600);
        if (! $lock->get()) {
            $this->error('Another translation pilot is running.');

            return self::FAILURE;
        }
        try {
            $disk = Storage::disk('local');
            $export = $disk->get('translations/ka-v2/export.json');
            $rows = json_decode($export ?? 'null', true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($rows) || ! array_is_list($rows) || ! $rows || count($rows) > 500) {
                throw new RuntimeException('Expected 1..500 V2 export rows.');
            }
            $root = 'translations/ka-v3/'.hash('sha256', $export);
            $sample = $root.'/sample.json';
            if (! $disk->exists($sample)) {
                $this->save($sample, $this->withContext($rows));
            }
            $items = $disk->json($sample);
            if (! is_array($items) || count($items) !== count($rows)) {
                throw new RuntimeException('Invalid V3 sample.');
            }
            $this->info('Sample='.count($items).' context='.count(array_filter(array_column($items, 'context'))).' path='.$disk->path($sample));
            $requests = $processed = $changed = $flagged = 0;
            if ($stage === 'translate' && $this->option('only') !== null) {
                throw new RuntimeException('Use --only for review or retry.');
            }
            if ($stage !== 'translate') {
                $items = $this->stageItems($root, $items, $stage);
            }
            $this->line('Eligible='.count($items));
            foreach (array_chunk($items, 20) as $index => $batch) {
                $path = $stage === 'translate' ? $root."/translate-{$index}.json" : $this->batchPath($root, $stage, $batch);
                if (! $disk->exists($path)) {
                    if (! $run || $requests >= $limit) {
                        break;
                    }
                    $requests++;
                    $result = $stage === 'review'
                        ? $reviewer->review($batch, $key, 1)
                        : $translator->translateWithContext($batch, $key);
                    $this->save($path, $result);
                    $this->line("Saved {$stage} batch ".($index + 1));
                }
                $saved = $disk->json($path);
                foreach ($batch as $item) {
                    $id = $item['id'];
                    $result = $saved[$id] ?? throw new RuntimeException("Missing result {$id}.");
                    $processed++;
                    if ($stage === 'review') {
                        $flagged += (int) ($result['issue'] !== 'ok');
                    } else {
                        $changed += (int) ($result['title'] !== ($item['candidate'] ?? $rows[$id - 1]['after']));
                        $flagged += (int) ($result['flags'] !== []);
                    }
                }
            }
            $this->info("Stage={$stage} requests={$requests} processed={$processed} changed={$changed} flagged={$flagged}");

            return self::SUCCESS;
        } catch (RuntimeException|\JsonException $error) {
            $this->error($error->getMessage().' Saved batches retained.');

            return self::FAILURE;
        } finally {
            $lock->release();
        }
    }

    /** @param array<int, array<string, mixed>> $rows */
    private function save(string $path, array $rows): void
    {
        if (! Storage::disk('local')->put($path, json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))) {
            throw new RuntimeException("Cannot save {$path}.");
        }
    }

    /** @param list<array{feed:string,source:string,after:string}> $rows */
    private function withContext(array $rows): array
    {
        foreach ($rows as $row) {
            foreach (['feed', 'source', 'after'] as $field) {
                if (! is_string($row[$field] ?? null) || trim($row[$field]) === '') {
                    throw new RuntimeException("Invalid V2 {$field}.");
                }
            }
        }
        $matches = [];
        $products = FeedProduct::query()->whereIn('feed', array_unique(array_column($rows, 'feed')))
            ->whereIn('name', array_unique(array_column($rows, 'source')))
            ->select(['feed', 'name', 'brand', 'model_code', 'category_path'])->toBase()->cursor();
        foreach ($products as $product) {
            $model = (string) $product->model_code;
            $context = array_filter([
                'brand' => trim((string) $product->brand),
                'model' => str_starts_with($model, FeedVariantGrouper::GENERATED_PREFIX) ? '' : trim($model),
                'category' => trim((string) $product->category_path),
            ], static fn (string $v): bool => $v !== '');
            $previous = $matches[$product->feed][$product->name] ?? $context;
            $matches[$product->feed][$product->name] = array_intersect_assoc($previous, $context);
        }
        $items = [];
        foreach ($rows as $i => $row) {
            $items[] = ['id' => $i + 1, 'source' => $row['source'], 'context' => $matches[$row['feed']][$row['source']] ?? []];
        }

        return $items;
    }

    private function batchPath(string $root, string $stage, array $batch): string
    {
        return $root."/{$stage}-".hash('sha256', json_encode($batch, JSON_THROW_ON_ERROR)).'.json';
    }

    private function stageItems(string $root, array $items, string $stage): array
    {
        $disk = Storage::disk('local');
        $only = $this->option('only');
        $ids = $only === null ? [] : explode(',', $only);
        if ($ids && array_diff($ids, array_column($items, 'id'))) {
            throw new RuntimeException('Invalid export row number.');
        }
        $ready = [];
        $translations = [];
        foreach (array_chunk($items, 20) as $index => $batch) {
            if ($ids && ! array_intersect($ids, array_column($batch, 'id'))) {
                continue;
            }
            $saved = $disk->json($root."/translate-{$index}.json");
            if (! $saved) {
                throw new RuntimeException('Complete the translation stage first.');
            }
            $translations += $saved;
            foreach ($batch as $item) {
                if (! $ids || in_array((string) $item['id'], $ids, true)) {
                    $ready[] = $item + ['candidate' => $saved[$item['id']]['title']];
                }
            }
        }
        if ($stage === 'review') {
            return $ready;
        }
        $reviews = [];
        foreach (array_chunk($ready, 20) as $batch) {
            $saved = $disk->json($this->batchPath($root, 'review', $batch));
            if (! $saved) {
                throw new RuntimeException('Complete the review stage first.');
            }
            $reviews += $saved;
        }

        return $this->retryItems($ready, $translations, $reviews);
    }

    private function retryItems(array $batch, array $translations, array $reviews): array
    {
        $retry = [];
        foreach ($batch as $item) {
            $id = $item['id'];
            $flags = array_values(array_diff($translations[$id]['flags'], ['mixed', 'no_georgian']));
            $review = $reviews[$id];
            if ($flags || $review['issue'] !== 'ok') {
                $retry[] = $item + ['checks' => $flags, 'issue' => $review['issue'], 'reason' => $review['reason']];
            }
        }

        return $retry;
    }
}
