<?php

namespace App\Console\Commands;

use App\Models\FeedProduct;
use App\Services\Feeds\CatalogTitleHints;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

#[Signature('translations:learn {--apply : Index eligible earlier confirmations without changing titles}')]
#[Description('Count editor confirmations and reusable KA/RU catalog descriptions')]
class LearnCatalogTerms extends Command
{
    public function handle(CatalogTitleHints $hints): int
    {
        $apply = $this->option('apply');
        $eligible = $updated = $ready = ['ka' => 0, 'ru' => 0];
        DB::table('catalog_title_memories as m')
            ->join('feed_products as p', function (JoinClause $join): void {
                $join->on('p.feed', 'm.feed')->on('p.sku', 'm.sku');
            })
            ->whereNotNull('m.current_key')->whereNotNull('m.editor_id')->where('m.status', 'confirmed')
            ->whereIn('m.locale', ['ka', 'ru'])->whereNull('m.term_key')
            ->select(['m.id', 'm.locale', 'm.source', 'm.title', 'p.name', 'p.brand', 'p.category_path', 'p.model_code'])
            ->chunkById(250, function (Collection $rows) use ($hints, $apply, &$eligible, &$updated): void {
                foreach ($rows as $row) {
                    if ($row->name !== $row->source) {
                        continue;
                    }
                    $product = (new FeedProduct)->setRawAttributes((array) $row);
                    $term = $hints->extract($product, $row->locale, $row->title);
                    if (! $term) {
                        continue;
                    }
                    $eligible[$row->locale]++;
                    if ($apply) {
                        $updated[$row->locale] += DB::table('catalog_title_memories')
                            ->where('id', $row->id)->whereNotNull('current_key')->whereNull('term_key')
                            ->where('status', 'confirmed')->whereNotNull('editor_id')
                            ->update(['term_key' => $term['key'], 'term_translation' => $term['translation'],
                                'brand' => mb_strtolower(trim($row->brand))]);
                    }
                }
            }, 'm.id', 'id');

        DB::table('catalog_title_memories')->whereNotNull('current_key')->whereNotNull('term_key')
            ->where('status', 'confirmed')->distinct()->select('term_key')
            ->chunkById(250, function (Collection $rows) use ($hints, &$ready): void {
                foreach ($hints->consensus($rows->pluck('term_key')->all()) as $terms) {
                    foreach (array_keys($terms) as $locale) {
                        $ready[$locale]++;
                    }
                }
            }, 'term_key');

        foreach ($ready as $locale => $count) {
            $this->info("Locale={$locale} Eligible={$eligible[$locale]} Indexed={$updated[$locale]} Ready={$count}");
        }

        return self::SUCCESS;
    }
}
