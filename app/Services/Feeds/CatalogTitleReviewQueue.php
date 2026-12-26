<?php

namespace App\Services\Feeds;

use App\Models\FeedProduct;
use Illuminate\Support\Facades\DB;

final class CatalogTitleReviewQueue
{
    public function __construct(
        private readonly CatalogTitleMemory $memory,
        private readonly CatalogTermDictionary $dictionary,
        private readonly FeedEntityLocalizer $localizer,
    ) {}

    /** @param list<string> $imported */
    public function afterSync(array $imported): int
    {
        if (! in_array('hionidis', $imported, true)) {
            return 0;
        }

        $terms = [];
        foreach (CatalogTitleMemory::translationLocales() as $locale) {
            if ($locale === 'en') {
                continue;
            }
            $terms[$locale] = DB::table('entity_translations')->where('entity_type', CatalogTermDictionary::TYPE)
                ->pluck('text_'.$locale, 'source_text')->filter()->all();
        }
        $published = 0;
        FeedProduct::query()->visible()->where('feed', 'hionidis')->where('in_stock', true)
            ->select(['id', 'feed', 'sku', 'name', 'brand', 'model_code'])
            ->chunkById(250, function ($products) use ($terms, &$published): void {
                $known = DB::table('catalog_title_memories')->where('feed', 'hionidis')->whereNotNull('current_key')
                    ->whereIn('sku', $products->pluck('sku'))->get(['id', 'current_key', 'source'])->keyBy('current_key');
                $byId = $products->keyBy('id');
                foreach ($terms as $locale => $map) {
                    $inputs = [];
                    foreach ($products as $product) {
                        $key = CatalogTitleMemory::identity($product->feed, $product->sku, $locale);
                        $previous = $known->get($key);
                        if ($previous && ($previous->source === $product->name
                            || ! $this->memory->archiveOutdated($product, $locale, $previous->id))) {
                            continue;
                        }
                        if ($map) {
                            $inputs[$product->id] = ['title' => $product->name];
                        }
                    }
                    foreach ($this->localizer->localizeCardTitles($inputs, $locale) as $id => $card) {
                        $product = $byId[$id];
                        $title = $this->dictionary->completeTitle($product, $card['title'], $locale, $map);
                        if ($title !== null && $this->memory->publishIfMissing($product, $locale, $title)) {
                            $published++;
                        }
                    }
                }
            });

        return $published;
    }
}
