<?php

namespace App\Services\Catalog;

use App\Services\Feeds\ColorNormalizer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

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

    private const RANKED_PERIOD_KEY = 'catalog.ranked_period.v1';

    private const ALT_PER_RULE_LIMIT = 24;

    private const ALT_TRIGGER_EXACT_THRESHOLD = 4;

    private static function rankingPeriod(): string
    {
        $today = now('UTC');

        return $today->startOfWeek($today->dayOfWeekIso >= 4 ? 4 : 1)->toDateString();
    }

    public static function rankingDue(): bool
    {
        return Cache::get(self::RANKED_PERIOD_KEY) !== self::rankingPeriod()
            || ! Cache::has(self::ALT_CANDIDATES_CACHE_KEY);
    }

    /** @param list<string> $feeds */
    public static function restoreRestockedScores(array $feeds): int
    {
        // Only out-of-stock scores fall below the 5000 floor in CatalogScores.
        return DB::table('feed_products')
            ->whereIn('feed', $feeds)
            ->where('is_active', true)
            ->where('cascade_hidden', false)
            ->where('in_stock', true)
            ->where('catalog_score', '<', 5000)
            ->update(['catalog_score' => 100000]);
    }

    /**
     * @return array{total: int, updated_db: int, exact_matched_rules: int, alt_matched_rules: int, synced_meili: bool, updated_meili:int}
     */
    public function recomputeAndSync(bool $syncMeili = true): array
    {
        if (! Schema::hasTable('feed_products') || ! Schema::hasColumn('feed_products', 'catalog_score')) {
            return [
                'total' => 0,
                'updated_db' => 0,
                'exact_matched_rules' => 0,
                'alt_matched_rules' => 0,
                'synced_meili' => false,
                'updated_meili' => 0,
            ];
        }

        $period = self::rankingPeriod();
        if ($syncMeili) {
            Cache::forget(self::RANKED_PERIOD_KEY);
        }
        $start = hrtime(true);
        $result = $this->calculate();
        $calculated = hrtime(true);

        // Обновляем статистику совпадений в showcase_trend_rules
        $rules = $result['rules'];
        $exactRuleCounts = $result['exactRuleCounts'];
        $altRuleCounts = $result['altRuleCounts'];
        if (Schema::hasTable('showcase_trend_rules')) {
            $hasAltCol = Schema::hasColumn('showcase_trend_rules', 'alt_matched_count');
            DB::transaction(function () use ($rules, $exactRuleCounts, $altRuleCounts, $hasAltCol): void {
                foreach ($rules as $idx => $rule) {
                    $ec = (int) ($exactRuleCounts[$idx] ?? 0);
                    $ac = (int) ($altRuleCounts[$idx] ?? 0);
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

        // Пакетная запись изменённых catalog_score в БД
        $updated = 0;
        foreach ($result['scores']->batches(1500, changedOnly: true) as $chunk) {
            $updated += count($chunk);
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

        $saved = hrtime(true);
        $search = null;
        if ($syncMeili && config('scout.driver') === 'meilisearch') {
            $search = app(CatalogScoreSync::class)->reconcile($result['scores']);
        }

        $searched = hrtime(true);
        $expires = now()->addDays(21);
        Cache::put(self::ALT_CANDIDATES_CACHE_KEY, $result['altCacheForHome'], $expires);
        TrendBrandIndex::publish($result['topBrands']);
        if ($syncMeili && $result['scores']->count() > 0) {
            Cache::put(self::RANKED_PERIOD_KEY, $period, $expires);
        }
        Log::info('Catalog ranking timings', [
            'calculation_ms' => (int) round(($calculated - $start) / 1e6),
            'persistence_ms' => (int) round(($saved - $calculated) / 1e6),
            'search_ms' => (int) round(($searched - $saved) / 1e6),
            'products' => $result['scores']->count(),
            'changed' => $updated,
            'meili_changed' => $search['changed'] ?? null,
            'meili_read_ms' => $search['read_ms'] ?? null,
            'meili_write_ms' => $search['write_ms'] ?? null,
        ]);

        return [
            'total' => $result['scores']->count(),
            'updated_db' => $updated,
            'exact_matched_rules' => count($exactRuleCounts),
            'alt_matched_rules' => count($altRuleCounts),
            'synced_meili' => $search !== null,
            'updated_meili' => $search['changed'] ?? 0,
        ];
    }

    /** @return array{total:int, would_update:int, meili_changes:?int, meili_read_ms:?int, exact_matched_rules:int, alt_matched_rules:int} */
    public function preview(bool $checkMeili = false): array
    {
        $result = $this->calculate();
        $changed = 0;
        foreach ($result['scores']->batches(1500, changedOnly: true) as $batch) {
            $changed += count($batch);
        }

        $search = $checkMeili ? app(CatalogScoreSync::class)->reconcile($result['scores'], preview: true) : null;

        return [
            'total' => $result['scores']->count(),
            'would_update' => $changed,
            'meili_changes' => $search['changed'] ?? null,
            'meili_read_ms' => $search['read_ms'] ?? null,
            'exact_matched_rules' => count($result['exactRuleCounts']),
            'alt_matched_rules' => count($result['altRuleCounts']),
        ];
    }

    /** @return array{scores:CatalogScores, rules:array, exactRuleCounts:array, altRuleCounts:array, altCacheForHome:array, topBrands:array} */
    private function calculate(): array
    {
        $rules = $this->loadRules();
        [$catToL1, $luggageCatIds] = CatalogCategoryMap::load();
        $trendBrands = new TrendBrandIndex;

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

        $scores = new CatalogScores;
        $brandToInt = [];
        $l1ToInt = [];
        $nextBrandId = 1;
        $nextL1Id = 1;

        $exactRuleCounts = [];
        /** @var array<int, array<int, array{id: int, score: int, brand_int: int, offset: int}>> $altPoolByRule */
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
                $trendBrands,
                $luggageCatIds,
                $excludeRegex,
                $minPrice,
                $weekSeed,
                $scores,
                &$brandToInt,
                &$l1ToInt,
                &$nextBrandId,
                &$nextL1Id,
                &$exactRuleCounts,
                &$altPoolByRule
            ): void {
                foreach ($rows as $r) {
                    $id = (int) $r->id;
                    $inStock = (bool) $r->in_stock;
                    $current = (int) ($r->catalog_score ?? 0);
                    $jitter = abs(crc32($id.':'.$weekSeed)) % 1400;
                    if (! $inStock) {
                        $scores->add($id, $current, 1500 + $jitter, 0, null);

                        continue;
                    }

                    $catId = $r->category_id !== null ? (int) $r->category_id : 0;
                    $l1 = $catToL1[$catId] ?? 'other';
                    if (! isset($l1ToInt[$l1])) {
                        $l1ToInt[$l1] = $nextL1Id++;
                    }

                    $brandKey = mb_strtolower(trim((string) ($r->brand ?: $r->feed)));
                    if ($brandKey === '') {
                        $brandKey = (string) $r->feed;
                    }
                    if (! isset($brandToInt[$brandKey])) {
                        $brandToInt[$brandKey] = $nextBrandId++;
                    }
                    $bInt = $brandToInt[$brandKey];

                    $trendBrands->add($catToL1[$catId] ?? null, $r->brand);

                    $price = (float) $r->price;
                    $hasImage = ! empty($r->image_url);
                    $nameStr = (string) ($r->name ?? '');
                    $pathStr = (string) ($r->category_path ?? '');
                    $foldedName = $this->normalizeText($nameStr);
                    $isRefill = preg_match('/(?:\brefill\b|αναπληρ|ανταλλακτικ|сменн)/u', $foldedName) === 1;
                    $isNoise = $isRefill || ($excludeRegex !== '' && preg_match($excludeRegex, $nameStr.' '.$pathStr) === 1);
                    $isLuggage = ($r->feed === 'samsonite')
                        || isset($luggageCatIds[$catId])
                        || preg_match('/\b(suitcase|luggage|trolley|spinner|carry-?on)\b|βαλιτσ|βαλίτσ|чемодан/iu', $nameStr.' '.$pathStr) === 1;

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
                    if (! empty($r->image_urls) && substr_count((string) $r->image_urls, 'http') >= 2) {
                        $mod += 900;
                    }
                    if (! $hasImage) {
                        $mod -= 18000;
                    }
                    if ($isNoise || ($price > 0 && $price < 15.0 && in_array($l1, ['shoes', 'clothing', 'accessories'], true))) {
                        $mod -= 12000;
                    }

                    $bestExactScore = 0;
                    $searchHay = null;
                    $metaHay = null;

                    // Эшелон 1: точное совпадение с правилами LLM-граундинга
                    if ($hasImage && ! $isNoise && $price >= $minPrice && isset($brandRuleMap[$brandKey])) {
                        $searchHay = $this->normalizeText((string) ($r->search_text ?: $nameStr));
                        $metaHay = $this->normalizeText($nameStr.' '.$pathStr.' '.($r->gender ?? ''));

                        foreach ($brandRuleMap[$brandKey] as $ruleIdx) {
                            $rule = $rules[$ruleIdx];
                            if ($rule['category_l1'] !== null && $l1 !== 'other' && $l1 !== $rule['category_l1']) {
                                continue;
                            }
                            if (! $this->allTokensMatch($searchHay, $rule['must_tokens'])) {
                                continue;
                            }
                            if ($this->anyTokenMatches($metaHay, $rule['exclude_tokens'])) {
                                continue;
                            }

                            $exactRuleCounts[$ruleIdx] = ($exactRuleCounts[$ruleIdx] ?? 0) + 1;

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

                    $tier = $bestExactScore > 0 ? $bestExactScore : 200000 - ($isLuggage ? 15000 : 0);
                    $offset = $scores->add($id, $current, $tier + $mod + $jitter, $bInt, $l1ToInt[$l1]);

                    // Сбор кандидатов в Эшелон 2 (стилевые альтернативы) для правил по L1
                    if ($bestExactScore === 0 && $hasImage && ! $isNoise && ! $isLuggage && $price >= $minPrice && isset($l1AltRules[$l1])) {
                        $searchHay ??= $this->normalizeText((string) ($r->search_text ?: $nameStr));
                        $metaHay ??= $this->normalizeText($nameStr.' '.$pathStr.' '.($r->gender ?? ''));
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
                            if (! isset($altPoolByRule[$ruleIdx])) {
                                $altPoolByRule[$ruleIdx] = [['id' => $id, 'score' => $altScore, 'brand_int' => $bInt, 'offset' => $offset]];
                            } elseif (count($altPoolByRule[$ruleIdx]) < 60) {
                                $altPoolByRule[$ruleIdx][] = ['id' => $id, 'score' => $altScore, 'brand_int' => $bInt, 'offset' => $offset];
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
                                    $altPoolByRule[$ruleIdx][$minIdx] = ['id' => $id, 'score' => $altScore, 'brand_int' => $bInt, 'offset' => $offset];
                                }
                            }
                        }
                    }
                }
            });

        $topBrands = $trendBrands->top();
        unset($trendBrands);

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
                $bInt = $cand['brand_int'];
                if (($brandUsed[$bInt] ?? 0) >= 2) {
                    continue;
                }
                $brandUsed[$bInt] = ($brandUsed[$bInt] ?? 0) + 1;
                $picked[] = $cid;

                $scores->promote($cand['offset'], $cand['score']);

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

        $scores->applyDecay();

        return compact('scores', 'rules', 'exactRuleCounts', 'altRuleCounts', 'altCacheForHome', 'topBrands');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function loadRules(): array
    {
        if (! Schema::hasTable('showcase_trend_rules')) {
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
                'alt_color' => ($hasAltCols && ! empty($row->alt_color)) ? (string) $row->alt_color : null,
                'category_l1' => ! empty($row->category_l1) ? (string) $row->category_l1 : null,
                'rank' => max(1, min(20, (int) ($row->rank ?? 10))),
                'source' => (string) ($row->source ?? 'llm'),
            ];
        }

        return $out;
    }

    /**
     * @return array<int, string>
     */
    private function decodeTokenArray(mixed $json): array
    {
        $arr = is_string($json) ? json_decode($json, true) : (is_array($json) ? $json : []);
        if (! is_array($arr)) {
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
     * @param  array<int, string>  $tokens
     */
    private function allTokensMatch(string $haystack, array $tokens): bool
    {
        foreach ($tokens as $tok) {
            if (! $this->tokenMatches($haystack, $tok)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<int, string>  $tokens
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
        if ($token === '' || ! str_contains($haystack, $token)) {
            return false;
        }
        if (preg_match('/^[a-z0-9.\-]+$/', $token) === 1 && strlen($token) <= 6) {
            return preg_match('/(?<![a-z0-9])'.preg_quote($token, '/').'(?![a-z0-9])/', $haystack) === 1;
        }

        return true;
    }
}
