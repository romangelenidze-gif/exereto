<?php

namespace App\Console\Commands;

use App\Models\FeedProduct;
use App\Services\Feeds\CatalogTermDictionary;
use App\Services\Feeds\CatalogTitleMemory;
use App\Services\Feeds\CatalogTitleReviewer;
use App\Services\Feeds\CatalogTitleTranslator;
use App\Services\Feeds\FeedEntityLocalizer;
use App\Services\Feeds\FeedVariantGrouper;
use App\Services\Feeds\GeminiPilotClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;

#[Signature('translations:preview-gemini {feed}
    {--run-free : Send one batch on the configured free project}
    {--show : Replay the last saved batch offline}
    {--show-review= : List current review entries from the last N processed batches}
    {--retry-last : Translate the same saved inputs again with --run-free}
    {--recheck : Recalculate flags on the last batch offline}
    {--publish-last : Publish unflagged titles offline}
    {--queue-last : Queue flagged titles offline}
    {--process-next : With --run-free publish and queue one new batch}
    {--second-pass : Recheck flagged languages with one extra request during --process-next}')]
#[Description('Preview KA/RU titles or explicitly publish and route them for review')]
class PreviewCatalogTranslations extends Command
{
    private const SIZE = 20;

    public function handle(CatalogTitleTranslator $translator, CatalogTermDictionary $dictionary, FeedEntityLocalizer $localizer): int
    {
        $feed = $this->argument('feed');
        $publish = $this->option('publish-last');
        $queue = $this->option('queue-last');
        $process = $this->option('process-next');
        $review = $this->option('show-review');
        if ($this->option('second-pass') && ! $process) {
            return self::INVALID;
        }
        if (count(array_filter([$publish, $queue, $process, $this->option('recheck'), $this->option('retry-last'), $this->option('show'), $review !== null])) > 1
            || ($process && ! $this->option('run-free'))) {
            return self::INVALID;
        }
        $recheck = $this->option('recheck') || $publish || $queue;
        if ($recheck && ($this->option('show') || $this->option('run-free'))) {
            return self::INVALID;
        }
        if (! preg_match('/^[a-z0-9_-]+$/D', $feed) || ($this->option('show') && $this->option('run-free'))
            || ($this->option('retry-last') && ! $this->option('run-free'))) {
            return self::INVALID;
        }
        if ($review !== null) {
            if ($this->option('run-free') || ! preg_match('/^[1-9][0-9]*$/D', $review)) {
                return self::INVALID;
            }

            return $this->showReview($feed, (int) $review);
        }
        $lock = Cache::lock('translations:pilot:ka-v2', 600);
        if (! $lock->get()) {
            $this->error('Another translation pilot is running.');

            return self::FAILURE;
        }
        try {
            $disk = Storage::disk('local');
            $directory = 'translations/bilingual-v1/'.$feed;
            $pending = $directory.'/pending.batch';
            $seen = [];
            $last = [];
            $files = $disk->allFiles($directory);
            sort($files);
            foreach ($files as $file) {
                if (! str_ends_with($file, '.json')) {
                    continue;
                }
                $savedBatch = json_decode($disk->get($file) ?? '', true, flags: JSON_THROW_ON_ERROR);
                if (dirname($file) === $directory) {
                    $last = $savedBatch;
                }
                foreach ($savedBatch as $row) {
                    $seen[$row['fingerprint']] = true;
                }
            }
            if ($this->option('show')) {
                return $this->displayRows($last, 0);
            }
            $resume = $process && $disk->exists($pending);
            if ($resume) {
                $last = json_decode($disk->get($pending) ?? '', true, flags: JSON_THROW_ON_ERROR);
                $recheck = true;
            }
            $useLast = $recheck || $this->option('retry-last');
            $batch = $useLast ? $last : $this->selectBatch($feed, $seen, $dictionary, $localizer);
            if ($useLast && (! $last || count($last) > self::SIZE)) {
                throw new RuntimeException('No valid previous batch.');
            }
            if (! $batch || (! $recheck && ! $this->option('run-free'))) {
                return $this->displayRows($batch, 0);
            }
            $inputs = array_column($batch, 'input');
            $glossary = DB::table('entity_translations')->where('entity_type', CatalogTermDictionary::TYPE)
                ->whereNotNull('text_ka')->whereNotNull('text_ru')->get(['source_text', 'text_ka', 'text_ru'])->keyBy('source_text');
            if (($publish || $queue || $process) && $glossary->isEmpty()) {
                throw new RuntimeException('Import both glossaries first.');
            }
            foreach ($inputs as $i => $input) {
                $product = new FeedProduct;
                $product->name = $input['source'];
                $product->brand = $input['brand'];
                $product->model_code = $input['model'];
                $product->sku = $batch[$i]['sku'];
                $words = explode(' ', $dictionary->description($product));
                for ($start = 0; $start < count($words); $start++) {
                    for ($length = min(3, count($words) - $start); $length > 0; $length--) {
                        $phrase = implode(' ', array_slice($words, $start, $length));
                        $term = $glossary->get($phrase);
                        if ($term && $term->text_ka && $term->text_ru) {
                            $inputs[$i]['terms'][$phrase] = ['ka' => $term->text_ka, 'ru' => $term->text_ru];
                            $start += $length - 1;
                            break;
                        }
                    }
                }
            }
            if ($recheck) {
                foreach ($batch as $i => $item) {
                    foreach (['ka', 'ru'] as $locale) {
                        $saved = $item['result'][$locale];
                        $batch[$i]['result'][$locale]['flags'] = $translator->previewFlags(
                            $inputs[$i], $saved['title'], $locale, in_array('ambiguous', $saved['flags'], true)
                        );
                    }
                    $batch[$i]['result'] = $translator->classifyRetainedName($inputs[$i], $batch[$i]['result']);
                }

                if ($resume) {
                    return $this->finishBatch($feed, $directory, $batch, $inputs, $translator, 0);
                }
                if ($publish || $queue) {
                    $this->saveTitles($feed, $batch, $publish, $queue, 0);

                    return self::SUCCESS;
                }

                return $this->displayRows($batch, 0);
            }
            $key = trim((string) config('services.gemini.api_key'));
            if ($key === '') {
                throw new RuntimeException('GEMINI_API_KEY is missing.');
            }
            $results = $translator->bilingualPreview($inputs, $key);
            foreach ($batch as $i => $item) {
                $batch[$i]['result'] = $results[$item['input']['id']];
            }
            $path = $process ? $pending : $directory.'/'.now()->utc()->format('Ymd-His-u').'.json';
            if (! $disk->put($path, json_encode($batch, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))) {
                throw new RuntimeException('Could not save preview.');
            }

            if ($process) {
                return $this->finishBatch($feed, $directory, $batch, $inputs, $translator, 1);
            }

            return $this->displayRows($batch, 1);
        } catch (RuntimeException|\JsonException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        } finally {
            $lock->release();
        }
    }

