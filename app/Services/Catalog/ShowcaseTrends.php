<?php

namespace App\Services\Catalog;

use App\Services\FeedCategoryTiles;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ShowcaseTrends
{
    private const TRENDING_POOL_LIMIT = 240;

    public function __construct(
        private readonly ShowcaseProducts $products,
        private readonly ShowcaseSelection $selection,
        private readonly FeedCategoryTiles $categoryTiles,
    ) {}

    /**
     * Секция 1: В тренде сейчас — быстрые индексные курсоры по idx_fp_active_stock_brand без ORDER BY id.
     *
     * @return array{ids: array<int, int>, pool_ids: array<int, int>, matched_rules: int, total_rules: int}
     */
    public function buildTrendingIds(int $limit): array
    {
        $rules = $this->loadTrendRules();
        $minPrice = (float) config('home_showcase.quality_gate.min_price', 25.0);

        $allBrandVariants = [];
        $brandKeyToRuleIndexes = [];

        foreach ($rules as $idx => $rule) {
            $rules[$idx]['must_tokens'] = array_values(array_filter(array_map(
                fn ($t) => $this->normalizeForMatch((string) $t),
                $rule['must_tokens']
            )));
            $rules[$idx]['any_tokens'] = array_values(array_filter(array_map(
                fn ($t) => $this->normalizeForMatch((string) $t),
                $rule['any_tokens']
            )));
            $rules[$idx]['exclude_tokens'] = array_values(array_filter(array_map(
                fn ($t) => $this->normalizeForMatch((string) $t),
                $rule['exclude_tokens']
            )));

            $variants = $this->categoryTiles->resolveMatchingBrands($rule['brand']);
            if ($variants === []) {
                $variants = [$rule['brand']];
            }
            foreach ($variants as $v) {
                $vTrim = trim((string) $v);
                if ($vTrim === '') {
                    continue;
                }
                $vKey = mb_strtolower($vTrim);
                $allBrandVariants[$vKey] = $vTrim;
                $brandKeyToRuleIndexes[$vKey][$idx] = true;
            }
        }

        /** @var array<int, array<int, array{product: object, l1: string, score: float, rule_key: string}>> $ruleTopCandidates */
        $ruleTopCandidates = [];
        /** @var array<int, int> $ruleMatchCounts */
        $ruleMatchCounts = [];

        foreach ($allBrandVariants as $bKey => $brandVariant) {
            $ruleIndexes = array_keys($brandKeyToRuleIndexes[$bKey] ?? []);
            if ($ruleIndexes === []) {
                continue;
            }

            $cursor = $this->products->query()
                ->addSelect(['search_text', 'category_path'])
                ->where('brand', $brandVariant)
                ->where('price', '>=', $minPrice)
                ->cursor();

            foreach ($cursor as $product) {
                if (empty($product->image_url)) {
                    continue;
                }

                $l1 = $this->products->root($product);
                if (! ShowcaseQuality::accepts($product, $l1, $minPrice)) {
                    continue;
                }

                $searchHaystack = $this->normalizeForMatch((string) ($product->search_text ?: $product->name));
                $metaHaystack = $this->normalizeForMatch(
                    (string) $product->name.' '.($product->category_path ?? '').' '.($product->gender ?? '')
                );

                foreach ($ruleIndexes as $ruleIdx) {
                    $rule = $rules[$ruleIdx];

                    if ($rule['category_l1'] !== null && $l1 !== null && $l1 !== $rule['category_l1']) {
                        continue;
                    }

                    $allMustFound = true;
                    foreach ($rule['must_tokens'] as $token) {
                        if (! $this->tokenMatches($searchHaystack, $token)) {
                            $allMustFound = false;
                            break;
                        }
                    }
                    if (! $allMustFound) {
                        continue;
                    }

                    $excluded = false;
                    foreach ($rule['exclude_tokens'] as $ex) {
                        if ($ex !== '' && $this->tokenMatches($metaHaystack, $ex)) {
                            $excluded = true;
                            break;
                        }
                    }
                    if ($excluded) {
                        continue;
                    }

                    if (ShowcaseQuality::looksLikeInfantKidsShoe($product, $l1, $rule['exclude_tokens'])) {
                        continue;
                    }

                    $ruleMatchCounts[$ruleIdx] = ($ruleMatchCounts[$ruleIdx] ?? 0) + 1;

                    $score = (11 - min(10, (int) $rule['rank'])) * 14.0;
                    if (($rule['source'] ?? 'llm') === 'manual') {
                        $score += 60.0;
                    }
                    foreach ($rule['any_tokens'] as $any) {
                        if ($any !== '' && $this->tokenMatches($metaHaystack, $any)) {
                            $score += 8.0;
                            break;
                        }
                    }
                    if ((int) $product->offers_count >= 2) {
                        $score += 14.0;
                    }
                    $score += min(18.0, ((int) $product->discount_percent) * 0.35);
                    $score += min(10.0, max(0, (int) $product->variants_count - 1) * 2.5);
                    $score += min(14.0, ((int) $product->priority_score) / 10.0);

                    $entry = [
                        'product' => $product,
                        'l1' => $l1 ?? ($rule['category_l1'] ?? 'other'),
                        'score' => $score,
                        'rule_key' => mb_strtolower($rule['brand'].'|'.$rule['model']),
                    ];

                    if (! isset($ruleTopCandidates[$ruleIdx])) {
                        $ruleTopCandidates[$ruleIdx] = [$entry];
                    } elseif (count($ruleTopCandidates[$ruleIdx]) < 6) {
                        $ruleTopCandidates[$ruleIdx][] = $entry;
                        usort($ruleTopCandidates[$ruleIdx], static fn ($a, $b) => $b['score'] <=> $a['score']);
                    } elseif ($score > $ruleTopCandidates[$ruleIdx][5]['score']) {
                        $ruleTopCandidates[$ruleIdx][5] = $entry;
                        usort($ruleTopCandidates[$ruleIdx], static fn ($a, $b) => $b['score'] <=> $a['score']);
                    }
                }
            }
        }

        // Если точной модели из LLM-граундинга нет в каталоге — подставляем стилевые альтернативы
        $altByRuleId = Cache::get(CatalogRankerService::ALT_CANDIDATES_CACHE_KEY);
        if (is_array($altByRuleId) && $altByRuleId !== []) {
            $missingAltIds = [];
            foreach ($rules as $idx => $rule) {
                $rId = $rule['id'] ?? null;
                if (empty($ruleTopCandidates[$idx]) && $rId !== null && ! empty($altByRuleId[$rId])) {
                    foreach ((array) $altByRuleId[$rId] as $aid) {
                        $missingAltIds[(int) $aid] = true;
                    }
                }
            }
            if ($missingAltIds !== []) {
                $altProducts = $this->products->query()
                    ->whereIn('id', array_keys($missingAltIds))
                    ->get()
                    ->keyBy('id');

                foreach ($rules as $idx => $rule) {
                    $rId = $rule['id'] ?? null;
                    if (! empty($ruleTopCandidates[$idx]) || $rId === null || empty($altByRuleId[$rId])) {
                        continue;
                    }
                    foreach ((array) $altByRuleId[$rId] as $pos => $aid) {
                        $prod = $altProducts->get((int) $aid);
                        if (! $prod || empty($prod->image_url)) {
                            continue;
                        }
                        $l1 = $this->products->root($prod);
                        $ruleTopCandidates[$idx][] = [
                            'product' => $prod,
                            'l1' => $l1 ?? ($rule['category_l1'] ?? 'other'),
                            'score' => (11 - min(10, (int) $rule['rank'])) * 10.0 - ($pos * 2.0),
                            'rule_key' => 'alt:'.mb_strtolower($rule['brand'].'|'.$rule['model']),
                        ];
                    }
                }
            }
        }

        $matchedRules = 0;
        if (Schema::hasTable('showcase_trend_rules')) {
            DB::transaction(function () use ($rules, $ruleMatchCounts, &$matchedRules): void {
                foreach ($rules as $idx => $rule) {
                    $cnt = (int) ($ruleMatchCounts[$idx] ?? 0);
                    if ($cnt > 0) {
                        $matchedRules++;
                    }
                    if ($rule['id'] !== null) {
                        DB::table('showcase_trend_rules')
                            ->where('id', $rule['id'])
                            ->update(['matched_count' => $cnt]);
                    }
                }
            });
        } else {
            foreach ($ruleMatchCounts as $cnt) {
                if ($cnt > 0) {
                    $matchedRules++;
                }
            }
        }

        $homeCandidates = [];
        $poolCandidates = [];
        foreach ($ruleTopCandidates as $topList) {
            foreach (array_slice($topList, 0, 2) as $entry) {
                $homeCandidates[] = $entry;
            }
            foreach ($topList as $entry) {
                $poolCandidates[] = $entry;
            }
        }

        usort($homeCandidates, static fn ($a, $b) => $b['score'] <=> $a['score']);
        usort($poolCandidates, static fn ($a, $b) => $b['score'] <=> $a['score']);

        $picked = $this->selection->pick(
            $homeCandidates,
            $limit,
            maxPerBrandFirstHalf: 1,
            maxPerBrandTotal: 2,
            maxPerL1FirstHalf: 2,
            maxPerL1Total: 4
        );

        $poolIds = $picked;
        $poolSeen = array_fill_keys($picked, true);
        foreach ($poolCandidates as $entry) {
            if (count($poolIds) >= self::TRENDING_POOL_LIMIT) {
                break;
            }
            $pid = (int) $entry['product']->id;
            if (! isset($poolSeen[$pid])) {
                $poolSeen[$pid] = true;
                $poolIds[] = $pid;
            }
        }

        if (count($picked) < $limit) {
            $fallbackRows = $this->products->query()
                ->where('price', '>=', $minPrice)
                ->orderByDesc('priority_score')
                ->limit(220)
                ->get();

            $fbCandidates = [];
            foreach ($fallbackRows as $product) {
                $l1 = $this->products->root($product);
                if (! ShowcaseQuality::accepts($product, $l1, $minPrice)) {
                    continue;
                }
                if (ShowcaseQuality::looksLikeInfantKidsShoe($product, $l1, ['kids'])) {
                    continue;
                }
                $fbCandidates[] = [
                    'product' => $product,
                    'l1' => $l1 ?? 'other',
                    'score' => (float) $product->priority_score,
                    'rule_key' => null,
                ];
            }

            $more = $this->selection->pick(
                $fbCandidates,
                $limit - count($picked),
                maxPerBrandFirstHalf: 1,
                maxPerBrandTotal: 2,
                maxPerL1FirstHalf: 2,
                maxPerL1Total: 4
            );
            $picked = array_merge($picked, $more);
            foreach ($more as $pid) {
                if (! isset($poolSeen[$pid])) {
                    $poolSeen[$pid] = true;
                    $poolIds[] = $pid;
                }
            }
        }

        return [
            'ids' => $picked,
            'pool_ids' => $poolIds,
            'matched_rules' => $matchedRules,
            'total_rules' => count($rules),
        ];
    }

    private function normalizeForMatch(string $text): string
    {
        $text = mb_strtolower(trim($text));

        return preg_replace('/[\x{2010}-\x{2015}\x{2212}]/u', '-', $text) ?? $text;
    }

    private function tokenMatches(string $haystack, string $token): bool
    {
        if ($token === '') {
            return false;
        }
        if (str_contains($haystack, $token)) {
            return true;
        }
        if (str_contains($token, '-')) {
            return str_contains($haystack, str_replace('-', ' ', $token))
                || str_contains($haystack, str_replace('-', '', $token));
        }

        return false;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function loadTrendRules(): array
    {
        if (Schema::hasTable('showcase_trend_rules')) {
            $rows = DB::table('showcase_trend_rules')
                ->where('is_active', true)
                ->orderByRaw("CASE WHEN source = 'manual' THEN 0 ELSE 1 END")
                ->orderBy('rank')
                ->orderBy('id')
                ->get();

            if ($rows->isNotEmpty()) {
                $out = [];
                foreach ($rows as $row) {
                    $must = json_decode((string) $row->must_tokens, true);
                    if (! is_array($must) || $must === []) {
                        continue;
                    }
                    $any = json_decode((string) ($row->any_tokens ?? '[]'), true);
                    $ex = json_decode((string) ($row->exclude_tokens ?? '[]'), true);

                    $out[] = [
                        'id' => (int) $row->id,
                        'brand' => (string) $row->brand,
                        'model' => (string) $row->model,
                        'must_tokens' => $must,
                        'any_tokens' => is_array($any) ? $any : [],
                        'exclude_tokens' => is_array($ex) ? $ex : [],
                        'category_l1' => $row->category_l1 ? (string) $row->category_l1 : null,
                        'rank' => (int) $row->rank,
                        'source' => (string) $row->source,
                    ];
                }
                if ($out !== []) {
                    return $out;
                }
            }
        }

        $seed = [];
        foreach ((array) config('home_showcase.seed_trends', []) as $item) {
            $seed[] = [
                'id' => null,
                'brand' => (string) $item['brand'],
                'model' => (string) $item['model'],
                'must_tokens' => (array) $item['must_tokens'],
                'any_tokens' => (array) ($item['any_tokens'] ?? []),
                'exclude_tokens' => (array) ($item['exclude_tokens'] ?? []),
                'category_l1' => $item['category_l1'] ?? null,
                'rank' => (int) ($item['rank'] ?? 5),
                'source' => 'seed',
            ];
        }

        return $seed;
    }
}
