<?php

namespace App\Console\Commands;

use App\Models\EntityTranslation;
use App\Services\Feeds\CatalogTermDictionary;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

#[Signature('translations:import-terms {--apply : Fill missing Georgian and Russian draft terms}')]
class ImportCatalogTerms extends Command
{
    public function handle(): int
    {
        $rows = [];
        $file = new \SplFileObject(resource_path('catalog-title-terms.csv'));
        if (ltrim(trim($file->fgets()), "\xEF\xBB\xBF") !== 'term;ka;ru') {
            throw new RuntimeException('Invalid glossary header.');
        }
        while (! $file->eof()) {
            $fields = $file->fgetcsv(';', '"', '');
            if ($fields === false || $fields === [null]) {
                continue;
            }
            if (count($fields) !== 3 || ! preg_match('/\p{Georgian}/u', $fields[1]) || ! preg_match('/\p{Cyrillic}/u', $fields[2])) {
                throw new RuntimeException('Invalid glossary row '.$file->key());
            }
            [$term, $ka, $ru] = $fields;
            $hash = EntityTranslation::hash($term);
            if ($term === '' || $term !== EntityTranslation::normalizeKey($term) || isset($rows[$hash])) {
                throw new RuntimeException('Invalid or duplicate term '.$term);
            }
            $rows[$hash] = ['source_text' => $term, 'text_ka' => $ka, 'text_ru' => $ru];
        }

        $apply = $this->option('apply');
        $count = DB::transaction(function () use ($rows, $apply): int {
            $query = DB::table('entity_translations')->where('entity_type', CatalogTermDictionary::TYPE)
                ->whereIn('source_hash', array_keys($rows));
            $saved = ($apply ? $query->lockForUpdate() : $query)->get()->keyBy('source_hash');
            $count = 0;
            foreach ($rows as $hash => $row) {
                $existing = $saved->get($hash);
                $missing = array_filter($row, fn (string $field): bool => empty($existing->{$field}), ARRAY_FILTER_USE_KEY);
                if (! $missing) {
                    continue;
                }
                $count++;
                if (! $apply) {
                    continue;
                }
                if ($existing) {
                    DB::table('entity_translations')->where('id', $existing->id)->update($missing + ['updated_at' => now()]);
                } else {
                    DB::table('entity_translations')->insert($row + ['entity_type' => CatalogTermDictionary::TYPE,
                        'source_hash' => $hash, 'created_at' => now(), 'updated_at' => now()]);
                }
            }

            return $count;
        });
        $this->info('Terms='.count($rows).' '.($apply ? 'updated' : 'would_update').'='.$count);

        return self::SUCCESS;
    }
}
