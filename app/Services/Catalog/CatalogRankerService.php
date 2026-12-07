<?php

namespace App\Services\Catalog;

use App\Models\FeedProduct;
use App\Services\Feeds\ColorNormalizer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Meilisearch\Client;

/**
 * Единый ранжировщик каталога (/product-search и страницы категорий):
 * - Эшелон 1: точные совпадения с правилами LLM-граундинга (showcase_trend_rules).
 * - Эшелон 2: стилевые альтернативы (alt_tokens + alt_color) для трендов, которых нет в каталоге.
 * - Эшелон 3: выровненная база без перекоса по base_priority фидов + баланс нишевых категорий (чемоданы).
 * - Brand-Rank Decay по (категория, бренд) + недельный детерминированный разброс вместо id:asc.
 * - Быстрый partial-sync одного поля catalog_score в Meilisearch.
 */
class CatalogRankerService
{
    public const ALT_CANDIDATES_CACHE_KEY = 'catalog.trend_alt_candidates.v1';

    private const ALT_PER_RULE_LIMIT = 24;
    private const ALT_TRIGGER_EXACT_THRESHOLD = 4;

    /**
     * @return array{total: int, updated_db: int, exact_matched_rules: int, alt_matched_rules: int, synced_meili: bool}
     */
    public function recomputeAndSync(bool $syncMeili = true): array
    {
        if (!Schema::hasTable('feed_products') || !Schema::hasColumn('feed_products', 'catalog_score')) {
            return [
                'total' => 0,
                'updated_db' => 0,
                'exact_matched_rules' => 0,
                'alt_matched_rules' => 0,
                'synced_meili' => false,
            ];
        }

        $rules = $this->loadRules();
        [$catToL1, $luggageCatIds] = $this->loadCategoryMaps();

        $brandRuleMap = [];
        $l1AltRules = [];
        foreach ($rules as $idx => $r) {
            $bKey = mb_strtolower($r['brand']);
            $brandRuleMap[$bKey][] = $idx;
            if ($r['alt_tokens'] !== [] && $r['category_l1'] !== null) {
                $l1AltRules[$r['category_l1']][] = $idx;
            }
        }

        $excludeRegex = (string) config('home_showcase.quality_gate.exclude_regex', '');
        $minPrice = (float) config('home_showcase.quality_gate.min_price', 25.0);
        $weekSeed = (int) now()->format('oW');

        $baseScores = [];
        $currentScores = [];
        $prodBrandInt = [];
        $prodL1Int = [];
        $prodInStock = [];

        $brandToInt = [];
        $l1ToInt = [];
        $nextBrandId = 1;
        $nextL1Id = 1;

        $exactRuleCounts = [];
        $exactMatchedProductIds = [];
        /** @var array<int, array<int, array{id: int, score: int, brand_int: int}>> $altPoolByRule */
        $altPoolByRule = [];

        DB::table('feed_products')
            ->where('is_active', 1)
            ->where('cascade_hidden', 0)
            ->orderBy('id')
            ->select([
                'id', 'feed', 'brand', 'name', 'category_id', 'category_path',
                'colour', 'price', 'discount_percent', 'offers_count',
                'variants_count', 'image_url', 'image_urls', 'in_stock',
                'search_text', 'gender', 'catalog_score',
            ])
            ->chunkById(5000, function ($rows) use (
                $rules,
                $brandRuleMap,
                $l1AltRules,
                $catToL1,
                $luggageCatIds,
                $excludeRegex,
                $minPrice,
                $weekSeed,
                &$baseScores,
                &$currentScores,
                &$prodBrandInt,
                &$prodL1Int,
                &$prodInStock,
                &$brandToInt,
                &$l1ToInt,
                &$nextBrandId,
                &$nextL1Id,
                &$exactRuleCounts,
                &$exactMatchedProductIds,
                &$altPoolByRule
            ): void {
                foreach ($rows as $r) {
                    $id = (int) $r->id;
                    $inStock = (bool) $r->in_stock;
                    $currentScores[$id] = (int) ($r->catalog_score ?? 0);
                    $prodInStock[$id] = $inStock;

                    $catId = $r->category_id !== null ? (int) $r->category_id : 0;
                    $l1 = $catToL1[$catId] ?? 'other';
                    if (!isset($l1ToInt[$l1])) {
                        $l1ToInt[$l1] = $nextL1Id++;
                    }
                    $prodL1Int[$id] = $l1ToInt[$l1];

                    $brandKey = mb_strtolower(trim((string) ($r->brand ?: $r->feed)));
                    if ($brandKey === '') {
                        $brandKey = (string) $r->feed;
                    }
                    if (!isset($brandToInt[$brandKey])) {
                        $brandToInt[$brandKey] = $nextBrandId++;
                    }
                    $bInt = $brandToInt[$brandKey];
                    $prodBrandInt[$id] = $bInt;

                    $jitter = abs(crc32($id . ':' . $weekSeed)) % 1400;

                    if (!$inStock) {
                        $baseScores[$id] = 1500 + $jitter;
                        continue;
                    }

                    $price = (float) $r->price;
                    $hasImage = !empty($r->image_url);
                    $nameStr = (string) ($r->name ?? '');
                    $pathStr = (string) ($r->category_path ?? '');
                    $foldedName = $this->normalizeText($nameStr);
                    $isRefill = preg_match('/(?:\brefill\b|αναπληρ|ανταλλακτικ|сменн)/u', $foldedName) === 1;
                    $isNoise = $isRefill || ($excludeRegex !== '' && preg_match($excludeRegex, $nameStr . ' ' . $pathStr) === 1);
                    $isLuggage = ($r->feed === 'samsonite')
                        || isset($luggageCatIds[$catId])
                        || preg_match('/\b(suitcase|luggage|trolley|spinner|carry-?on)\b|βαλιτσ|βαλίτσ|чемодан/iu', $nameStr . ' ' . $pathStr) === 1;

                    // Качественные мягкие модификаторы (не перебивают эшелоны LLM-трендов)
                    $mod = 0;
                    $offers = (int) ($r->offers_count ?? 1);
                    if ($offers >= 2) {
                        $mod += min(3800, 1800 + ($offers - 2) * 1000);
                    }
                    $disc = (int) ($r->discount_percent ?? 0);
                    if ($disc >= 15 && $disc <= 60) {
                        $mod += min(2400, $disc * 45);
                    } elseif ($disc > 0) {
                        $mod += min(1200, $disc * 25);
                    }
                    $variants = (int) ($r->variants_count ?? 1);
                    if ($variants >= 2) {
                        $mod += min(1800, ($variants - 1) * 450);
                    }
                    if (!empty($r->image_urls) && substr_count((string) $r->image_urls, 'http') >= 2) {
                        $mod += 900;
                    }
                    if (!$hasImage) {
                        $mod -= 18000;
                    }
                    if ($isNoise || ($price > 0 && $price < 15.0 && in_array($l1, ['shoes', 'clothing', 'accessories'], true))) {
                        $mod -= 12000;
                    }

                    $bestExactScore = 0;
                    $searchHay = null;
                    $metaHay = null;

                    // Эшелон 1: точное совпадение с правилами LLM-граундинга
                    if ($hasImage && !$isNoise && $price >= $minPrice && isset($brandRuleMap[$brandKey])) {
                        $searchHay = $this->normalizeText((string) ($r->search_text ?: $nameStr));
                        $metaHay = $this->normalizeText($nameStr . ' ' . $pathStr . ' ' . ($r->gender ?? ''));

                        foreach ($brandRuleMap[$brandKey] as $ruleIdx) {
                            $rule = $rules[$ruleIdx];
                            if ($rule['category_l1'] !== null && $l1 !== 'other' && $l1 !== $rule['category_l1']) {
                                continue;
                            }
                            if (!$this->allTokensMatch($searchHay, $rule['must_tokens'])) {
                                continue;
                            }
                            if ($this->anyTokenMatches($metaHay, $rule['exclude_tokens'])) {
                                continue;
                            }

                            $exactRuleCounts[$ruleIdx] = ($exactRuleCounts[$ruleIdx] ?? 0) + 1;
                            $exactMatchedProductIds[$id] = true;

                            $tierScore = 242000 + (21 - min(20, $rule['rank'])) * 650;
                            if ($rule['source'] === 'manual') {
                                $tierScore += 4000;
                            }
                            if ($this->anyTokenMatches($metaHay, $rule['any_tokens'])) {
                                $tierScore += 900;
                            }
                            if ($isLuggage) {
                                $tierScore -= 12000;
                            }
                            if ($tierScore > $bestExactScore) {
                                $bestExactScore = $tierScore;
                            }
                        }
                    }

                    // Сбор кандидатов в Эшелон 2 (стилевые альтернативы) для правил по L1
                    if ($bestExactScore === 0 && $hasImage && !$isNoise && !$isLuggage && $price >= $minPrice && isset($l1AltRules[$l1])) {
                        $searchHay ??= $this->normalizeText((string) ($r->search_text ?: $nameStr));
                        $metaHay ??= $this->normalizeText($nameStr . ' ' . $pathStr . ' ' . ($r->gender ?? ''));
                        $canonicalCol = ColorNormalizer::normalize($r->colour);

                        foreach ($l1AltRules[$l1] as $ruleIdx) {
                            $rule = $rules[$ruleIdx];
                            $altTokens = $rule['alt_tokens'];
                            $hits = 0;
                            foreach ($altTokens as $tok) {
                                if ($this->tokenMatches($searchHay, $tok) || $this->tokenMatches($metaHay, $tok)) {
                                    $hits++;
                                }
                            }
                            $needed = count($altTokens) <= 2 ? count($altTokens) : 2;
                            if ($hits < $needed) {
                                continue;
                            }
                            if ($this->anyTokenMatches($metaHay, $rule['exclude_tokens'])) {
                                continue;
                            }

                            $altScore = 224000 + (21 - min(20, $rule['rank'])) * 450 + ($hits * 600) + $mod;
                            if ($rule['alt_color'] !== null && $canonicalCol === $rule['alt_color']) {
                                $altScore += 2800;
                            }

                            // Храним компактный пул топ-60 на правило для диверсификации по брендам
                            if (!isset($altPoolByRule[$ruleIdx])) {
                                $altPoolByRule[$ruleIdx] = [['id' => $id, 'score' => $altScore, 'brand_int' => $bInt]];
                            } elseif (count($altPoolByRule[$ruleIdx]) < 60) {
                                $altPoolByRule[$ruleIdx][] = ['id' => $id, 'score' => $altScore, 'brand_int' => $bInt];
                            } else {
                                // Заменяем минимум, если новый кандидат заметно сильнее
                                $minIdx = 0;
                                $minVal = $altPoolByRule[$ruleIdx][0]['score'];
                                foreach ($altPoolByRule[$ruleIdx] as $k => $cand) {
                                    if ($cand['score'] < $minVal) {
                                        $minVal = $cand['score'];
                                        $minIdx = $k;
                                    }
                                }
                                if ($altScore > $minVal) {
                                    $altPoolByRule[$ruleIdx][$minIdx] = ['id' => $id, 'score' => $altScore, 'brand_int' => $bInt];
                                }
                            }
                        }
                    }

                    if ($bestExactScore > 0) {
                        $baseScores[$id] = $bestExactScore + $mod + $jitter;
                    } else {
                        $tier3 = 200000 - ($isLuggage ? 15000 : 0);
                        $baseScores[$id] = $tier3 + $mod + $jitter;
                    }
                }
            });

        // Активация Эшелона 2 (стилевые альтернативы) для трендов, которых нет или мало в каталоге
        $altRuleCounts = [];
        $altCacheForHome = [];

        foreach ($rules as $ruleIdx => $rule) {
            $exactCnt = (int) ($exactRuleCounts[$ruleIdx] ?? 0);
            if ($exactCnt >= self::ALT_TRIGGER_EXACT_THRESHOLD) {
                continue;
            }

            $pool = $altPoolByRule[$ruleIdx] ?? [];
            if ($pool === []) {
                continue;
            }

            usort($pool, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

            $picked = [];
            $brandUsed = [];
            foreach ($pool as $cand) {
                $cid = $cand['id'];
                if (isset($exactMatchedProductIds[$cid])) {
                    continue;
                }
                $bInt = $cand['brand_int'];
                if (($brandUsed[$bInt] ?? 0) >= 2) {
                    continue;
                }
                $brandUsed[$bInt] = ($brandUsed[$bInt] ?? 0) + 1;
                $picked[] = $cid;

                if ($cand['score'] > ($baseScores[$cid] ?? 0)) {
                    $baseScores[$cid] = $cand['score'];
                }

                if (count($picked) >= self::ALT_PER_RULE_LIMIT) {
                    break;
                }
            }

            if ($picked !== []) {
                $altRuleCounts[$ruleIdx] = count($picked);
                if ($rule['id'] !== null) {
                    $altCacheForHome[$rule['id']] = array_slice($picked, 0, 8);
                }
            }
        }

        Cache::put(self::ALT_CANDIDATES_CACHE_KEY, $altCacheForHome, now()->addHours(36));

        // Обновляем статистику совпадений в showcase_trend_rules
        $exactMatchedRules = 0;
        $altMatchedRules = 0;
        if (Schema::hasTable('showcase_trend_rules')) {
            $hasAltCol = Schema::hasColumn('showcase_trend_rules', 'alt_matched_count');
            DB::transaction(function () use ($rules, $exactRuleCounts, $altRuleCounts, $hasAltCol, &$exactMatchedRules, &$altMatchedRules): void {
                foreach ($rules as $idx => $rule) {
                    $ec = (int) ($exactRuleCounts[$idx] ?? 0);
                    $ac = (int) ($altRuleCounts[$idx] ?? 0);
                    if ($ec > 0) {
                        $exactMatchedRules++;
                    }
                    if ($ac > 0) {
                        $altMatchedRules++;
                    }
                    if ($rule['id'] !== null) {
                        $upd = ['matched_count' => $ec];
                        if ($hasAltCol) {
                            $upd['alt_matched_count'] = $ac;
                        }
                        DB::table('showcase_trend_rules')->where('id', $rule['id'])->update($upd);
                    }
                }
            });
        }

        // =====================================================================
        // Brand-Rank Decay: тасовка брендов по всей глубине каталога и категорий
        // =====================================================================
        $byCatBrand = [];
        $byGlobalBrand = [];
        foreach ($baseScores as $id => $sc) {
            if (!($prodInStock[$id] ?? false)) {
                continue;
            }
            $cbKey = ($prodL1Int[$id] << 20) | $prodBrandInt[$id];
            $byCatBrand[$cbKey][] = $id;
            $byGlobalBrand[$prodBrandInt[$id]][] = $id;
        }

        $catRankOf = [];
        foreach ($byCatBrand as $ids) {
            if (count($ids) > 1) {
                usort($ids, static fn (int $a, int $b): int => $baseScores[$b] <=> $baseScores[$a]);
            }
            foreach ($ids as $pos => $id) {
                $catRankOf[$id] = $pos;
            }
        }
        unset($byCatBrand);

        $globalRankOf = [];
        foreach ($byGlobalBrand as $ids) {
            if (count($ids) > 1) {
                usort($ids, static fn (int $a, int $b): int => $baseScores[$b] <=> $baseScores[$a]);
            }
            foreach ($ids as $pos => $id) {
                $globalRankOf[$id] = $pos;
            }
        }
        unset($byGlobalBrand);

        $postBrandScores = [];
        $byL1PostBrand = [];

        foreach ($baseScores as $id => $base) {
            if (!($prodInStock[$id] ?? false)) {
                $postBrandScores[$id] = max(1, $base);
            } else {
                $rCat = $catRankOf[$id] ?? 0;
                $rGlob = $globalRankOf[$id] ?? 0;

                $catDecay = (int) round(3200 * min($rCat, 4) + 5800 * log(1.0 + max(0, $rCat - 4) * 0.45));
                $crossCatDecay = min(30, max(0, $rGlob - $rCat)) * 350;

                $postBrandScores[$id] = max(10000, $base - $catDecay - $crossCatDecay);
                $byL1PostBrand[$prodL1Int[$id]][] = $id;
            }
        }

        // Монотонный L1-Category Decay: внутри каждой категории порядок на 100% прежний,
        // а на общем /product-search равномерно чередуются все 7 направлений
        $l1RankOf = [];
        foreach ($byL1PostBrand as $ids) {
            if (count($ids) > 1) {
                usort($ids, static fn (int $a, int $b): int => $postBrandScores[$b] <=> $postBrandScores[$a]);
            }
            foreach ($ids as $pos => $id) {
                $l1RankOf[$id] = $pos;
            }
        }
        unset($byL1PostBrand);

        $finalScores = [];
        $changedForDb = [];

        foreach ($postBrandScores as $id => $pbScore) {
            if (!($prodInStock[$id] ?? false)) {
                $final = $pbScore;
            } else {
                $l1Pos = $l1RankOf[$id] ?? 0;
                $l1Decay = (int) round(2600 * min($l1Pos, 6) + 3800 * log(1.0 + max(0, $l1Pos - 6) * 0.22));
                $final = max(5000, $pbScore - $l1Decay);
            }

            $finalScores[$id] = $final;
            if (($currentScores[$id] ?? -1) !== $final) {
                $changedForDb[$id] = $final;
            }
        }
        unset($postBrandScores, $l1RankOf);

        unset($baseScores, $currentScores, $catRankOf, $globalRankOf, $prodBrandInt, $prodL1Int, $prodInStock);

        // Пакетная запись изменённых catalog_score в БД
        foreach (array_chunk($changedForDb, 1500, true) as $chunk) {
            $cases = [];
            $ids = [];
            foreach ($chunk as $id => $score) {
                $cases[] = "WHEN {$id} THEN {$score}";
                $ids[] = $id;
            }
            $idList = implode(',', $ids);
            $caseSql = implode(' ', $cases);
            DB::statement("UPDATE feed_products SET catalog_score = CASE id {$caseSql} END WHERE id IN ({$idList})");
        }

        // Быстрый partial-sync только одного поля catalog_score в Meilisearch
        $syncedMeili = false;
        if ($syncMeili && $finalScores !== []) {
            $syncedMeili = $this->syncScoresToMeilisearch($finalScores);
        }

        return [
            'total' => count($finalScores),
            'updated_db' => count($changedForDb),
            'exact_matched_rules' => $exactMatchedRules,
            'alt_matched_rules' => $altMatchedRules,
            'synced_meili' => $syncedMeili,
        ];
    }

    /**
     * @param array<int, int> $scoresById
     */
    private function syncScoresToMeilisearch(array $scoresById): bool
    {
        $host = (string) (config('scout.meilisearch.host') ?: config('scout.meilisearch.url'));
        $key = (string) config('scout.meilisearch.key');
        if ($host === '') {
            return false;
        }

        try {
            $client = new Client($host, $key ?: null);
            $index = $client->index((new FeedProduct())->searchableAs());
            $lastTaskUid = null;

            foreach (array_chunk($scoresById, 5000, true) as $chunk) {
                $docs = [];
                foreach ($chunk as $id => $score) {
                    $docs[] = [
                        'id' => (int) $id,
                        'catalog_score' => (int) $score,
                    ];
                }
                $task = $index->updateDocuments($docs, 'id');
                $lastTaskUid = $task['taskUid'] ?? null;
            }

            if ($lastTaskUid !== null) {
                $client->waitForTask($lastTaskUid, 180000, 500);
            }

            return true;
        } catch (\Throwable $e) {
            Log::warning('CatalogRankerService: Meilisearch partial sync failed', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function loadRules(): array
    {
        if (!Schema::hasTable('showcase_trend_rules')) {
            return [];
        }

        $hasAltCols = Schema::hasColumn('showcase_trend_rules', 'alt_tokens');
        $rows = DB::table('showcase_trend_rules')
            ->where('is_active', 1)
            ->orderBy('rank')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $must = $this->decodeTokenArray($row->must_tokens ?? null);
            if ($must === []) {
                continue;
            }
            $out[] = [
                'id' => (int) $row->id,
                'brand' => trim((string) $row->brand),
                'model' => trim((string) $row->model),
                'must_tokens' => $must,
                'any_tokens' => $this->decodeTokenArray($row->any_tokens ?? null),
                'exclude_tokens' => $this->decodeTokenArray($row->exclude_tokens ?? null),
                'alt_tokens' => $hasAltCols ? $this->decodeTokenArray($row->alt_tokens ?? null) : [],
                'alt_color' => ($hasAltCols && !empty($row->alt_color)) ? (string) $row->alt_color : null,
                'category_l1' => !empty($row->category_l1) ? (string) $row->category_l1 : null,
                'rank' => max(1, min(20, (int) ($row->rank ?? 10))),
                'source' => (string) ($row->source ?? 'llm'),
            ];
        }

        return $out;
    }

    /**
     * @return array{0: array<int, string>, 1: array<int, bool>}
     */
    private function loadCategoryMaps(): array
    {
        if (!Schema::hasTable('categories')) {
            return [[], []];
        }

        $cats = DB::table('categories')->select(['id', 'parent_id', 'slug'])->get();
        $parentMap = [];
        $slugMap = [];
        foreach ($cats as $c) {
            $id = (int) $c->id;
            $parentMap[$id] = $c->parent_id !== null ? (int) $c->parent_id : null;
            $slugMap[$id] = (string) $c->slug;
        }

        $catToL1 = [];
        $luggageCatIds = [];
        foreach ($slugMap as $id => $slug) {
            $cur = $id;
            $guard = 0;
            $isLuggage = false;
            while (isset($slugMap[$cur]) && $guard < 10) {
                if (preg_match('/luggage|suitcase|travel-bag|trolley/i', $slugMap[$cur]) === 1) {
                    $isLuggage = true;
                }
                if ($parentMap[$cur] === null || !isset($slugMap[$parentMap[$cur]])) {
                    break;
                }
                $cur = $parentMap[$cur];
                $guard++;
            }
            $catToL1[$id] = $slugMap[$cur];
            if ($isLuggage) {
                $luggageCatIds[$id] = true;
            }
        }

        return [$catToL1, $luggageCatIds];
    }

    /**
     * @return array<int, string>
     */
    private function decodeTokenArray(mixed $json): array
    {
        $arr = is_string($json) ? json_decode($json, true) : (is_array($json) ? $json : []);
        if (!is_array($arr)) {
            return [];
        }

        $out = [];
        foreach ($arr as $t) {
            $norm = $this->normalizeText((string) $t);
            if ($norm !== '') {
                $out[] = $norm;
            }
        }

        return array_values(array_unique($out));
    }

    private function normalizeText(string $text): string
    {
        $s = mb_strtolower(trim($text));
        $s = strtr($s, [
            'ά' => 'α', 'έ' => 'ε', 'ή' => 'η', 'ί' => 'ι', 'ό' => 'ο', 'ύ' => 'υ', 'ώ' => 'ω',
            'ϊ' => 'ι', 'ϋ' => 'υ', 'ΐ' => 'ι', 'ΰ' => 'υ', 'ς' => 'σ',
        ]);

        return preg_replace('/\s+/u', ' ', $s) ?? $s;
    }

    /**
     * @param array<int, string> $tokens
     */
    private function allTokensMatch(string $haystack, array $tokens): bool
    {
        foreach ($tokens as $tok) {
            if (!$this->tokenMatches($haystack, $tok)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<int, string> $tokens
     */
    private function anyTokenMatches(string $haystack, array $tokens): bool
    {
        foreach ($tokens as $tok) {
            if ($tok !== '' && $this->tokenMatches($haystack, $tok)) {
                return true;
            }
        }

        return false;
    }

    private function tokenMatches(string $haystack, string $token): bool
    {
        if ($token === '' || !str_contains($haystack, $token)) {
            return false;
        }
        if (preg_match('/^[a-z0-9.\-]+$/', $token) === 1 && strlen($token) <= 6) {
            return preg_match('/(?<![a-z0-9])' . preg_quote($token, '/') . '(?![a-z0-9])/', $haystack) === 1;
        }

        return true;
    }
}