    private function showReview(string $feed, int $limit): int
    {
        $disk = Storage::disk('local');
        $files = array_filter($disk->files("translations/bilingual-v1/{$feed}/processed"), static fn (string $file): bool => str_ends_with($file, '.json'));
        sort($files);
        $files = array_slice($files, -$limit);
        $shown = [];
        foreach ($files as $file) {
            $batch = json_decode($disk->get($file) ?? '', true, flags: JSON_THROW_ON_ERROR);
            $sources = [];
            foreach ($batch as $item) {
                foreach (['ka', 'ru'] as $locale) {
                    $sources[CatalogTitleMemory::identity($feed, $item['sku'], $locale)] = $item['input']['source'];
                }
            }
            $rows = DB::table('catalog_title_memories')->whereIn('current_key', array_keys($sources))
                ->where('status', 'review')->orderBy('id')->get();
            foreach ($rows as $row) {
                if ($sources[$row->current_key] !== $row->source || isset($shown[$row->current_key])) {
                    continue;
                }
                $shown[$row->current_key] = true;
                $this->line(json_encode([$row->locale, $row->source, $row->title, json_decode($row->reasons, true, flags: JSON_THROW_ON_ERROR)],
                    JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), null, OutputInterface::OUTPUT_RAW);
            }
        }
        $this->info('Batches='.count($files).' Review='.count($shown).' Requests=0');

        return self::SUCCESS;
    }

