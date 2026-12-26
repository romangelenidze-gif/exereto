<?php

namespace App\Services\Feeds;

use App\Models\FeedProduct;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

final class CatalogTitleApprovals
{
    public function __construct(
        private readonly CatalogTitleTranslator $translator,
        private readonly CatalogTitleMemory $memory,
        private readonly CatalogNameRecognizer $names,
    ) {}

    public function draftKey(FeedProduct $product, object $draft): ?string
    {
        if ($draft->status !== 'review' || $draft->editor_id !== null || $draft->source !== $product->name || ! $draft->title) {
            return null;
        }

        $flags = json_decode($draft->reasons, true, flags: JSON_THROW_ON_ERROR);

        return $flags ? $this->key(CatalogTitleInputs::fromProduct($product), $draft->locale, $draft->title, $flags) : null;
    }

    /**
     * Only mask values carried from the source into this SKU's own draft.
     *
     * @param  array{source:string,category:string,brand:string,model:string}  $input
     * @param  list<string>  $flags
     */
    private function key(array $input, string $locale, string $title, array $flags): ?string
    {
        if (! in_array($locale, ['ru', 'en'], true) || trim($input['category']) === ''
            || str_contains($input['source'].$title, '{')) {
            return null;
        }
        foreach (array_merge($flags, $this->translator->previewFlags($input, $title, $locale, false)) as $flag) {
            if (! in_array(explode(':', $flag, 2)[0], ['mixed', 'term', 'ambiguous', 'possible_model', 'added_brand'], true)) {
                return null;
            }
        }

        $source = $input['source'];
        foreach (['brand', 'model'] as $field) {
            $value = $input[$field];
            if ($value === '') {
                continue;
            }
            $pattern = '~(?<![\pL\pN])'.preg_quote($value, '~').'(?![\pL\pN])~iu';
            if (preg_match_all($pattern, $title) === 1 && preg_match_all($pattern, $source) === 1) {
                [$source, $title] = preg_replace($pattern, '{'.$field.'}', [$source, $title]);
            }
        }
        if (preg_match('~\p{Greek}{3}~u', $source)) {
            preg_match_all('~(?<![\pL\pN])\p{Lu}[\p{Latin}\d-]{2,}(?![\pL\pN])~u', $source, $names);
            foreach ($names[0] as $i => $name) {
                $pattern = '~(?<![\pL\pN])'.preg_quote($name, '~').'(?![\pL\pN])~u';
                if ($this->names->isNameCandidate($name) && preg_match_all($pattern, $title) === 1 && preg_match_all($pattern, $source) === 1) {
                    [$source, $title] = preg_replace($pattern, '{name:'.$i.'}', [$source, $title]);
                }
            }
        }
        $number = '~\{name:\d+\}(*SKIP)(*F)|\d+(?:[.,]\d+)?~u';
        preg_match_all($number, $source, $original);
        preg_match_all($number, $title, $translated);
        if ($original[0] === $translated[0]) {
            [$source, $title] = preg_replace($number, '{n}', [$source, $title]);
        }
        $normalize = static fn (string $text): string => mb_strtolower(trim(preg_replace('~\s+~u', ' ', $text)));

        return hash('sha256', serialize([$locale, $normalize($input['category']), $normalize($source), $normalize($title)]));
    }

    /**
     * @param  array<string,mixed>  $input
     * @param  array{title:string,flags:list<string>}  $result
     */
    public function matches(array $input, string $locale, array $result): bool
    {
        $key = $this->key($input, $locale, $result['title'], $result['flags']);

        if ($key === null) {
            return false;
        }

        return FeedProduct::query()
            ->join('catalog_title_memories as m', function (JoinClause $join): void {
                $join->on('m.feed', 'feed_products.feed')->on('m.sku', 'feed_products.sku');
            })
            ->where('m.approval_key', $key)->whereNotNull('m.current_key')
            ->where('m.status', 'confirmed')->whereNotNull('m.editor_id')->where('m.locale', $locale)
            ->select(['feed_products.name', 'feed_products.brand', 'model_code', 'category_path', 'm.source as original', 'm.title as approved'])
            ->get()->contains(fn (FeedProduct $anchor): bool => $anchor->name === $anchor->original
                && $this->key(CatalogTitleInputs::fromProduct($anchor), $locale, $anchor->approved, []) === $key);
    }

    public function publishSimilar(FeedProduct $product, object $draft, int $confirmation): int
    {
        $locale = $draft->locale;
        $key = $this->draftKey($product, $draft);
        if ($key === null || ! DB::table('catalog_title_memories')->where('id', $confirmation)
            ->where('current_key', CatalogTitleMemory::identity($product->feed, $product->sku, $locale))
            ->where('status', 'confirmed')->whereNotNull('editor_id')->where('title', $draft->title)
            ->update(['approval_key' => $key])) {
            return 0;
        }

        $count = 0;
        FeedProduct::query()->visible()->where('in_stock', true)->where('category_path', $product->category_path)
            ->join('catalog_title_memories as m', function (JoinClause $join): void {
                $join->on('feed_products.feed', 'm.feed')->on('feed_products.sku', 'm.sku');
            })
            ->where('m.status', 'review')->where('m.locale', $locale)->whereNull('m.editor_id')->whereNotNull('m.current_key')
            ->select(['feed_products.id', 'feed_products.feed', 'feed_products.sku', 'name', 'feed_products.brand', 'model_code', 'category_path',
                'm.id as revision', 'm.title as candidate', 'm.source as original', 'm.reasons as checks'])
            ->chunkById(100, function (Collection $products) use ($key, $locale, &$count): void {
                foreach ($products as $other) {
                    if ($other->name !== $other->original || ! $other->candidate) {
                        continue;
                    }
                    $flags = json_decode($other->checks, true, flags: JSON_THROW_ON_ERROR);
                    if ($flags && $this->key(CatalogTitleInputs::fromProduct($other), $locale, $other->candidate, $flags) === $key
                        && $this->memory->publishReviewed($other, $locale, $other->candidate, $other->revision)) {
                        $count++;
                    }
                }
            }, 'm.id', 'revision');

        return $count;
    }
}
