<?php

namespace App\Console\Commands;

use App\Models\FeedProduct;
use App\Services\Feeds\CatalogTermDictionary;
use App\Services\Feeds\TitlePhraseCoverage;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

#[Signature('translations:terms {--min=11 : Minimum number of distinct products} {--apply : Install curated terms without overwriting existing entries}')]
#[Description('Rank catalog words and phrases and export the Georgian glossary candidates without LLM calls')]
class CollectCatalogTerms extends Command
{
    public function handle(TitlePhraseCoverage $coverage, CatalogTermDictionary $dictionary): int
    {
        $minimum = filter_var($this->option('min'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (! $minimum) {
            $this->error('Minimum must be a positive integer.');

            return self::INVALID;
        }
        $products = 0;
        foreach (FeedProduct::query()->visible()->where('in_stock', true)
            ->select(['id', 'sku', 'brand', 'model_code', 'name'])->lazyById(1000) as $product) {
            $coverage->add($dictionary->description($product));
            $products++;
        }
        if (! $products) {
            $this->error('No visible in-stock products found.');

            return self::FAILURE;
        }
        $terms = $coverage->frequent($minimum);
        $path = 'translations/terms-ka.csv';
        $stream = tmpfile();
        if (! $stream) {
            return self::FAILURE;
        }
        try {
            fwrite($stream, "\xEF\xBB\xBF");
            fputcsv($stream, ['term', 'products', 'suggested_ka'], ';', '"', '');
            foreach ($terms as $term => $count) {
                fputcsv($stream, [$term, $count, CatalogTermDictionary::TERMS[$term] ?? ''], ';', '"', '');
            }
            rewind($stream);
            if (! Storage::disk('local')->put($path, $stream)) {
                $this->error('Could not export the term list.');

                return self::FAILURE;
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        $ready = array_intersect_key($terms, CatalogTermDictionary::TERMS);
        $added = $this->option('apply') ? $dictionary->install($ready) : 0;
        $this->info("Products={$products} candidates=".count($terms).' curated='.count($ready)." added={$added} requests=0");
        $this->line(Storage::disk('local')->path($path));
        foreach ($ready as $source => $count) {
            $this->line($source.' · '.$count.' → '.CatalogTermDictionary::TERMS[$source]);
        }

        return self::SUCCESS;
    }
}