    /**
     * @param  list<array<string,mixed>>  $batch
     * @param  list<array<string,mixed>>  $inputs
     */
    private function finishBatch(string $feed, string $directory, array $batch, array $inputs, CatalogTitleTranslator $translator, int $requests): int
    {
        $pairs = $targets = [];
        foreach ($batch as $i => $item) {
            foreach (['ka', 'ru'] as $locale) {
                $result = $item['result'][$locale];
                if (! $result['flags']) {
                    continue;
                }
                $id = count($pairs) + 1;
                $targets[$id] = [$i, $locale];
                $pairs[] = ['id' => $id, 'locale' => $locale, 'candidate' => $result['title'], 'checks' => $result['flags']] + $inputs[$i];
            }
        }
        $disk = Storage::disk('local');
        $pending = $directory.'/pending.batch';
        $accepted = 0;
        if ($pairs && $this->option('second-pass')) {
            $fingerprint = hash('sha256', serialize($pairs));
            $audit = $batch[0]['audit'] ?? null;
            if (($audit['fingerprint'] ?? null) !== $fingerprint) {
                $key = trim((string) config('services.gemini.api_key'));
                if ($key === '') {
                    throw new RuntimeException('GEMINI_API_KEY is missing.');
                }
                $verdicts = app(CatalogTitleReviewer::class)->reviewFlagged($pairs, $key);
                $requests++;
                $audit = $batch[0]['audit'] = compact('fingerprint', 'verdicts');
                if (! $disk->put($pending.'.tmp', json_encode($batch, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))
                    || ! $disk->move($pending.'.tmp', $pending)) {
                    throw new RuntimeException('Could not save second-pass verdicts.');
                }
            }
            $rejected = [];
            foreach ($targets as $id => [$i, $locale]) {
                $verdict = $audit['verdicts'][$id];
                $original = $batch[$i]['result'][$locale];
                $title = $verdict['title'];
                $model = CatalogTitleReviewer::isNameCheck($original['flags']);
                $reason = match (true) {
                    $verdict['decision'] === 'uncertain' => 'uncertain',
                    $verdict['decision'] !== ($model ? 'model' : 'correct') => 'wrong_action',
                    $title === '' => 'empty',
                    $model && $title !== $original['title'] => 'changed_name_title',
                    ! $model && $title === $original['title'] => 'unchanged',
                    ! $model && $translator->previewFlags($inputs[$i], $title, $locale, false) => 'failed_checks',
                    default => null,
                };
                if ($reason !== null) {
                    $rejected[] = $reason;

                    continue;
                }
                $batch[$i]['result'][$locale] = ['title' => $title, 'flags' => []];
                $accepted++;
            }
            $this->info('Reviewed='.count($pairs).' Accepted='.$accepted.' Remaining='.(count($pairs) - $accepted));
            if ($rejected) {
                $this->line('Rejected='.json_encode(array_count_values($rejected), JSON_THROW_ON_ERROR));
            }
        }
        $this->saveTitles($feed, $batch, true, true, $requests);
        $archive = $directory.'/processed/'.now()->utc()->format('Ymd-His-u').'.json';
        if (! $disk->move($pending, $archive)) {
            throw new RuntimeException('Cannot archive completed batch.');
        }

        return self::SUCCESS;
    }

    /** @param array<string,bool> $seen
     * @return list<array<string,mixed>>
     */
    private function selectBatch(string $feed, array $seen, CatalogTermDictionary $dictionary, FeedEntityLocalizer $localizer): array
    {
        $terms = [];
        foreach (['ka', 'ru'] as $locale) {
            $terms[$locale] = DB::table('entity_translations')->where('entity_type', CatalogTermDictionary::TYPE)
                ->pluck('text_'.$locale, 'source_text')->filter()->all();
            if (! $terms[$locale]) {
                throw new RuntimeException('Import both glossaries first.');
            }
        }
        $batch = [];
        FeedProduct::query()->visible()->where('feed', $feed)->where('in_stock', true)
            ->select(['id', 'feed', 'sku', 'name', 'brand', 'model_code', 'category_path'])
            ->chunkById(250, function ($products) use ($feed, $dictionary, $localizer, $terms, &$seen, &$batch): bool {
                $known = DB::table('catalog_title_memories')->where('feed', $feed)->whereNotNull('current_key')
                    ->whereIn('locale', ['ka', 'ru'])->whereIn('sku', $products->pluck('sku'))->pluck('sku')->flip();
                $inputs = [];
                foreach ($products as $product) {
                    if (! $known->has($product->sku)) {
                        $inputs[$product->id] = ['title' => $product->name];
                    }
                }
                $productsById = $products->keyBy('id');
                $eligible = [];
                foreach ($terms as $locale => $map) {
                    $cards = $localizer->localizeCardTitles($inputs, $locale);
                    foreach ($cards as $id => $card) {
                        $reason = $dictionary->assessTitle($productsById[$id], $card['title'], $locale, $map)['reason'];
                        if (! in_array($reason, ['missing_phrase', 'multiple_fragments', 'agreement'], true)) {
                            unset($inputs[$id]);

                            continue;
                        }
                        $eligible[$id][$locale] = $card['title'];
                    }
                }
                foreach (array_keys($inputs) as $id) {
                    $product = $productsById[$id];
                    $input = $this->translationInput($product);
                    $fingerprint = hash('sha256', serialize([GeminiPilotClient::MODEL, $input]));
                    if (isset($seen[$fingerprint]) || mb_strlen($input['source']) > 300) {
                        continue;
                    }
                    $seen[$fingerprint] = true;
                    $batch[] = ['sku' => $product->sku, 'fingerprint' => $fingerprint, 'input' => ['id' => $id] + $input, 'before' => $eligible[$id]];
                    if (count($batch) === self::SIZE) {
                        return false;
                    }
                }

                return true;
            });

        return $batch;
    }

