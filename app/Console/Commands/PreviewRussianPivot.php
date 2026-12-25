<?php

namespace App\Console\Commands;

use App\Models\FeedProduct;
use App\Services\Feeds\CatalogPivotAudit;
use App\Services\Feeds\CatalogRussianPivot;
use App\Services\Feeds\CatalogTermDictionary;
use App\Services\Feeds\CatalogTitleInputs;
use App\Services\Feeds\GeminiPilotClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;

#[Signature('translations:preview-pivot
    {--feed=* : Up to five feeds, 20 current KA reviews with RU titles each}
    {--run-free : Translate uncached samples using the shared Gemini quota}
    {--recheck : Compare saved direct and pivot drafts against current catalog data offline}
    {--show : Show all saved comparisons offline}')]
#[Description('Compare Georgian drafts with Russian-based translations without publishing or editing the queue')]
class PreviewRussianPivot extends Command
{
    public function handle(CatalogRussianPivot $pivot, CatalogTermDictionary $dictionary): int
    {
        $feeds = array_unique($this->option('feed') ?: ['hionidis', 'adidas', 'epapoutsia', 'notino', 'pharm24']);
        $run = $this->option('run-free');
        $show = $this->option('show');
        $audit = $this->option('recheck');
        if ((($show || $audit) && $run) || count($feeds) > 5 || preg_grep('/^[a-z0-9_-]{1,64}$/D', $feeds, PREG_GREP_INVERT)) {
            return self::INVALID;
        }
        $lock = Cache::lock('translations:pilot:ka-v2', 600);
        if ($run && ! $lock->get()) {
            $this->error('Another translation pilot is running.');

            return self::FAILURE;
        }
        $requests = 0;
        try {
            $disk = Storage::disk('local');
            foreach ($feeds as $feed) {
                $path = "translations/pivot/{$feed}.json";
                $saved = json_decode($disk->get($path) ?? '', true);
                if ($audit) {
                    if (! is_array($saved['rows'] ?? null)) {
                        throw new RuntimeException("No valid saved sample for {$feed}.");
                    }
                    $this->auditReport($feed, $saved['rows'], $show);

                    continue;
                }
                if ($show) {
                    $this->report($feed, $saved['rows'] ?? [], true);

                    continue;
                }
                $items = $this->sample($feed, $dictionary);
                $hash = hash('sha256', serialize([GeminiPilotClient::MODEL, CatalogRussianPivot::VERSION, $items]));
                $cached = ($saved['hash'] ?? null) === $hash;
                if (! $run || ! $items) {
                    $this->line("Feed={$feed} Sample=".count($items).' Cached='.(int) $cached);

                    continue;
                }
                if (! $cached) {
                    $key = trim((string) config('services.gemini.api_key'));
                    if ($key === '') {
                        throw new RuntimeException('GEMINI_API_KEY is missing.');
                    }
                    $rows = $pivot->compare($items, $key);
                    $requests++;
                    $saved = compact('hash', 'rows');
                    if (! $disk->put($path, json_encode($saved, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))) {
                        throw new RuntimeException("Cannot save {$path}.");
                    }
                }
                $this->report($feed, $saved['rows'], false);
            }
            $this->info("Requests={$requests} Published=0 Queued=0");

            return self::SUCCESS;
        } catch (RuntimeException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        } finally {
            if ($run) {
                $lock->release();
            }
        }
    }

