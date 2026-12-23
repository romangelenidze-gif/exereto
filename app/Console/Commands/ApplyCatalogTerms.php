<?php

namespace App\Console\Commands;

use App\Models\FeedProduct;
use App\Services\Feeds\CatalogTermDictionary;
use App\Services\Feeds\CatalogTitleMemory;
use App\Services\Feeds\FeedEntityLocalizer;
use App\Services\Feeds\TitlePhraseCoverage;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\OutputInterface;

#[Signature('translations:apply-terms {feed} {locale} {--limit=50 : Maximum number of new titles} {--apply : Save automatic titles}')]
#[Description('Preview or fill missing KA/RU catalog titles using complete glossary matches')]
class ApplyCatalogTerms extends Command
{
    public function handle(CatalogTermDictionary $dictionary, CatalogTitleMemory $memory, FeedEntityLocalizer $localizer): int
    {
        $locale = $this->argument('locale');
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if (! in_array($locale, ['ka', 'ru'], true) || $limit < 1 || $limit > 1000) {
            $this->error('Use ka or ru and a limit between 1 and 1000.');

            return self::FAILURE;
        }

        $terms = DB::table('entity_translations')->where('entity_type', CatalogTermDictionary::TYPE)
            ->pluck('text_'.$locale, 'source_text')->filter()->all();
        if (! $terms) {
            $this->error('Import the glossary first.');

            return self::FAILURE;
        }

        $apply = $this->option('apply');
        $count = 0;
        FeedProduct::query()->visible()->where('in_stock', true)->where('feed', $this->argument('feed'))
            ->select(['id', 'feed', 'sku', 'brand', 'model_code', 'name'])->chunkById(
                250, function ($products) use ($locale, $dictionary, $terms, $localizer, $memory, $apply, $limit, &$count): bool {
                    $keys = [];
                    foreach ($products as $product) {
                        $keys[$product->id] = CatalogTitleMemory::identity($product->feed, $product->sku, $locale);
                    }
                    $known = DB::table('catalog_title_memories')->whereIn('current_key', $keys)->pluck('current_key')->flip();
                    $inputs = [];
                    foreach ($products as $product) {
                        if (! $known->has($keys[$product->id])
                            && array_intersect_key(array_flip(TitlePhraseCoverage::terms($dictionary->description($product))), $terms)) {
                            $inputs[$product->id] = ['title' => $product->name];
                        }
                    }
                    $cards = $localizer->localizeCardTitles($inputs, $locale);
                    foreach ($products as $product) {
                        if (! isset($cards[$product->id])) {
                            continue;
                        }
                        $before = $cards[$product->id]['title'];
                        $after = $dictionary->completeTitle($product, $before, $locale, $terms);
                        if ($after === null) {
                            continue;
                        }
                        if ($apply && ! $memory->publishIfMissing($product, $locale, $after)) {
                            continue;
                        }
                        $this->line(json_encode(['sku' => $product->sku, 'before' => $before, 'after' => $after],
                            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), null, OutputInterface::OUTPUT_RAW);
                        if (++$count >= $limit) {
                            return false;
                        }
                    }

                    return true;
                });
        $this->info(($apply ? 'Applied=' : 'Candidates=').$count);

        return self::SUCCESS;
    }
}
