<?php

namespace App\Console\Commands;

use App\Models\FeedProduct;
use App\Services\Feeds\CatalogTermDictionary;
use App\Services\Feeds\CatalogTitleApprovals;
use App\Services\Feeds\CatalogTitleHints;
use App\Services\Feeds\CatalogTitleInputs;
use App\Services\Feeds\CatalogTitleMemory;
use App\Services\Feeds\CatalogTitleReviewer;
use App\Services\Feeds\CatalogTitleRules;
use App\Services\Feeds\CatalogTitleTranslator;
use App\Services\Feeds\FeedEntityLocalizer;
use App\Services\Feeds\GeminiConnectionFailure;
use App\Services\Feeds\GeminiPilotClient;
use App\Services\LlmStatistics;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;

#[Signature('translations:preview-gemini {feed}
    {--defer-publication : Keep approved automatic titles for the next daily sync}
    {--window : Inspect a bounded page for rotation or process it}
    {--run-free : Send one batch on the configured free project}
    {--show : Replay the last saved batch offline}
    {--show-review= : List current review entries from the last N processed batches}
    {--retry-last : Translate the same saved inputs again with --run-free}
    {--recheck : Recalculate flags on the last batch offline}
    {--publish-last : Publish unflagged titles offline}
    {--queue-last : Queue flagged titles offline}
    {--process-next : With --run-free publish and queue one new batch}
    {--retry-review : Preview pending reviews or retry once with --process-next --run-free --second-pass}
    {--review-names : Reuse paired mixed drafts for name confirmation only, without generating translations}
    {--registry-review : Count eligible KA/RU draft pairs offline and show up to 20 examples}
    {--apply-registry : Publish up to 20 eligible pairs offline with --registry-review}
    {--recover-last-review : Publish only clean missing sibling titles from the last processed review batch offline}
    {--second-pass : Recheck flagged translations in groups of up to 40 during --process-next}')]
#[Description('Preview catalog titles or explicitly publish and route them for review')]
class PreviewCatalogTranslations extends Command
{
    private const SIZE = 20;

    private const ROTATION_SIZE = 40;

    private const ROTATION_CHARACTERS = 3000;

    private const PAGE_SIZE = 250;

    private bool $retried = false;

    private int $nextCursor = 0;

    private int $attempts = 0;

    private int $dictionaryTitles = 0;

    private int $automaticTitles = 0;

    private int $queuedTitles = 0;

    /** @var array<string,array{published:int,queued:int}> */
    private array $languages = [];

    private bool $completed = false;

    /** @return array<int,mixed> */
    private function request(callable $send, int &$requests): array
    {
        $requests++;
        $this->attempts++;
        try {
            return $send();
        } catch (GeminiConnectionFailure $error) {
            if ($this->retried) {
                throw $error;
            }
            $this->retried = true;
            $this->warn('Gemini connection failed. Retrying once after quota delay.');
            $requests++;
            $this->attempts++;

            return $send();
        }
    }

