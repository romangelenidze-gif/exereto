<?php

namespace App\Console\Commands;

use App\Models\EntityTranslation;
use App\Models\FeedProduct;
use App\Services\Feeds\FeedEntityLocalizer;
use App\Services\Feeds\FeedVariantGrouper;
use App\Services\Feeds\TitlePhraseCoverage;
use App\Services\Feeds\TranslationPilotQuota;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

#[Signature('translations:inventory {--json : Include up to 1000 ranked words and phrases in JSON}')]
#[Description('Measure title reuse, Georgian review signals and terminology coverage without catalog writes or API calls')]
class AuditTranslationInventory extends Command
{
    public function handle(FeedEntityLocalizer $localizer, TitlePhraseCoverage $coverage): int
    {
        $dictionary = FeedProduct::loadTranslationDictionary('ka', stream: true);
        $products = FeedProduct::query()->visible()->where('in_stock', true)
            ->select(['id', 'feed', 'name', 'sku', 'brand', 'model_code', 'category_path', 'category_id', 'colour', 'specs'])->lazyById(1000);
        $feeds = $exact = $normalized = $inputs = $titleModels = [];
        foreach ($products as $product) {
            $feed = $product->feed;
            $feeds[$feed] ??= array_fill_keys(['products', 'empty', 'brand', 'model', 'category_path', 'category_id', 'all_context', 'greek', 'missing_script', 'mixed', 'no_signal', 'ka_full_match'], 0);
            $feeds[$feed]['products']++;
            $source = html_entity_decode((string) $product->name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $brand = trim((string) $product->brand);
            $model = trim((string) $product->model_code);
            if (str_starts_with($model, FeedVariantGrouper::GENERATED_PREFIX)) {
                $model = '';
            }
            $category = trim((string) $product->category_path);
            $feeds[$feed]['brand'] += (int) ($brand !== '');
            $feeds[$feed]['model'] += (int) ($model !== '');
            $feeds[$feed]['category_path'] += (int) ($category !== '');
            $feeds[$feed]['category_id'] += (int) ($product->category_id !== null);
            $feeds[$feed]['all_context'] += (int) ($brand !== '' && $model !== '' && $category !== '');
            $source = trim(preg_replace('/\s+/u', ' ', $source));
            if ($source === '') {
                $feeds[$feed]['empty']++;

                continue;
            }

            $exact[hash('sha256', $product->name, true)] = true;
            $normalized[hash('sha256', mb_strtolower($source), true)] = true;
            $key = hash('sha256', serialize([$source, $brand, $model, $category, $product->category_id]), true);
            $modelInTitle = $model !== '' && preg_match('~(?<![\pL\pN])'.preg_quote($model, '~').'(?![\pL\pN])~iu', $source);
            $titleModels[hash('sha256', serialize([$source, $brand, $modelInTitle ? $model : '', $category, $product->category_id]), true)] = true;
            $title = $localizer->localizeProduct($product, 'ka', $dictionary)['title'];
            $full = $dictionary['title_prefix'][EntityTranslation::hash($source)] ?? '';
            $feeds[$feed]['ka_full_match'] += (int) ($full === $title && preg_match('/\p{Georgian}/u', $full));
            $identifiers = array_filter([$brand, $model, trim((string) $product->sku)], static fn (string $v): bool => $v !== '');
            usort($identifiers, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
            foreach ($identifiers as $identifier) {
                $pattern = '~(?<![\pL\pN])'.preg_quote($identifier, '~').'(?![\pL\pN])~iu';
                $source = preg_replace($pattern, ' | ', $source);
                $title = preg_replace($pattern, ' ', $title);
            }
            $coverage->add(preg_replace('/[^\pL\pM\pN\s’\'-]+/u', ' | ', $source));

            $georgian = preg_match('/\p{Georgian}/u', $title);
            $greek = FeedEntityLocalizer::containsGreek(preg_replace('/(?<=\d)μ(?=[glmsA])/u', '', $title));
            $missing = ! $georgian && preg_match('/\pL/u', $title);
            $mixed = $georgian && preg_match('/(?<![\pL\pN-])[a-z]{3,}(?:-[a-z]+)*(?![\pL\pN-])/iu', $title);
            $feeds[$feed]['greek'] += (int) $greek;
            $feeds[$feed]['missing_script'] += (int) $missing;
            $feeds[$feed]['mixed'] += (int) $mixed;
            $feeds[$feed]['no_signal'] += (int) ! ($greek || $missing || $mixed);
            $inputs[$key] = max($inputs[$key] ?? 0, $greek || $missing ? 2 : (int) $mixed);
        }
        if (! $feeds) {
            $this->error('No visible in-stock products found.');

            return self::FAILURE;
        }
        ksort($feeds);
        $total = [];
        foreach (array_keys(reset($feeds)) as $field) {
            $total[$field] = array_sum(array_column($feeds, $field));
        }
        $total['distinct_raw'] = count($exact);
        $total['distinct_normalized'] = count($normalized);
        $total['distinct_inputs'] = count($inputs);
        $total['inputs_without_external_models'] = count($titleModels);
        $counts = array_count_values($inputs);
        unset($inputs, $exact, $normalized, $titleModels, $dictionary);
        $daily = TranslationPilotQuota::dailyLimit();
        $plans = [];
        $scenarios = [
            'greek_or_missing' => $counts[2] ?? 0,
            'including_mixed' => ($counts[2] ?? 0) + ($counts[1] ?? 0),
            'all' => $total['distinct_inputs'],
            'all_without_external_models' => $total['inputs_without_external_models'],
        ];
        foreach ($scenarios as $label => $titles) {
            $requests = (int) ceil($titles / 20);
            $plans[$label] = ['titles' => $titles, 'requests' => $requests, 'days' => $daily > 0 ? (int) ceil($requests / $daily) : null];
        }
        $terms = $coverage->report();
        if ($this->option('json')) {
            $this->output->writeln(json_encode(compact('total', 'feeds', 'daily', 'plans', 'terms'), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        }
        foreach ($feeds as $feed => $stats) {
            $this->line($feed.' '.json_encode($stats));
        }
        $this->info('TOTAL '.json_encode($total));
        $this->line("KA script signals only. Estimates at 20 titles/request and {$daily} requests/day, excluding retries.");
        foreach ($plans as $label => $plan) {
            $this->line($label.' '.json_encode($plan));
        }
        foreach ($terms as $label => $group) {
            $this->line("{$label} distinct={$group['distinct']} repeated={$group['repeated']} products with at least one match=".json_encode($group['covered']));
            $this->line('Top 10 '.json_encode(array_slice($group['top'], 0, 10, true), JSON_UNESCAPED_UNICODE));
        }

        return self::SUCCESS;
    }
}
