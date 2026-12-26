<?php

namespace App\Services\Feeds;

use App\Models\FeedProduct;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class CatalogTitleInputs
{
    /** @return array{source:string,brand:string,model:string,category:string,shade?:string} */
    public static function fromProduct(FeedProduct $product): array
    {
        $model = (string) $product->model_code;
        $colour = trim((string) ($product->colour ?? ''));

        return [
            'source' => html_entity_decode($product->name, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'brand' => trim((string) $product->brand),
            'model' => str_starts_with($model, FeedVariantGrouper::GENERATED_PREFIX) ? '' : $model,
            'category' => mb_substr((string) $product->category_path, 0, 160),
            ...($colour !== '' && str_ends_with(mb_strtolower($product->name), '| '.mb_strtolower($colour)) ? ['shade' => $colour] : []),
        ];
    }

    /**
     * @param  list<array<string,mixed>>  $batch
     * @return list<array<string,mixed>>
     */
    public static function withTerms(array $batch, CatalogTermDictionary $dictionary, bool $required): array
    {
        $inputs = array_column($batch, 'input');
        if (! $inputs) {
            return [];
        }
        $protected = app(CatalogModelRegistry::class)->protectedNames($batch, app(CatalogModelCandidates::class));
        foreach ($protected as $index => $name) {
            $inputs[$index]['protected_name'] = $name;
        }
        $glossary = DB::table('entity_translations')->where('entity_type', CatalogTermDictionary::TYPE)
            ->whereNotNull('text_ka')->whereNotNull('text_ru')->get(['source_text', 'text_ka', 'text_ru'])->keyBy('source_text');
        if ($required && $glossary->isEmpty()) {
            throw new RuntimeException('Import both glossaries first.');
        }
        foreach ($inputs as $i => $input) {
            $product = new FeedProduct;
            $product->name = $input['source'];
            $product->brand = $input['brand'];
            $product->model_code = $input['model'];
            $product->sku = $batch[$i]['sku'];
            $words = explode(' ', $dictionary->description($product));
            for ($start = 0; $start < count($words); $start++) {
                for ($length = min(3, count($words) - $start); $length > 0; $length--) {
                    $phrase = implode(' ', array_slice($words, $start, $length));
                    $term = $glossary->get($phrase);
                    if ($term && $term->text_ka && $term->text_ru) {
                        $inputs[$i]['terms'][$phrase] = ['ka' => $term->text_ka, 'ru' => $term->text_ru];
                        $start += $length - 1;
                        break;
                    }
                }
            }
        }

        return $inputs;
    }
}
