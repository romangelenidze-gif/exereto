<?php

namespace App\Console\Commands;

use App\Services\Feeds\RussianGeorgianGlossary;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

#[Signature('translations:terms-ru {--min=5 : Minimum number of products} {--top=20 : Show frequent unmapped phrases}')]
#[Description('Count Russian catalog phrases offline and export RU to KA coverage to private storage')]
class CollectRussianCatalogTerms extends Command
{
    private const STOP = ['для', 'в', 'на', 'и', 'с', 'со', 'от', 'до', 'к', 'из', 'по', 'без', 'мл', 'г', 'шт', 'л', 'см', 'мм', 'кг', 'мг'];

    public function handle(): int
    {
        $minimum = max(1, (int) $this->option('min'));
        $top = max(0, (int) $this->option('top'));
        $rows = DB::table('catalog_title_memories as m')
            ->join('feed_products as p', function (JoinClause $join): void {
                $join->on('m.feed', '=', 'p.feed')->on('m.sku', '=', 'p.sku');
            })
            ->whereNotNull('m.current_key')->where('m.locale', 'ru')
            ->whereIn('m.status', ['confirmed', 'automatic', 'review'])
            ->where('p.is_active', true)->where('p.in_stock', true)->where('p.cascade_hidden', false)
            ->select(['m.id as id', 'm.title', 'm.status', 'm.source', 'p.name', 'p.brand', 'p.model_code'])
            ->lazyById(500, 'm.id', 'id');
        $counts = $drafts = [];
        $products = 0;
        foreach ($rows as $row) {
            if ($row->source !== $row->name || trim((string) $row->title) === '') {
                continue;
            }
            $products++;
            $title = $row->title;
            foreach ([$row->brand, $row->model_code] as $identifier) {
                if ($identifier) {
                    $title = preg_replace('~(?<![\pL\pN])'.preg_quote($identifier, '~').'(?![\pL\pN])~iu', '|', $title);
                }
            }
            foreach ($this->phrases($title) as $phrase) {
                $counts[$phrase] = ($counts[$phrase] ?? 0) + 1;
                if ($row->status === 'review') {
                    $drafts[$phrase] = ($drafts[$phrase] ?? 0) + 1;
                }
            }
        }
        arsort($counts);
        $stream = fopen('php://temp', 'w+');
        fputcsv($stream, ['ru', 'ka', 'products', 'published', 'review'], ';', '"', '');
        $exported = $mapped = 0;
        foreach ($counts as $phrase => $count) {
            if ($count < $minimum) {
                break;
            }
            $ka = RussianGeorgianGlossary::TERMS[$phrase] ?? '';
            $review = $drafts[$phrase] ?? 0;
            fputcsv($stream, [$phrase, $ka, $count, $count - $review, $review], ';', '"', '');
            $exported++;
            if ($ka !== '') {
                $mapped++;
            } elseif ($top-- > 0) {
                $this->line("RU={$phrase} Products={$count} Published=".($count - $review)." Review={$review}");
            }
        }
        rewind($stream);
        $path = 'translations/terms-ru-ka.csv';
        $disk = Storage::disk('local');
        $saved = $disk->put($path, $stream);
        fclose($stream);
        if (! $saved) {
            $this->error('Could not write '.$path);

            return self::FAILURE;
        }
        $this->line($disk->path($path));
        $this->info("Products={$products} Phrases={$exported} Mapped={$mapped} Requests=0");

        return self::SUCCESS;
    }

    /** @return list<string> */
    private function phrases(string $title): array
    {
        $seen = [];
        preg_match_all('/[а-яё]+(?:-[а-яё]+)*(?:\s+[а-яё]+(?:-[а-яё]+)*)*/u', RussianGeorgianGlossary::normalize($title), $runs);
        foreach ($runs[0] as $run) {
            $words = preg_split('/\s+/u', $run);
            foreach ($words as $i => $word) {
                if (in_array($word, self::STOP, true)) {
                    continue;
                }
                for ($j = $i; $j < $i + 3 && isset($words[$j]); $j++) {
                    if (! in_array($words[$j], self::STOP, true)) {
                        $seen[implode(' ', array_slice($words, $i, $j - $i + 1))] = true;
                    }
                }
            }
        }

        return array_keys($seen);
    }
}
