<?php

namespace App\Console\Commands;

use App\Services\Feeds\CategoryTaxonomy;
use App\Services\Feeds\FeedCategoryMappings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ClassifyFeedCategoriesCommand extends Command
{
    protected $signature = 'feeds:classify-categories
        {--feed= : Ограничить классификацию одним фидом}
        {--skip-report : Пропустить итоговую статистику при пакетном импорте}
        {--export-unmapped : Сохранить нераспознанные category_path в storage/app/unmapped_categories.json}
        {--import-mappings= : Загрузить проверенный JSON-маппинг [{"feed":"...","path":"...","slug":"..."}]}';

    protected $description = 'Засевает дерево категорий L1->L2->L3, заполняет feed_category_mappings и обновляет feed_products.category_id';

    public function handle(CategoryTaxonomy $taxonomy, FeedCategoryMappings $mappings): int
    {
        $feedFilter = $this->option('feed');
        if ($feedFilter !== null) {
            $feedFilter = strtolower(trim((string) $feedFilter));
            if ($feedFilter === '' || mb_strlen($feedFilter) > 32) {
                $this->error('Укажите корректное имя фида.');

                return self::FAILURE;
            }
        }

        $this->info('1/4. Обновление дерева категорий (L1 -> L2 -> L3)...');
        $slugToId = $taxonomy->seed();
        $this->line('Активных категорий в дереве: '.count($slugToId));

        if ($this->option('import-mappings') !== null) {
            try {
                $count = $mappings->importVerified((string) $this->option('import-mappings'), $slugToId, $feedFilter);
            } catch (InvalidArgumentException $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }
            $this->info("Импортировано подтверждённых маппингов: {$count}");
        }

        $this->info('2/4. Классификация уникальных category_path в feed_category_mappings...');
        $existingByHash = $mappings->existing($feedFilter);
        $verified = [];

        $pathsQuery = DB::table('feed_products')
            ->select('feed', 'category_path', DB::raw('COUNT(*) as cnt'))
            ->where('is_active', 1)
            ->whereNotNull('category_path')
            ->where('category_path', '!=', '')
            ->groupBy('feed', 'category_path')
            ->orderByDesc('cnt');

        if ($feedFilter !== null) {
            $pathsQuery->where('feed', $feedFilter);
        }

        $pathRows = $pathsQuery->get();
        $now = now();
        $resolvedMap = [];
        $fallbacks = [];
        $fallbackCategories = DB::table('categories')->pluck('id', 'slug')->all();
        $unmapped = [];
        $toInsert = [];
        $updated = 0;
        $verifiedKept = 0;

        foreach ($pathRows as $p) {
            $feed = (string) $p->feed;
            $rawPath = trim((string) $p->category_path);
            $hash = FeedCategoryMappings::hash($feed, $rawPath);
            $existing = $existingByHash[$hash] ?? null;

            if ($existing && (int) $existing->is_verified === 1 && $existing->category_id) {
                $verified[$hash] = (int) $existing->category_id;
                $verifiedKept++;

                continue;
            }

            $slug = $taxonomy->classifySlug($feed, $rawPath);
            $catId = ($slug !== null && isset($slugToId[$slug])) ? $slugToId[$slug] : null;

            if ($catId === null) {
                $unmapped[] = [
                    'feed' => $feed,
                    'path' => $rawPath,
                    'count' => (int) $p->cnt,
                ];

                $fallbacks[$hash] = $this->guessCategoryId($rawPath, $fallbackCategories);
            } else {
                $resolvedMap[$hash] = $catId;
            }

            if ($existing) {
                if ($catId !== null && (int) $existing->category_id !== $catId) {
                    DB::table('feed_category_mappings')
                        ->where('id', $existing->id)
                        ->update(['category_id' => $catId, 'updated_at' => $now]);
                    $updated++;
                }
            } else {
                $toInsert[] = [
                    'feed' => $feed,
                    'path_hash' => $hash,
                    'raw_category_path' => mb_substr($rawPath, 0, 500),
                    'category_id' => $catId ?? $fallbacks[$hash],
                    'gender_override' => null,
                    'is_verified' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                if (count($toInsert) >= 500) {
                    DB::table('feed_category_mappings')->insertOrIgnore($toInsert);
                    $toInsert = [];
                }
            }
        }

        if ($toInsert !== []) {
            DB::table('feed_category_mappings')->insertOrIgnore($toInsert);
        }

        $this->line("Уникальных путей: {$pathRows->count()} | Подтверждённых: {$verifiedKept} | Обновлено: {$updated} | Нераспознанных: ".count($unmapped));

        if ($this->option('export-unmapped') && $unmapped !== []) {
            $outPath = storage_path('app/unmapped_categories.json');
            file_put_contents($outPath, json_encode($unmapped, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $this->info("Нераспознанные пути сохранены в: {$outPath}");
        }

        $this->info('3/4. Массовое обновление feed_products.category_id...');
        $prodQuery = DB::table('feed_products')
            ->select('id', 'feed', 'category_path', 'name', 'category_id')
            ->where('is_active', 1)
            ->orderBy('id');

        if ($feedFilter !== null) {
            $prodQuery->where('feed', $feedFilter);
        }

        $changedTotal = 0;
        $pendingUpdates = [];

        $flushUpdates = function () use (&$pendingUpdates, &$changedTotal): void {
            if ($pendingUpdates === []) {
                return;
            }
            $cases = [];
            $ids = [];
            foreach ($pendingUpdates as $id => $catId) {
                $id = (int) $id;
                $catId = (int) $catId;
                $cases[] = "WHEN {$id} THEN {$catId}";
                $ids[] = $id;
            }
            $sql = 'UPDATE feed_products SET category_id = CASE id '.implode(' ', $cases).' END WHERE id IN ('.implode(',', $ids).')';
            DB::statement($sql);
            $changedTotal += count($pendingUpdates);
            $pendingUpdates = [];
        };

        $pantsId = $slugToId['pants'] ?? null;
        $jeansId = $slugToId['jeans'] ?? null;
        $shortsId = $slugToId['shorts'] ?? null;

        $prodQuery->chunkById(2000, function ($rows) use ($verified, $resolvedMap, $fallbacks, $taxonomy, $slugToId, $pantsId, $jeansId, $shortsId, &$pendingUpdates, $flushUpdates): void {
            foreach ($rows as $row) {
                $feed = (string) $row->feed;
                $path = trim((string) ($row->category_path ?? ''));

                $hash = FeedCategoryMappings::hash($feed, $path);
                if (isset($verified[$hash])) {
                    $newCatId = $verified[$hash];
                } elseif (isset($resolvedMap[$hash])) {
                    $newCatId = $resolvedMap[$hash];
                } else {
                    // Фолбэк по названию товара (актуально для пустых category_path вроде energiers)
                    $slug = $taxonomy->classifySlug($feed, $path, (string) ($row->name ?? ''));
                    $newCatId = ($slug !== null && isset($slugToId[$slug])) ? $slugToId[$slug] : null;
                }

                // Refine generic Pants paths (Stradivarius/Notos/Modivo) into jeans or shorts by title
                if (! isset($verified[$hash]) && $pantsId !== null && $newCatId === $pantsId) {
                    $nameLower = mb_strtolower((string) ($row->name ?? ''));
                    if ($shortsId !== null && preg_match('/(\x{03C3}\x{03BF}\x{03C1}\x{03C4}[\x{03C3}\x{03C2}]|\x{03B2}\x{03B5}\x{03C1}\x{03BC}\x{03BF}[\x{03C5}\x{03CD}]\x{03B4}|\bshorts?\b)/u', $nameLower)) {
                        $newCatId = $shortsId;
                    } elseif ($jeansId !== null && preg_match('/(\x{03C4}\x{03B6}[\x{03B9}\x{03AF}]\x{03BD}|jean|denim)/u', $nameLower)) {
                        $newCatId = $jeansId;
                    }
                }

                // Legacy tile hints only fill gaps after path and title classification.
                if ($newCatId === null && $row->category_id === null) {
                    $newCatId = $fallbacks[$hash] ?? null;
                }

                if ($newCatId !== null && (int) ($row->category_id ?? 0) !== $newCatId) {
                    $pendingUpdates[(int) $row->id] = $newCatId;
                    if (count($pendingUpdates) >= 500) {
                        $flushUpdates();
                    }
                }
            }
        });

        $flushUpdates();
        $this->line("Обновлено товаров в feed_products: {$changedTotal}");

        if (! $this->option('skip-report')) {
            $this->info('4/4. Отчёт покрытия по фидам и L1-департаментам:');
            $this->printReport($feedFilter, $unmapped);
        }

        return self::SUCCESS;
    }

    private function guessCategoryId(string $categoryPath, array $categoriesBySlug): ?int
    {
        foreach ((array) config('home_categories.tiles', []) as $tile) {
            $slug = (string) ($tile['slug'] ?? '');
            if (! isset($categoriesBySlug[$slug])) {
                continue;
            }

            $wherePaths = (array) ($tile['where']['category_path'] ?? []);
            foreach ($wherePaths as $needle) {
                if ($needle !== '' && mb_stripos($categoryPath, (string) $needle) !== false) {
                    return (int) $categoriesBySlug[$slug];
                }
            }
        }

        $top = trim(explode(',', $categoryPath)[0] ?? '');
        if ($top === 'Αξεσουάρ' && isset($categoriesBySlug['accessories'])) {
            return (int) $categoriesBySlug['accessories'];
        }

        return null;
    }

    /**
     * @param  array<int, array{feed:string, path:string, count:int}>  $unmapped
     */
    private function printReport(?string $feedFilter, array $unmapped): void
    {
        $sql = 'SELECT feed, COUNT(*) as total, SUM(CASE WHEN category_id IS NOT NULL THEN 1 ELSE 0 END) as mapped FROM feed_products WHERE is_active = 1';
        $params = [];
        if ($feedFilter !== null) {
            $sql .= ' AND feed = ?';
            $params[] = $feedFilter;
        }
        $sql .= ' GROUP BY feed ORDER BY total DESC';

        $feedTable = [];
        foreach (DB::select($sql, $params) as $r) {
            $pct = $r->total > 0 ? round($r->mapped / $r->total * 100, 1) : 0;
            $feedTable[] = [$r->feed, $r->total, $r->mapped, $r->total - $r->mapped, $pct.'%'];
        }
        $this->table(['Feed', 'Active', 'Mapped', 'Unmapped', 'Coverage'], $feedTable);

        // Распределение по L1-департаментам
        $l1Rows = DB::select('
            SELECT COALESCE(c1.slug, c2.slug, c3.slug, "(unmapped)") as l1_slug, COUNT(*) as cnt
            FROM feed_products fp
            LEFT JOIN categories c3 ON c3.id = fp.category_id
            LEFT JOIN categories c2 ON c2.id = c3.parent_id
            LEFT JOIN categories c1 ON c1.id = c2.parent_id
            WHERE fp.is_active = 1'.($feedFilter !== null ? ' AND fp.feed = ?' : '').'
            GROUP BY l1_slug
            ORDER BY cnt DESC
        ', $params);
        $this->table(['L1 Department', 'Products'], array_map(fn ($r) => [$r->l1_slug, $r->cnt], $l1Rows));

        if ($unmapped !== []) {
            $this->warn('Топ-15 нераспознанных category_path:');
            foreach (array_slice($unmapped, 0, 15) as $u) {
                $this->line(sprintf('  [%s] %5d | %s', $u['feed'], $u['count'], $u['path']));
            }
        }
    }
}