    public function handle(CatalogTitleTranslator $translator, CatalogTermDictionary $dictionary, FeedEntityLocalizer $localizer): int
    {
        $feed = $this->argument('feed');
        $this->retried = false;
        $this->nextCursor = 0;
        $this->attempts = $this->dictionaryTitles = $this->automaticTitles = $this->queuedTitles = 0;
        $this->completed = false;
        $this->languages = array_fill_keys(CatalogTitleMemory::translationLocales(), ['published' => 0, 'queued' => 0]);
        $recover = $this->option('recover-last-review');
        $publish = $this->option('publish-last');
        $queue = $this->option('queue-last');
        $process = $this->option('process-next');
        $review = $this->option('show-review');
        $namesOnly = $this->option('review-names');
        $registryReview = $this->option('registry-review');
        $georgian = config('services.gemini.georgian_titles');
        if (! $georgian && ($namesOnly || $registryReview || $recover)) {
            $this->error('Bilingual review is paused.');

            return self::INVALID;
        }
        if (($this->option('apply-registry') && ! $registryReview)
            || ($registryReview && ($namesOnly || $this->option('retry-review') || $this->option('run-free')))) {
            return self::INVALID;
        }
        if ($namesOnly && $this->option('retry-review')) {
            return self::INVALID;
        }
        $retryReview = $this->option('retry-review') || $namesOnly || $registryReview;
        $window = $this->option('window');
        if ($window && ($recover || $publish || $queue || $review !== null || $retryReview || $this->option('show')
            || $this->option('retry-last') || $this->option('recheck')
            || ($this->option('run-free') && (! $process || ($georgian && ! $this->option('second-pass')))))) {
            return self::INVALID;
        }
        if ($recover && ($retryReview || $this->option('run-free') || $this->option('retry-last'))) {
            return self::INVALID;
        }
        if ($retryReview && ($publish || $queue || $review !== null || $this->option('recheck') || $this->option('show')
            || $this->option('retry-last') || ($this->option('run-free') && (! $process || ! $this->option('second-pass'))))) {
            return self::INVALID;
        }
        if ($this->option('second-pass') && ! $process) {
            return self::INVALID;
        }
        if (count(array_filter([$recover, $publish, $queue, $process, $this->option('recheck'), $this->option('retry-last'), $this->option('show'), $review !== null])) > 1
            || ($process && ! $this->option('run-free'))) {
            return self::INVALID;
        }
        $recheck = $this->option('recheck') || $publish || $queue || $recover;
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

            return $this->showReview($feed, (int) $review, $translator, $dictionary);
        }
        $lock = Cache::lock('translations:pilot:ka-v2', 600);
        if (! $lock->get()) {
            $this->error('Another translation pilot is running.');

            return self::FAILURE;
        }
        try {
            if ($registryReview) {
                $batch = $this->selectBatch($feed, [], $dictionary, $localizer, true);
                if (! $this->option('apply-registry')) {
                    return self::SUCCESS;
                }
                $this->saveTitles($feed, $batch, true, false, 0);

                return self::SUCCESS;
            }
            $disk = Storage::disk('local');
            $directory = ($georgian ? 'translations/bilingual-v1/' : 'translations/ru-en-v1/').$feed;
            $pending = $directory.match (true) {
                $namesOnly => '/names.batch',
                $retryReview => '/retry.batch',
                default => '/pending.batch',
            };
            if ($window && ! $process && $disk->exists($pending)) {
                $this->line("Feed={$feed} Pending=1");

                return self::SUCCESS;
            }
            $seen = [];
            $last = [];
            $files = $window || ($process && ! $retryReview) ? [] : $disk->allFiles($directory);
            sort($files);
            foreach ($files as $file) {
                if (! str_ends_with($file, '.json')) {
                    continue;
                }
                $savedBatch = json_decode($disk->get($file) ?? '', true, flags: JSON_THROW_ON_ERROR);
                if ($recover && dirname($file) === $directory.'/processed' && ! empty($savedBatch[0]['revisions'])) {
                    $last = $savedBatch;
                } elseif (! $recover && dirname($file) === $directory) {
                    $last = $savedBatch;
                }
                foreach ($savedBatch as $row) {
                    if ($retryReview) {
                        foreach ($row['revisions'] ?? [] as $revision) {
                            $seen[$revision] = true;
                        }
                    } else {
                        $seen[$row['fingerprint']] = true;
                    }
                }
            }
            if ($this->option('show')) {
                return $this->displayRows($last, 0);
            }
            $resume = ($process || $retryReview) && $disk->exists($pending);
            if ($resume) {
                $last = json_decode($disk->get($pending) ?? '', true, flags: JSON_THROW_ON_ERROR);
                if (! $process) {
                    return $this->displayRows($last, 0);
                }
                $recheck = true;
            }
            $useLast = $recheck || $this->option('retry-last');
            $batch = $useLast ? $last : $this->selectBatch($feed, $seen, $dictionary, $localizer, $retryReview);
            if ($window && ! $resume && (! $process || ! $batch)) {
                if ($process) {
                    Cache::forever('translations:rotation:cursor:'.$feed, $this->nextCursor);
                    $this->completed = true;
                }

                return self::SUCCESS;
            }
            if ($useLast && (! $last || count($last) > ($window && ! $georgian ? self::ROTATION_SIZE : self::SIZE))) {
                throw new RuntimeException('No valid previous batch.');
            }
            if (! $batch || (! $recheck && ! $this->option('run-free'))) {
                return $this->displayRows($batch, 0);
            }
            $inputs = CatalogTitleInputs::withTerms($batch, $dictionary, $recover || $publish || $queue || $process);
            if ($recheck || $namesOnly) {
                foreach ($batch as $i => $item) {
                    $batch[$i]['result'] = $georgian
                        ? $translator->recheckPair($inputs[$i], $item['result'])
                        : app(CatalogTitleRules::class)->check($inputs[$i], $item['sku'], $item['result'], minimal: ! $this->option('second-pass'));
                    if ($namesOnly && ! $this->canConfirmNames($batch[$i]['result'], $item['before'])) {
                        throw new RuntimeException('Draft no longer eligible for name confirmation.');
                    }
                    if ($recover) {
                        $batch[$i]['locales'] = array_values(array_diff(['ka', 'ru'], $item['locales'] ?? ['ka', 'ru']));
                    }
                }

                if ($resume || $namesOnly) {
                    $status = $this->finishBatch($feed, $pending, $batch, $inputs, 0);
                    if ($window && $status === self::SUCCESS && isset($batch[0]['rotation_cursor'])) {
                        Cache::forever('translations:rotation:cursor:'.$feed, $batch[0]['rotation_cursor']);
                    }

                    return $status;
                }
                if ($publish || $queue || $recover) {
                    $this->saveTitles($feed, $batch, $publish || $recover, $queue, 0);

                    return self::SUCCESS;
                }

                return $this->displayRows($batch, 0);
            }
            $key = trim((string) config('services.gemini.api_key'));
            if ($key === '') {
                throw new RuntimeException('GEMINI_API_KEY is missing.');
            }
            $requests = 0;
            $translationInputs = $inputs;
            foreach (app(CatalogTitleHints::class)->forBatch($inputs) as $index => $hints) {
                if ($hints) {
                    $translationInputs[$index]['editor_terms'] = $hints;
                }
            }
            if (! $georgian) {
                foreach ($batch as $i => $item) {
                    $translationInputs[$i]['locales'] = $item['locales'];
                }
                try {
                    $translated = $this->request(fn (): array => $translator->translateCatalog($translationInputs, $key), $requests);
                } catch (RuntimeException $error) {
                    if ($window && count($batch) > self::SIZE) {
                        Cache::put('translations:rotation:small:'.$feed, true, now()->addHours(3));
                    }
                    throw $error;
                }
                foreach ($batch as $i => $item) {
                    $batch[$i]['result'] = app(CatalogTitleRules::class)->check($inputs[$i], $item['sku'], $translated[$item['input']['id']], minimal: ! $this->option('second-pass'));
                }
            } else {
                $ru = $ka = $ruInputs = $kaInputs = [];
                foreach ($translationInputs as $i => $input) {
                    $id = $input['id'];
                    if (isset($batch[$i]['saved']['ru'])) {
                        $ru[$id] = ['title' => $batch[$i]['saved']['ru'], 'flags' => []];
                    } else {
                        $ruInputs[] = $input;
                    }
                }
                $stageKey = 'translations:ru-stage:'.hash('sha256', serialize([$feed, $ruInputs, array_column($batch, 'revisions')]));
                if ($ruInputs) {
                    $generated = $process ? Cache::get($stageKey) : null;
                    if ($generated === null) {
                        $generated = $this->request(fn (): array => $translator->translateStage($ruInputs, 'ru', $key), $requests);
                        if ($process) {
                            Cache::put($stageKey, $generated, now()->addDay());
                        }
                    }
                    $ru += $generated;
                }
                foreach ($translationInputs as $i => $input) {
                    $id = $input['id'];
                    if (isset($batch[$i]['saved']['ka'])) {
                        $ka[$id] = ['title' => $batch[$i]['saved']['ka'], 'flags' => []];
                    } else {
                        $kaInputs[] = $translator->georgianInput($input, $ru[$id]['title']);
                    }
                }
                if ($kaInputs) {
                    $ka += $this->request(fn (): array => $translator->translateStage($kaInputs, 'ka', $key), $requests);
                }
                foreach ($batch as $i => $item) {
                    $id = $item['input']['id'];
                    if (in_array('ambiguous', $ru[$id]['flags'], true) && ! isset($item['saved']['ka'])) {
                        $ka[$id]['flags'] = ['ambiguous'];
                    }
                    $batch[$i]['result'] = $translator->recheckPair($inputs[$i], ['ka' => $ka[$id], 'ru' => $ru[$id]]);
                }
            }
            if ($window) {
                $batch[0]['rotation_cursor'] = $this->nextCursor;
            }
            $path = $process ? $pending : $directory.'/'.now()->utc()->format('Ymd-His-u').'.json';
            if (! $disk->put($path, json_encode($batch, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))) {
                throw new RuntimeException('Could not save preview.');
            }

            if ($process) {
                if (isset($stageKey)) {
                    Cache::forget($stageKey);
                }
                $status = $this->finishBatch($feed, $pending, $batch, $inputs, $requests);
                if ($window && $status === self::SUCCESS) {
                    Cache::forever('translations:rotation:cursor:'.$feed, $this->nextCursor);
                }

                return $status;
            }

            return $this->displayRows($batch, $requests);
        } catch (RuntimeException|\JsonException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        } finally {
            if ($window && $process) {
                rescue(fn () => LlmStatistics::recordTitleBatch(
                    $feed, $this->attempts, $this->dictionaryTitles, $this->automaticTitles, $this->queuedTitles, $this->completed, $this->languages
                ));
            }
            $lock->release();
        }
    }

    private function showReview(string $feed, int $limit, CatalogTitleTranslator $translator, CatalogTermDictionary $dictionary): int
    {
        $disk = Storage::disk('local');
        $directory = config('services.gemini.georgian_titles') ? 'bilingual-v1' : 'ru-en-v1';
        $files = array_filter($disk->files("translations/{$directory}/{$feed}/processed"), static fn (string $file): bool => str_ends_with($file, '.json'));
        sort($files);
        $files = array_reverse(array_slice($files, -$limit));
        $shown = [];
        $nameChecks = $newNameChecks = 0;
        $termReviews = $cleanNow = array_fill_keys(CatalogTitleMemory::translationLocales(), 0);
        foreach ($files as $file) {
            $batch = json_decode($disk->get($file) ?? '', true, flags: JSON_THROW_ON_ERROR);
            $inputs = CatalogTitleInputs::withTerms($batch, $dictionary, false);
            $sources = $details = $names = $termChecks = [];
            $id = 0;
            foreach ($batch as $i => $item) {
                $rechecked = $translator->recheckPair($inputs[$i], $item['result']);
                foreach ($item['locales'] ?? ['ka', 'ru'] as $locale) {
                    $key = CatalogTitleMemory::identity($feed, $item['sku'], $locale);
                    $sources[$key] = $item['input']['source'];
                    $candidate = $item['result'][$locale];
                    if (preg_grep('/^term:/', $candidate['flags'])) {
                        $termChecks[$key] = $rechecked[$locale]['flags'];
                    }
                    if (CatalogTitleReviewer::isNameCheck($rechecked[$locale]['flags'])) {
                        $names[$key] = [
                            'name_check_now' => $rechecked[$locale]['flags'][0],
                            'new_name_check' => ! CatalogTitleReviewer::isNameCheck($candidate['flags']),
                        ];
                    }
                    if (! $candidate['flags']) {
                        continue;
                    }
                    $verdict = $batch[0]['audit']['verdicts'][++$id] ?? null;
                    if ($verdict) {
                        $title = $verdict['title'];
                        $details[$key] = [
                            'candidate' => $candidate['title'], 'decision' => $verdict['decision'],
                            'replacement' => $title !== $candidate['title'] ? $title : null,
                            'checks_now' => $title === '' ? null : $translator->previewFlags($inputs[$i], $title, $locale, false),
                        ];
                    }
                }
            }
            $rows = DB::table('catalog_title_memories')->whereIn('current_key', array_keys($sources))
                ->where('status', 'review')->orderBy('id')->get();
            foreach ($rows as $row) {
                if ($sources[$row->current_key] !== html_entity_decode($row->source, ENT_QUOTES | ENT_HTML5, 'UTF-8') || isset($shown[$row->current_key])) {
                    continue;
                }
                $shown[$row->current_key] = true;
                if (isset($termChecks[$row->current_key])) {
                    $termReviews[$row->locale]++;
                    $cleanNow[$row->locale] += (int) ($termChecks[$row->current_key] === []);
                    $details[$row->current_key]['candidate_checks_now'] = $termChecks[$row->current_key];
                }
                if (isset($names[$row->current_key])) {
                    $nameChecks++;
                    $newNameChecks += (int) $names[$row->current_key]['new_name_check'];
                    $details[$row->current_key] = ($details[$row->current_key] ?? []) + $names[$row->current_key];
                }
                $this->line(json_encode([$row->locale, $row->source, $row->title, json_decode($row->reasons, true, flags: JSON_THROW_ON_ERROR), $details[$row->current_key] ?? null],
                    JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), null, OutputInterface::OUTPUT_RAW);
            }
        }
        foreach ($termReviews as $locale => $count) {
            $label = ucfirst($locale);
            $this->info("{$label}TermReviews={$count} {$label}CleanNow={$cleanNow[$locale]}");
        }
        $this->info("NameChecks={$nameChecks} NewNameChecks={$newNameChecks}");
        $this->info('Batches='.count($files).' Review='.count($shown).' Requests=0');

        return self::SUCCESS;
    }

    /**
     * @param  list<array<string,mixed>>  $batch
     * @param  list<array<string,mixed>>  $inputs
     */
    private function finishBatch(string $feed, string $pending, array $batch, array $inputs, int $requests): int
    {
        $pairs = $targets = [];
        $rules = app(CatalogTitleRules::class);
        $approvals = app(CatalogTitleApprovals::class);
        foreach ($batch as $i => $item) {
            if ($collection = CatalogTitleRules::collection($inputs[$i])) {
                $inputs[$i]['protected_name'] ??= $collection;
            }
            if (isset($item['result']['ka'])) {
                $batch[$i]['result'] = $item['result'] = $rules->check($inputs[$i], $item['sku'], $item['result']);
            }
            foreach ($item['locales'] ?? ['ka', 'ru'] as $locale) {
                $result = $item['result'][$locale];
                if (! $result['flags']) {
                    continue;
                }
                if (! isset($item['result']['ka']) && $approvals->matches($inputs[$i], $locale, $result)) {
                    $batch[$i]['result'][$locale]['flags'] = [];

                    continue;
                }
                $id = count($pairs) + 1;
                $targets[$id] = [$i, $locale];
                $pairs[] = ['id' => $id, 'locale' => $locale, 'candidate' => $result['title'], 'checks' => $result['flags']] + $inputs[$i];
                if ($locale === 'ka') {
                    $pairs[array_key_last($pairs)]['russian'] = $item['result']['ru']['title'];
                }
            }
        }
        $disk = Storage::disk('local');
        $accepted = 0;
        if ($pairs && $this->option('second-pass')) {
            $fingerprint = hash('sha256', serialize($pairs));
            $audit = $batch[0]['audit'] ?? null;
            $verdicts = ($audit['fingerprint'] ?? null) === $fingerprint ? $audit['verdicts'] : [];
            foreach (array_chunk(array_slice($pairs, count($verdicts)), 2 * self::SIZE) as $chunk) {
                $key = trim((string) config('services.gemini.api_key'));
                if ($key === '') {
                    throw new RuntimeException('GEMINI_API_KEY is missing.');
                }
                $verdicts += $this->request(fn (): array => app(CatalogTitleReviewer::class)->reviewFlagged($chunk, $key), $requests);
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
                $candidate = $batch[$i]['result'];
                $candidate[$locale] = ['title' => $title, 'flags' => []];
                $checkedPair = $rules->check($inputs[$i], $batch[$i]['sku'], $candidate);
                $checked = $checkedPair[$locale];
                $reason = match (true) {
                    $verdict['decision'] === 'uncertain' => 'uncertain',
                    $verdict['decision'] === 'verified' => CatalogTitleReviewer::canVerify($locale, $original['flags'])
                        && $title !== '' && $title === $original['title'] && $checked['title'] === $title
                        && ! array_diff($checked['flags'], $original['flags']) ? null : 'failed_checks',
                    $verdict['decision'] !== ($model ? 'model' : 'correct') => 'wrong_action',
                    $title === '' => 'empty',
                    $model && $title !== $original['title'] => 'changed_name_title',
                    ! $model && $title === $original['title'] => 'unchanged',
                    ! $model && ($checked['flags'] || $checked['title'] === $original['title']) => 'failed_checks',
                    default => null,
                };
                if ($reason !== null) {
                    $rejected[] = $reason;

                    continue;
                }
                $batch[$i]['result'][$locale] = ['title' => $checked['title'], 'flags' => []];
                if ($locale === 'ru' && in_array('missing:sneakers', $checkedPair['ka']['flags'] ?? [], true)
                    && ! $batch[$i]['result']['ka']['flags']) {
                    $batch[$i]['result']['ka']['flags'][] = 'missing:sneakers';
                }
                $accepted++;
            }
            $this->info('Reviewed='.count($pairs).' Accepted='.$accepted.' Remaining='.(count($pairs) - $accepted));
            if ($rejected) {
                $this->line('Rejected='.json_encode(array_count_values($rejected), JSON_THROW_ON_ERROR));
            }
        }
        $this->saveTitles($feed, $batch, true, true, $requests);
        $archive = dirname($pending).'/processed/'.now()->utc()->format('Ymd-His-u').'.json';
        if (! $disk->move($pending, $archive)) {
            throw new RuntimeException('Cannot archive completed batch.');
        }
        $this->completed = true;

        return self::SUCCESS;
    }

    /**
     * @param  array<string,array{title:string,flags:list<string>}>  $results
     * @param  array<string,string>  $drafts
     */
    private function canConfirmNames(array $results, array $drafts): bool
    {
        foreach (['ka', 'ru'] as $locale) {
            if (! CatalogTitleReviewer::isNameCheck($results[$locale]['flags'])
                || $results[$locale]['title'] !== $drafts[$locale]) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string,mixed>  $input
     * @param  array{ka:string,ru:string}  $drafts
     * @param  array{checked:int,matched:int,eligible:int,blocked:array<string,int>}  $counts
     * @return array<string,array{title:string,flags:list<string>}>|null
     */
    private function checkNameDrafts(array $input, array $drafts, array &$counts): ?array
    {
        $registry = $this->option('registry-review');
        if ($registry) {
            $counts['checked']++;
            if (! isset($input['protected_name'])) {
                if (! $this->option('apply-registry') && $counts['checked'] - $counts['matched'] <= 2) {
                    $this->line(json_encode(['unmatched' => $input['source'], 'brand' => $input['brand']],
                        JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), null, OutputInterface::OUTPUT_RAW);
                }

                return null;
            }
            $counts['matched']++;
        }
        $pair = array_map(static fn (string $title): array => ['title' => $title, 'flags' => ['mixed']], $drafts);
        $checked = app(CatalogTitleTranslator::class)->recheckPair($input, $pair);
        if (! $registry) {
            return $this->canConfirmNames($checked, $drafts) ? $checked : null;
        }
        $issues = [];
        foreach (['ka', 'ru'] as $locale) {
            $flags = $checked[$locale]['flags'];
            if ($checked[$locale]['title'] !== $drafts[$locale]) {
                $flags[] = 'changed_title';
            }
            if ($flags) {
                $issues[$locale] = $flags;
            }
        }
        if ($issues) {
            $reasons = array_unique(array_merge(...array_values($issues)));
            sort($reasons);
            $reason = implode('|', $reasons);
            $counts['blocked'][$reason] = ($counts['blocked'][$reason] ?? 0) + 1;
            if (! $this->option('apply-registry') && $counts['matched'] - $counts['eligible'] <= 3) {
                $this->line(json_encode(['blocked' => $issues, 'source' => $input['source'],
                    'name' => $input['protected_name']] + $drafts,
                    JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), null, OutputInterface::OUTPUT_RAW);
            }

            return null;
        }
        $counts['eligible']++;

        return $checked;
    }

    /** @param array<int|string,bool> $seen
     * @return list<array<string,mixed>>
     */
    private function selectBatch(string $feed, array $seen, CatalogTermDictionary $dictionary, FeedEntityLocalizer $localizer, bool $retryReview): array
    {
        $terms = [];
        foreach (CatalogTitleMemory::translationLocales() as $locale) {
            if ($locale === 'en') {
                $terms['en'] = [];

                continue;
            }
            $terms[$locale] = DB::table('entity_translations')->where('entity_type', CatalogTermDictionary::TYPE)
                ->pluck('text_'.$locale, 'source_text')->filter()->all();
            if (! $terms[$locale]) {
                throw new RuntimeException('Import both glossaries first.');
            }
        }
        $batch = [];
        $window = $this->option('window');
        $write = $window && $this->option('process-next');
        $query = FeedProduct::query()->visible()->where('feed', $feed)->where('in_stock', true)
            ->select(['id', 'feed', 'sku', 'name', 'brand', 'model_code', 'category_path']);
        $registryReview = $this->option('registry-review');
        $namesOnly = $this->option('review-names') || $registryReview;
        if ($namesOnly) {
            $query->whereIn('sku', DB::table('catalog_title_memories')->select('sku')->where('feed', $feed)
                ->whereNotNull('current_key')->whereNull('editor_id')->where('status', 'review')->where('locale', 'ka'));
        }
        $audit = $registryReview && ! $this->option('apply-registry');
        $counts = ['checked' => 0, 'matched' => 0, 'eligible' => 0, 'blocked' => []];
        $fast = $window && ! config('services.gemini.georgian_titles');
        $size = $fast && ! Cache::has('translations:rotation:small:'.$feed) ? self::ROTATION_SIZE : self::SIZE;
        $scan = function (Collection $products) use ($feed, $dictionary, $localizer, $terms, $retryReview, $window, $write, $namesOnly, $registryReview, $audit, $fast, $size, &$counts, &$seen, &$batch): bool {
            $characters = 0;
            $known = DB::table('catalog_title_memories')->where('feed', $feed)->whereNotNull('current_key')
                ->whereIn('locale', CatalogTitleMemory::translationLocales())->whereIn('sku', $products->pluck('sku'))->get()->keyBy('current_key');
            $productsById = $products->keyBy('id');
            $eligible = $revisions = $matches = $outdated = [];
            $memory = app(CatalogTitleMemory::class);
            foreach ($terms as $locale => $map) {
                $inputs = [];
                foreach ($products as $product) {
                    $row = $known->get(CatalogTitleMemory::identity($feed, $product->sku, $locale));
                    if ($window && $row && $row->source !== $product->name) {
                        $outdated[$product->id][$locale] = $row->id;
                        $row = null;
                    }
                    if ($retryReview) {
                        if ($row && $row->status === 'review' && $row->source === $product->name
                            && $row->editor_id === null && ! isset($seen[$row->id])) {
                            $reasons = json_decode($row->reasons, true, flags: JSON_THROW_ON_ERROR);
                            if (in_array('manual', $reasons, true) || ($namesOnly && $reasons !== ['mixed'])) {
                                continue;
                            }
                            $eligible[$product->id][$locale] = $row->title;
                            $revisions[$product->id][$locale] = $row->id;
                        }
                    } elseif (! $row) {
                        $inputs[$product->id] = ['title' => $product->name];
                    }
                }
                foreach ($localizer->localizeCardTitles($inputs, $locale) as $id => $card) {
                    if ($locale === 'en') {
                        $eligible[$id]['en'] = $card['title'];

                        continue;
                    }
                    $assessment = $dictionary->assessTitle($productsById[$id], $card['title'], $locale, $map);
                    if ($window && $assessment['reason'] === 'candidate') {
                        $matches[$id][$locale] = $assessment['title'];
                    } elseif (in_array($assessment['reason'], ['missing_phrase', 'multiple_fragments', 'agreement', 'repeated_source_brand'], true)) {
                        $eligible[$id][$locale] = $card['title'];
                    }
                }
            }
            $glossary = $published = 0;
            $nameInputs = [];
            if ($namesOnly) {
                $pairs = [];
                foreach ($eligible as $id => $titles) {
                    if (count($titles) === 2) {
                        $pairs[] = ['sku' => $productsById[$id]->sku, 'input' => ['id' => $id] + CatalogTitleInputs::fromProduct($productsById[$id])];
                    }
                }
                $nameInputs = array_column(CatalogTitleInputs::withTerms($pairs, $dictionary, true), null, 'id');
            }
            foreach ($productsById as $id => $product) {
                if ($window) {
                    if ($glossary + count($matches[$id] ?? []) > 2 * $size
                        || ($fast && $batch && $characters + mb_strlen($product->name) > self::ROTATION_CHARACTERS)) {
                        break;
                    }
                    $this->nextCursor = $id;
                    if ($write) {
                        foreach ($outdated[$id] ?? [] as $locale => $revision) {
                            if (! $memory->archiveOutdated($product, $locale, $revision)) {
                                unset($matches[$id][$locale], $eligible[$id][$locale]);
                            }
                        }
                    }
                    foreach ($matches[$id] ?? [] as $locale => $translation) {
                        $glossary++;
                        if ($write && $memory->publishIfMissing($product, $locale, $translation, $this->option('defer-publication'))) {
                            $published++;
                            $this->dictionaryTitles++;
                            $this->languages[$locale]['published']++;
                        }
                    }
                }
                if (empty($eligible[$id])) {
                    continue;
                }
                $before = $eligible[$id];
                $locales = array_keys($before);
                if ($retryReview) {
                    foreach (CatalogTitleMemory::translationLocales() as $locale) {
                        if (! $known->has(CatalogTitleMemory::identity($feed, $product->sku, $locale))) {
                            $locales[] = $locale;
                        }
                    }
                }
                $input = CatalogTitleInputs::fromProduct($product);
                $fingerprint = hash('sha256', serialize([GeminiPilotClient::MODEL, $input]));
                if ((! $registryReview && isset($seen[$fingerprint])) || mb_strlen($input['source']) > 300) {
                    continue;
                }
                $entry = ['sku' => $product->sku, 'fingerprint' => $fingerprint, 'input' => ['id' => $id] + $input,
                    'before' => $before, 'locales' => $locales, 'revisions' => $revisions[$id] ?? []];
                foreach (array_diff(CatalogTitleMemory::translationLocales(), $locales) as $locale) {
                    $saved = $known->get(CatalogTitleMemory::identity($feed, $product->sku, $locale));
                    if ($saved && $saved->source === $product->name && in_array($saved->status, ['confirmed', 'automatic'], true) && trim((string) $saved->title) !== '') {
                        $entry['saved'][$locale] = $saved->title;
                    } elseif ($write && isset($matches[$id][$locale])) {
                        $entry['saved'][$locale] = $matches[$id][$locale];
                    }
                }
                if ($namesOnly) {
                    if (! isset($nameInputs[$id])) {
                        continue;
                    }
                    $checked = $this->checkNameDrafts($nameInputs[$id], $before, $counts);
                    if ($checked === null) {
                        continue;
                    }
                    if ($audit) {
                        if ($counts['eligible'] <= self::SIZE) {
                            $this->line(json_encode(['sku' => $product->sku, 'source' => $input['source'],
                                'name' => $nameInputs[$id]['protected_name']] + $before,
                                JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), null, OutputInterface::OUTPUT_RAW);
                        }

                        continue;
                    }
                    $entry['result'] = $checked;
                }
                $seen[$fingerprint] = true;
                $batch[] = $entry;
                $characters += mb_strlen($product->name);
                if (count($batch) === $size) {
                    break;
                }
            }
            if ($window) {
                if ($this->nextCursor === $products->last()?->id && $products->count() < self::PAGE_SIZE) {
                    $this->nextCursor = 0;
                }
                $label = $this->option('defer-publication') ? 'PendingByGlossary' : 'PublishedByGlossary';
                $this->line("Feed={$feed} Sample=".$products->count()." Glossary={$glossary} Gemini=".count($batch)." {$label}={$published}");
            }

            return count($batch) < $size;
        };
        if ($window) {
            $cursor = (int) Cache::get('translations:rotation:cursor:'.$feed, 0);
            $scan($query->when($cursor > 0, fn ($query) => $query->where('id', '<', $cursor))
                ->orderByDesc('id')->limit(self::PAGE_SIZE)->get());
        } else {
            $query->chunkById(self::PAGE_SIZE, $scan);
        }
        if ($audit) {
            if ($counts['blocked']) {
                arsort($counts['blocked']);
                $this->line('BlockedPairs='.json_encode($counts['blocked'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), null, OutputInterface::OUTPUT_RAW);
            }
            $this->info("Feed={$feed} MixedPairs={$counts['checked']} Matched={$counts['matched']} Eligible={$counts['eligible']} Requests=0 Published=0");
        }

        return $batch;
    }

    /** @param list<array<string,mixed>> $rows */
    private function saveTitles(string $feed, array $rows, bool $publish, bool $queue, int $requests): void
    {
        $memory = app(CatalogTitleMemory::class);
        $counts = DB::transaction(function () use ($feed, $rows, $memory, $publish, $queue): array {
            $counts = ['ka' => 0, 'ru' => 0, 'en' => 0, 'queued_en' => 0, 'flagged' => 0, 'queued_ka' => 0, 'queued_ru' => 0, 'stale' => 0, 'existing' => 0];
            $products = FeedProduct::query()->visible()->where('in_stock', true)->where('feed', $feed)
                ->whereIn('id', array_column(array_column($rows, 'input'), 'id'))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($rows as $row) {
                $id = $row['input']['id'];
                $product = $products->get($id);
                if (! $product || $product->sku !== $row['sku'] || $row['input'] !== ['id' => $id] + CatalogTitleInputs::fromProduct($product)) {
                    $counts['stale'] += count($row['locales'] ?? ['ka', 'ru']);

                    continue;
                }
                foreach ($row['locales'] ?? ['ka', 'ru'] as $locale) {
                    if ($locale === 'ka' && isset($row['saved']['ru']) && $memory->published($product, 'ru') !== $row['saved']['ru']) {
                        $counts['stale']++;

                        continue;
                    }
                    $result = $row['result'][$locale];
                    $revision = $row['revisions'][$locale] ?? null;
                    if ($revision !== null) {
                        if ($result['flags']) {
                            $counts['flagged']++;
                        } elseif ($publish && $memory->publishReviewed($product, $locale, $result['title'], $revision, $this->option('defer-publication'))) {
                            $counts[$locale]++;
                        } else {
                            $counts['existing']++;
                        }

                        continue;
                    }
                    if ($result['flags'] !== []) {
                        $counts['flagged']++;
                        if ($queue) {
                            $added = $memory->queueIfMissing($product, $locale, $result['title'], $result['flags']);
                            $counts[$added ? 'queued_'.$locale : 'existing']++;
                        }
                    } elseif (! $publish) {
                        continue;
                    } elseif ($memory->publishIfMissing($product, $locale, $result['title'], $this->option('defer-publication'))) {
                        $counts[$locale]++;
                    } else {
                        $counts['existing']++;
                    }
                }
            }

            return $counts;
        });
        $this->automaticTitles = $counts['ka'] + $counts['ru'] + $counts['en'];
        $this->queuedTitles = $counts['queued_ka'] + $counts['queued_ru'] + $counts['queued_en'];
        foreach (CatalogTitleMemory::translationLocales() as $locale) {
            $this->languages[$locale]['published'] += $counts[$locale];
            $this->languages[$locale]['queued'] += $counts['queued_'.$locale];
        }
        $inactive = config('services.gemini.georgian_titles') ? 'en' : 'ka';
        unset($counts[$inactive], $counts['queued_'.$inactive]);
        $label = $this->option('defer-publication') ? 'Pending' : 'Published';
        $this->info($label.'='.$this->automaticTitles.' Requests='.$requests.' Queued='.$this->queuedTitles.' '.json_encode($counts, JSON_THROW_ON_ERROR));
    }

    /** @param list<array<string,mixed>> $rows */
    private function displayRows(array $rows, int $requests): int
    {
        $flagged = 0;
        $possibleModels = 0;
        foreach ($rows as $row) {
            $result = $row['result'] ?? null;
            $locales = $row['locales'] ?? ['ka', 'ru'];
            if ($result) {
                $result = array_intersect_key($result, array_flip($locales));
            }
            if ($result && array_filter(array_column($result, 'flags'))) {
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