    /** @param list<array<string,mixed>> $saved */
    private function auditReport(string $feed, array $saved, bool $all): void
    {
        $rows = app(CatalogPivotAudit::class)->replay($feed, $saved);
        $direct = $pivot = $extra = $shown = 0;
        $changes = $blocked = [];
        foreach ($rows as $row) {
            $directOk = ! $row['ru_flags'] && ! $row['direct_flags'];
            $pivotOk = ! $row['ru_flags'] && ! $row['pivot_flags'];
            $direct += (int) $directOk;
            $pivot += (int) $pivotOk;
            $extra += (int) ($pivotOk && ! $directOk);
            array_push($changes, ...$row['changes']);
            if (! $directOk && ! $pivotOk) {
                array_push($blocked, ...array_unique([...$row['ru_flags'], ...$row['pivot_flags']]));
            }
            if ($all || ($shown < 2 && $row['changes'] && ($directOk || $pivotOk))) {
                $this->output->writeln(json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
                $shown++;
            }
        }
        $this->info("Feed={$feed} Checked=".count($rows).' Stale='.(count($saved) - count($rows))." DirectPairs={$direct} PivotPairs={$pivot} PivotOnly={$extra} Either=".($direct + $extra));
        $this->line('Changes='.json_encode(array_count_values($changes)).' BlockedPivot='.json_encode(array_count_values($blocked), JSON_UNESCAPED_UNICODE));
    }

    /** @return list<array<string,mixed>> */
    private function sample(string $feed, CatalogTermDictionary $dictionary): array
    {
        $products = FeedProduct::query()->visible()->where('feed_products.feed', $feed)->where('in_stock', true)
            ->join('catalog_title_memories as ka', 'ka.sku', '=', 'feed_products.sku')
            ->join('catalog_title_memories as ru', 'ru.sku', '=', 'feed_products.sku')
            ->where('ka.feed', $feed)->where('ru.feed', $feed)
            ->where('ka.locale', 'ka')->where('ru.locale', 'ru')
            ->whereNotNull('ka.current_key')->whereNotNull('ru.current_key')
            ->whereNotNull('ka.title')->whereNotNull('ru.title')
            ->whereColumn('ka.source', 'feed_products.name')->whereColumn('ru.source', 'feed_products.name')
            ->where('ka.status', 'review')->whereNull('ka.editor_id')
            ->orderBy('ka.id')->limit(250)
            ->get(['feed_products.id', 'feed_products.sku', 'name', 'feed_products.brand', 'model_code', 'category_path',
                'ka.source as ka_source', 'ru.source as ru_source', 'ka.title as ka', 'ru.title as ru',
                'ka.reasons as ka_reasons', 'ru.reasons as ru_reasons', 'ru.status as ru_status']);
        $batch = [];
        $seen = [];
        foreach ($products as $product) {
            $reasons = json_decode($product->ru_reasons, true, flags: JSON_THROW_ON_ERROR);
            if ($product->ka_source !== $product->name || $product->ru_source !== $product->name
                || isset($seen[$product->name]) || mb_strlen($product->name) > 300 || mb_strlen($product->ru) > 500
                || ! preg_match('/[а-яё]/iu', $product->ru) || preg_match('/[{}<>\p{Cc}]/u', $product->ru)
                || in_array('manual', $reasons, true) || in_array('manual', json_decode($product->ka_reasons, true, flags: JSON_THROW_ON_ERROR), true)) {
                continue;
            }
            $seen[$product->name] = true;
            $batch[] = [
                'sku' => $product->sku, 'input' => ['id' => $product->id] + CatalogTitleInputs::fromProduct($product),
                'ka' => $product->ka, 'ru' => $product->ru, 'ru_reasons' => $reasons, 'ru_status' => $product->ru_status,
            ];
            if (count($batch) === 20) {
                break;
            }
        }
        foreach (CatalogTitleInputs::withTerms($batch, $dictionary, true) as $i => $input) {
            $batch[$i]['input'] = $input;
        }

        return $batch;
    }

    /** @param list<array<string,mixed>> $rows */
    private function report(string $feed, array $rows, bool $all): void
    {
        $changed = $words = $before = $strict = $relaxed = $eligible = $shown = 0;
        foreach ($rows as $row) {
            $different = $row['after'] !== '' && $row['after'] !== $row['before'];
            $changed += (int) $different;
            preg_match_all('/\p{Georgian}+/u', $row['before'], $oldWords);
            preg_match_all('/\p{Georgian}+/u', $row['after'], $newWords);
            $descriptionChanged = $different && $newWords[0] !== [] && $oldWords[0] !== $newWords[0];
            $words += (int) $descriptionChanged;
            $before += (int) ! $row['before_flags'];
            $strict += (int) ! $row['strict'];
            $relaxed += (int) ! $row['relaxed'];
            $eligible += (int) (! $row['relaxed'] && ! $row['ru_flags'] && ! array_diff($row['ru_reasons'], ['mixed']));
            if ($all || ($descriptionChanged && $shown < 2)) {
                $this->output->writeln(json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
                $shown++;
            }
        }
        $this->info("Feed={$feed} Rows=".count($rows)." Changed={$changed} GeorgianChanged={$words} BeforeClean={$before} StrictClean={$strict} RelaxedClean={$relaxed} PairClean={$eligible}");
    }
}