    /** @param list<array<string,mixed>> $rows */
    private function saveTitles(string $feed, array $rows, bool $publish, bool $queue, int $requests): void
    {
        $memory = app(CatalogTitleMemory::class);
        $counts = DB::transaction(function () use ($feed, $rows, $memory, $publish, $queue): array {
            $counts = ['ka' => 0, 'ru' => 0, 'flagged' => 0, 'queued_ka' => 0, 'queued_ru' => 0, 'stale' => 0, 'existing' => 0];
            $products = FeedProduct::query()->visible()->where('in_stock', true)->where('feed', $feed)
                ->whereIn('id', array_column(array_column($rows, 'input'), 'id'))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($rows as $row) {
                $id = $row['input']['id'];
                $product = $products->get($id);
                if (! $product || $product->sku !== $row['sku'] || $row['input'] !== ['id' => $id] + $this->translationInput($product)) {
                    $counts['stale'] += 2;

                    continue;
                }
                foreach (['ka', 'ru'] as $locale) {
                    $result = $row['result'][$locale];
                    if ($result['flags'] !== []) {
                        $counts['flagged']++;
                        if ($queue) {
                            $added = $memory->queueIfMissing($product, $locale, $result['title'], $result['flags']);
                            $counts[$added ? 'queued_'.$locale : 'existing']++;
                        }
                    } elseif (! $publish) {
                        continue;
                    } elseif ($memory->publishIfMissing($product, $locale, $result['title'])) {
                        $counts[$locale]++;
                    } else {
                        $counts['existing']++;
                    }
                }
            }

            return $counts;
        });
        $this->info('Published='.($counts['ka'] + $counts['ru']).' Requests='.$requests.' Queued='.($counts['queued_ka'] + $counts['queued_ru']).' '.json_encode($counts, JSON_THROW_ON_ERROR));
    }

    /** @return array{source:string,brand:string,model:string,category:string} */
    private function translationInput(FeedProduct $product): array
    {
        $model = (string) $product->model_code;

        return [
            'source' => html_entity_decode($product->name, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'brand' => trim((string) $product->brand),
            'model' => str_starts_with($model, FeedVariantGrouper::GENERATED_PREFIX) ? '' : $model,
            'category' => mb_substr((string) $product->category_path, 0, 160),
        ];
    }

    /** @param list<array<string,mixed>> $rows */
    private function displayRows(array $rows, int $requests): int
    {
        $flagged = 0;
        $possibleModels = 0;
        foreach ($rows as $row) {
            $result = $row['result'] ?? null;
            if ($result && ($result['ka']['flags'] || $result['ru']['flags'])) {
                $flagged++;
                if (str_starts_with($result['ka']['flags'][0] ?? '', 'possible_model:')) {
                    $possibleModels++;
                }
            }
            $this->line(json_encode(['sku' => $row['sku'], 'source' => $row['input']['source'], 'before' => $row['before'], 'result' => $result],
                JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), null, OutputInterface::OUTPUT_RAW);
        }
        $this->info('Rows='.count($rows)." Requests={$requests} Flagged={$flagged} Published=0 PossibleModels={$possibleModels}");

        return self::SUCCESS;
    }
}
