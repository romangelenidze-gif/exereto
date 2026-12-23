<?php

namespace App\Console\Commands;

use App\Services\Feeds\CatalogTitleReviewer;
use App\Services\Feeds\TranslationPilotQuota;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;

#[Signature('translations:review {--run-free : Confirm use of the configured Free Tier key} {--batches=1 : Maximum requests including retries (1-25)} {--show : Print saved verdicts} {--export-input : Read private pilot export.json instead of saved batches} {--gemma : Review with Gemma 4 31B in a separate result directory}')]
#[Description('Audit Georgian pilot results separately without modifying catalog titles or translation batches')]
class ReviewTitleTranslations extends Command
{
    private const ROOT = 'translations/ka-v2';

    public function handle(CatalogTitleReviewer $reviewer): int
    {
        $limit = filter_var($this->option('batches'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 25]]);
        $run = $this->option('run-free');
        $key = $run ? trim((string) getenv('GEMINI_FREE_API_KEY')) : '';
        if ($run && $key === '') {
            $key = trim((string) config('services.gemini.api_key'));
        }
        if ($limit === false || ($run && $key === '')) {
            $this->error('Use --batches=1..25 and configure a Free Tier key for --run-free.');

            return self::INVALID;
        }

        $lock = Cache::lock('translations:pilot:ka-v2', 7200);
        if (! $lock->get()) {
            $this->error('Another translation pilot is already running.');

            return self::FAILURE;
        }
        try {
            return $this->processReviews($reviewer, $key, $run ? $limit : 0);
        } catch (RuntimeException|\JsonException $error) {
            $this->error($error->getMessage().' Previous reviews retained.');

            return self::FAILURE;
        } finally {
            $lock->release();
        }
    }

    private function processReviews(CatalogTitleReviewer $reviewer, #[\SensitiveParameter] string $key, int $limit): int
    {
        $disk = Storage::disk('local');
        $items = $this->loadPairs();
        $gemma = (bool) $this->option('gemma');
        $directory = $gemma ? 'reviews-gemma-31b-v1' : 'reviews-v1';
        $requests = $checked = 0;
        $counts = [];
        foreach (array_chunk($items, 20) as $index => $batch) {
            $fingerprint = hash('sha256', json_encode($batch, JSON_THROW_ON_ERROR));
            $path = self::ROOT."/{$directory}/{$index}-{$fingerprint}.json";
            if (! $disk->exists($path)) {
                if ($requests >= $limit) {
                    break;
                }
                $pairs = [];
                foreach ($batch as $slot => $item) {
                    $pairs[] = ['id' => $slot + 1, 'source' => $item['source'], 'candidate' => $item['after']];
                }
                for ($attempt = 1; ; $attempt++) {
                    try {
                        $requests++;
                        $results = $reviewer->review($pairs, $key, $attempt, $gemma);
                        break;
                    } catch (RuntimeException $error) {
                        if ($error->getCode() !== TranslationPilotQuota::RETRYABLE || $attempt >= 3 || $requests >= $limit) {
                            throw new RuntimeException("Review batch {$index}: ".$error->getMessage());
                        }
                        $this->warn($error->getMessage());
                    }
                }
                $reviews = [];
                foreach ($batch as $slot => $item) {
                    $reviews[] = $item + $results[$slot + 1];
                }
                if (! $disk->put($path, json_encode($reviews, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))) {
                    throw new RuntimeException("Cannot save review batch {$index}.");
                }
            }
            $saved = json_decode((string) $disk->get($path), true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($saved) || count($saved) !== count($batch)) {
                throw new RuntimeException("Incomplete review batch {$index}.");
            }
            foreach ($saved as $row) {
                $checked++;
                $issue = $row['issue'];
                $counts[$issue] = ($counts[$issue] ?? 0) + 1;
                if ($this->option('show')) {
                    $this->line(OutputFormatter::escape(json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)));
                }
            }
        }
        $this->info("Requests={$requests} reviewed={$checked} remaining=".(count($items) - $checked).' issues='.json_encode((object) $counts));

        return self::SUCCESS;
    }

    /** @return list<array{feed:string,source:string,after:string}> */
    private function loadPairs(): array
    {
        $disk = Storage::disk('local');
        $export = $this->option('export-input');
        $paths = $export ? [self::ROOT.'/export.json'] : $disk->files(self::ROOT.'/revision-2');
        $paths = array_filter($paths, static fn (string $path): bool => $export || preg_match('~/batch-\d+\.json$~', $path));
        natsort($paths);
        $items = [];
        foreach ($paths as $path) {
            $rows = json_decode((string) $disk->get($path), true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($rows) || ! array_is_list($rows) || ! $rows) {
                throw new RuntimeException("Invalid input {$path}.");
            }
            foreach ($rows as $row) {
                $feed = $row['feed'] ?? null;
                $source = $export ? ($row['source'] ?? null) : ($row['input']['source'] ?? null);
                $after = $export ? ($row['after'] ?? null) : ($row['candidate']['title'] ?? null);
                if (! is_string($feed) || ! is_string($source) || ! is_string($after) || trim($source) === '' || trim($after) === '') {
                    throw new RuntimeException("Invalid pair in {$path}.");
                }
                $items[] = compact('feed', 'source', 'after');
            }
        }
        if (! $items || count($items) > 500) {
            throw new RuntimeException('Expected 1..500 saved pilot translations.');
        }

        return $items;
    }
}
