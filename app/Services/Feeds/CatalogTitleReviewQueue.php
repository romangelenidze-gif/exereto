<?php

namespace App\Services\Feeds;

use App\Models\FeedProduct;
use Illuminate\Support\Facades\DB;

final class CatalogTitleReviewQueue
{
    private const NEW_PER_SYNC = 50;

    public function __construct(
        private readonly CatalogTitleMemory $memory,
        private readonly CatalogTitleTranslator $translator,
        private readonly FeedEntityLocalizer $localizer,
    ) {}

    /** @param list<string> $imported */
    public function afterSync(array $imported): int
    {
        if (! in_array('hionidis', $imported, true)) {
            return 0;
        }

        $new = $changed = 0;
        FeedProduct::query()->visible()->where('feed', 'hionidis')->where('in_stock', true)
            ->select(['id', 'feed', 'sku', 'name', 'brand', 'model_code'])
            ->chunkById(250, function ($products) use (&$new, &$changed): void {
                $keys = [];
                foreach ($products as $product) {
                    $keys[$product->id] = CatalogTitleMemory::identity($product->feed, $product->sku, 'ka');
                }
                $known = DB::table('catalog_title_memories')->whereIn('current_key', $keys)
                    ->pluck('source', 'current_key');

                $inputs = [];
                foreach ($products as $product) {
                    $source = $known->get($keys[$product->id]);
                    if ($product->name === $source || ($source === null && $new >= self::NEW_PER_SYNC)) {
                        continue;
                    }
                    $inputs[$product->id] = ['title' => (string) $product->name];
                }
                $cards = $this->localizer->localizeCardTitles($inputs, 'ka');
                foreach ($products as $product) {
                    $existing = $known->has($keys[$product->id]);
                    if (! isset($cards[$product->id]) || (! $existing && $new >= self::NEW_PER_SYNC)) {
                        continue;
                    }
                    $title = trim($cards[$product->id]['title']);
                    if ($title === '') {
                        continue;
                    }
                    $source = html_entity_decode($product->name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    $model = (string) $product->model_code;
                    $flags = $this->translator->signals($source, $title, (string) $product->brand,
                        str_starts_with($model, FeedVariantGrouper::GENERATED_PREFIX) ? '' : $model);
                    if (! $existing && (! $flags || ($flags === ['no_georgian'] && $this->identifiersOnly($product, $title)))) {
                        continue;
                    }
                    $this->memory->propose($product, 'ka', $title, $flags);
                    if ($existing) {
                        $changed++;
                    } else {
                        $new++;
                    }
                }
            });

        return $new + $changed;
    }

    private function identifiersOnly(FeedProduct $product, string $title): bool
    {
        foreach ([$product->brand, $product->model_code, $product->sku] as $identifier) {
            if (trim((string) $identifier) !== '') {
                $title = preg_replace('~(?<![\pL\pN])'.preg_quote(trim($identifier), '~').'(?![\pL\pN])~iu', ' ', $title);
            }
        }

        return ! preg_match('/\pL/u', $title);
    }
}
