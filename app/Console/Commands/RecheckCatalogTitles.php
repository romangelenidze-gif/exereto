<?php

namespace App\Console\Commands;

use App\Models\FeedProduct;
use App\Services\Feeds\CatalogTermDictionary;
use App\Services\Feeds\CatalogTitleInputs;
use App\Services\Feeds\CatalogTitleMemory;
use App\Services\Feeds\CatalogTitleRules;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\OutputInterface;

#[Signature('translations:recheck-queue {--feed= : Only this feed} {--apply : Publish eligible pending drafts} {--examples=2 : Examples per feed} {--blocked=0 : Show blocked examples per feed}')]
#[Description('Recheck pending catalog titles offline, dry run by default')]
class RecheckCatalogTitles extends Command
{
    public function handle(CatalogTitleRules $rules, CatalogTermDictionary $dictionary, CatalogTitleMemory $memory): int
    {
        $pending = DB::table('catalog_title_memories')->whereNotNull('current_key')
            ->whereIn('locale', CatalogTitleMemory::translationLocales())->where('status', 'review');
        if ($this->option('feed') !== null) {
            $pending->where('feed', $this->option('feed'));
        }
        $apply = $this->option('apply');
        $queueSize = fn (): int => DB::query()->fromSub((clone $pending)->select('feed', 'sku')->distinct(), 'products')->count();
        $before = $queueSize();
        $catalog = FeedProduct::query()->visible()->where('in_stock', true);
        if ($this->option('feed') !== null) {
            $catalog->where('feed', $this->option('feed'));
        }
        $covered = (clone $catalog)->whereExists(function (Builder $query): void {
            $query->selectRaw('1')->from('catalog_title_memories as m')
                ->whereNotNull('m.current_key')->whereIn('m.locale', CatalogTitleMemory::translationLocales())
                ->whereColumn('m.feed', 'feed_products.feed')->whereColumn('m.sku', 'feed_products.sku')
                ->whereColumn('m.source', 'feed_products.name');
        })->count();
        $paired = config('services.gemini.georgian_titles');
        $this->line("Catalog={$catalog->count()} ".($paired ? 'WithCurrentKAorRU' : 'WithCurrentRUorEN')."={$covered} QueueBefore={$before}");
        $examples = max(0, min(100, (int) $this->option('examples')));
        $total = 0;
        $published = 0;
        $cleared = 0;
        $recovered = 0;
        $limit = max(0, min(20, (int) $this->option('blocked')));
        $reasons = $skips = [];
        foreach ((clone $pending)->distinct()->orderBy('feed')->pluck('feed') as $feed) {
            $samples = [];
            $checked = $eligible = $shown = $saved = $skipped = 0;
            $skus = (clone $pending)->where('feed', $feed)->distinct()->pluck('sku');
            foreach ($skus->chunk(100) as $keys) {
                $products = FeedProduct::query()->visible()->where('in_stock', true)->where('feed', $feed)
                    ->whereIn('sku', $keys)->get(['id', 'feed', 'sku', 'name', 'brand', 'model_code', 'category_path'])->keyBy('sku');
                $known = DB::table('catalog_title_memories')->whereNotNull('current_key')->where('feed', $feed)
                    ->whereIn('sku', $keys)->whereIn('locale', CatalogTitleMemory::translationLocales())->get()->keyBy('current_key');
                $batch = [];
                foreach ($keys as $sku) {
                    $product = $products->get($sku);
                    if (! $product) {
                        $skipped++;
                        $skips[] = 'not_visible_or_out_of_stock';

                        continue;
                    }
                    $pair = $rows = [];
                    $skip = null;
                    foreach (CatalogTitleMemory::translationLocales() as $locale) {
                        $row = $known->get(CatalogTitleMemory::identity($feed, $sku, $locale));
                        if (! $paired && $row?->status !== 'review') {
                            continue;
                        }
                        if (! $row || $row->source !== $product->name || trim((string) $row->title) === '') {
                            $skip = ! $row ? 'missing_'.$locale : ($row->source !== $product->name ? 'stale_'.$locale : 'empty_'.$locale);
                            break;
                        }
                        $flags = json_decode($row->reasons, true, flags: JSON_THROW_ON_ERROR);
                        if (in_array('manual', $flags, true) || ($row->status === 'review' && $row->editor_id !== null)) {
                            $skip = 'manual_'.$locale;
                            break;
                        }
                        $rows[$locale] = $row;
                        $pair[$locale] = ['title' => $row->title, 'flags' => $flags];
                    }
                    if ($skip || ! $pair) {
                        $skips[] = $skip ?? 'changed';
                        $skipped++;

                        continue;
                    }
                    $batch[] = compact('sku', 'rows', 'pair') + ['input' => CatalogTitleInputs::fromProduct($product)];
                }
                foreach (CatalogTitleInputs::withTerms($batch, $dictionary, true) as $i => $input) {
                    $item = $batch[$i];
                    $checked++;
                    $repairs = [];
                    $result = $rules->check($input, $item['sku'], $item['pair'], $repairs);
                    $ready = [];
                    $pendingLocales = 0;
                    foreach ($item['rows'] as $locale => $row) {
                        if ($row->status !== 'review') {
                            continue;
                        }
                        $pendingLocales++;
                        $flags = $item['pair'][$locale]['flags'];
                        $fixedTerms = $locale === 'ka' ? $repairs : [];
                        $title = $result[$locale]['title'];
                        $blocked = $result[$locale]['flags'];
                        if (! $blocked) {
                            $prior = array_diff($flags, ['mixed', 'added_brand', 'added_model', 'numbers', 'terminology'], $fixedTerms);
                            foreach ($prior as $reason) {
                                if (! $paired && $reason === 'codes' && in_array('added_model', $flags, true)
                                    && $input['model'] !== '' && mb_stripos($row->title, $input['model']) !== false
                                    && mb_stripos($title, $input['model']) === false) {
                                    continue;
                                }
                                if (! $paired && str_starts_with($reason, 'possible_model:')) {
                                    $name = trim(substr($reason, strlen('possible_model:')));
                                    $pattern = '~(?<![\pL\pN])'.preg_quote($name, '~').'(?![\pL\pN])~u';
                                    if ($name !== '' && preg_match($pattern, $row->source) && preg_match($pattern, $title)) {
                                        continue;
                                    }
                                }
                                if (! $paired && str_starts_with($reason, 'term:') && isset($input['terms'][substr($reason, 5)][$locale])) {
                                    continue;
                                }
                                $blocked[] = 'prior/'.$reason;
                            }
                            if (! $flags) {
                                $blocked[] = 'no_prior_reason';
                            } elseif (array_intersect(['numbers', 'added_model'], $flags) && ($title === $row->title || ! in_array('added_model', $flags, true))) {
                                $blocked[] = 'unverified_identifier';
                            }
                        }
                        if ($blocked) {
                            $group = implode('|', array_unique(array_map(static fn (string $flag): string => explode(':', $flag, 2)[0], $blocked)));
                            $reasons[$locale][$group] = ($reasons[$locale][$group] ?? 0) + 1;
                            if (count($samples) < $limit && ! isset($samples[$group])) {
                                $samples[$group] = true;
                                $this->output->writeln(json_encode(['feed' => $feed, 'sku' => $item['sku'], 'source' => $row->source,
                                    'locale' => $locale, 'model' => $input['model'], 'blocked' => $blocked, 'prior' => $flags, 'pair' => $result], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), OutputInterface::OUTPUT_RAW);
                            }

                            continue;
                        }
                        $eligible++;
                        $recovered += (int) (bool) $fixedTerms;
                        if ($shown++ < $examples) {
                            $this->output->writeln(json_encode(['feed' => $feed, 'sku' => $item['sku'], 'locale' => $locale, 'source' => $row->source, 'before' => $row->title, 'after' => $title], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), OutputInterface::OUTPUT_RAW);
                        }
                        $ready[$locale] = $title;
                    }
                    if ($ready) {
                        $count = $apply ? $this->publish($products[$item['sku']], $item['rows'], $ready, $memory) : count($ready);
                        $saved += $apply ? $count : 0;
                        $cleared += (int) ($count === $pendingLocales);
                    }
                }
            }
            $total += $eligible;
            $published += $saved;
            $this->line("Feed={$feed} Products={$skus->count()} Paired={$checked} Skipped={$skipped} Eligible={$eligible} Published={$saved}");
        }
        foreach ($reasons as $locale => $counts) {
            arsort($counts);
            $this->line("Blocked={$locale} Titles=".array_sum($counts).' Top='.json_encode(array_slice($counts, 0, 10, true), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        }
        $this->line('SkippedProducts='.count($skips).' Reasons='.json_encode(array_count_values($skips), JSON_THROW_ON_ERROR));
        $this->info(($apply ? 'Applied' : 'Preview')." Eligible={$total} Published={$published} Requests=0 ClearedProducts={$cleared} EligibleTermRepairs={$recovered}");
        $this->line('QueueAfter='.$queueSize().($apply ? '' : ' ProjectedQueue='.max(0, $before - $cleared)));

        return self::SUCCESS;
    }

    /**
     * @param  array<string,object>  $rows
     * @param  array<string,string>  $ready
     */
    private function publish(FeedProduct $product, array $rows, array $ready, CatalogTitleMemory $memory): int
    {
        return DB::transaction(function () use ($product, $rows, $ready, $memory): int {
            $fresh = FeedProduct::query()->lockForUpdate()->find($product->id);
            if (! $fresh || CatalogTitleInputs::fromProduct($fresh) !== CatalogTitleInputs::fromProduct($product)) {
                return 0;
            }
            $current = DB::table('catalog_title_memories')->whereIn('id', array_column($rows, 'id'))
                ->whereNotNull('current_key')->lockForUpdate()->get();
            if ($current->count() !== count($rows)) {
                return 0;
            }
            $saved = 0;
            foreach ($ready as $locale => $title) {
                $saved += (int) $memory->publishReviewed($product, $locale, $title, $rows[$locale]->id);
            }

            return $saved;
        });
    }
}
