<?php

namespace App\Console\Commands;

use App\Services\Feeds\GeorgianTitlePilot;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

#[Signature('translations:pilot-v4 {--run-free : Confirm use of the configured Free Tier key} {--batches=1 : Total new requests across sizes (1-19)}')]
#[Description('Compare Georgian title batches of 20, 40 and 50 on the same frozen inputs. Offline by default.')]
class CompareTitleBatches extends Command
{
    private const SIZES = [20, 40, 50];

    public function handle(GeorgianTitlePilot $pilot): int
    {
        $limit = filter_var($this->option('batches'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 19]]);
        $run = $this->option('run-free');
        $key = $run ? trim((string) (getenv('GEMINI_FREE_API_KEY') ?: config('services.gemini.api_key'))) : '';
        if (! $limit || ($run && $key === '')) {
            $this->error('Check --batches=1..19 and Free Tier key.');

            return self::INVALID;
        }

        $lock = Cache::lock('translations:pilot:ka-v2', 3600);
        if (! $lock->get()) {
            $this->error('Another translation pilot is running.');

            return self::FAILURE;
        }
        try {
            return $this->compare($pilot, $key, $run ? $limit : 0);
        } catch (RuntimeException|\JsonException $error) {
            $this->error($error->getMessage().' Saved batches retained.');

            return self::FAILURE;
        } finally {
            $lock->release();
        }
    }

    private function compare(GeorgianTitlePilot $pilot, #[\SensitiveParameter] string $key, int $limit): int
    {
        $disk = Storage::disk('local');
        $sample = $disk->exists('translations/ka-v4/sample.json') ? 'translations/ka-v4/sample.json' : 'translations/ka-v2/sample.json';
        $rows = $disk->json($sample);
        if (! is_array($rows) || ! array_is_list($rows) || ! $rows || count($rows) > 500) {
            throw new RuntimeException('Expected a frozen sample of up to 500 rows. Run translations:pilot offline first.');
        }

        $items = $pilot->sample($rows);
        $root = 'translations/ka-v4/'.$pilot->fingerprint($items);
        $feeds = array_count_values(array_column($items, 'feed'));
        $this->info('Sample='.count($items).' feeds='.count($feeds).' glossary='.count(array_filter(array_column($items, 'terms'))));
        $this->line('Feeds='.json_encode($feeds, JSON_THROW_ON_ERROR));
        if ($limit > 0 && count($feeds) < 19) {
            throw new RuntimeException('The live comparison requires a sample covering all 19 feeds.');
        }
        $batches = $results = $seconds = [];
        foreach (self::SIZES as $size) {
            $batches[$size] = array_chunk($items, $size, true);
            $results[$size] = [];
            $seconds[$size] = 0;
        }

        $requests = 0;
        $failure = null;
        // Interleave sizes to reduce the effect of changes in API availability.
        foreach (array_keys($batches[20]) as $index) {
            foreach (self::SIZES as $size) {
                if (! isset($batches[$size][$index])) {
                    continue;
                }
                $batch = $batches[$size][$index];
                $path = $root."/{$size}-{$index}.json";
                if (! $disk->exists($path)) {
                    if ($requests >= $limit || $failure !== null) {
                        continue;
                    }
                    $start = hrtime(true);
                    $requests++;
                    try {
                        $titles = $pilot->translate($batch, $key);
                    } catch (RuntimeException $error) {
                        $failure = "Size={$size} batch=".($index + 1).' '.$error->getMessage();

                        continue;
                    }
                    $this->save($path, ['seconds' => round((hrtime(true) - $start) / 1e9, 2), 'titles' => $titles]);
                    $this->line("Saved size={$size} batch=".($index + 1));
                }
                $saved = $disk->json($path);
                if (! is_array($saved['titles'] ?? null) || array_keys($saved['titles']) !== array_keys($batch) || ! is_numeric($saved['seconds'] ?? null)) {
                    throw new RuntimeException("Invalid checkpoint {$path}.");
                }
                foreach ($saved['titles'] as $id => $result) {
                    $results[$size][$id] = $pilot->localizeColour($batch[$id], $result);
                }
                $seconds[$size] += $saved['seconds'];
            }
        }

        $report = [];
        $matched = $different = 0;
        foreach ($items as $index => $item) {
            $variants = [];
            foreach (self::SIZES as $size) {
                if (isset($results[$size][$index])) {
                    $variants[$size] = $results[$size][$index];
                }
            }
            if (count($variants) === count(self::SIZES)) {
                $matched++;
                $different += (int) (count(array_unique(array_column($variants, 'title'))) > 1);
            }
            $report[] = $item + ['variants' => $variants];
        }
        $summary = [];
        foreach ($results as $size => $titles) {
            $review = $changed = 0;
            $flags = [];
            foreach ($titles as $index => $row) {
                $changed += (int) ($row['title'] !== $items[$index]['before']);
                $review += (int) (array_diff($row['flags'], ['mixed', 'no_georgian']) !== []);
                foreach ($row['flags'] as $flag) {
                    $flags[$flag] = ($flags[$flag] ?? 0) + 1;
                }
            }
            $summary[$size] = ['titles' => count($titles), 'changed' => $changed, 'review' => $review, 'flags' => $flags, 'seconds_with_wait' => round($seconds[$size], 2)];
            $this->line("Size={$size} ".json_encode($summary[$size], JSON_THROW_ON_ERROR));
        }
        $this->save($root.'/comparison.json', compact('feeds', 'matched', 'different', 'summary', 'report'));
        $this->info("Requests={$requests} matched={$matched} different={$different} remaining=".(GeorgianTitlePilot::COUNT - $matched));
        $this->line('Report='.$disk->path($root.'/comparison.json'));
        $this->line('Signals only. Review excludes mixed and no_georgian alone. No catalog changes.');
        if ($failure !== null) {
            throw new RuntimeException($failure);
        }

        return self::SUCCESS;
    }

    private function save(string $path, array $value): void
    {
        $disk = Storage::disk('local');
        $json = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (! $disk->put($path.'.tmp', $json) || ! $disk->move($path.'.tmp', $path)) {
            throw new RuntimeException("Cannot save {$path}.");
        }
    }
}
