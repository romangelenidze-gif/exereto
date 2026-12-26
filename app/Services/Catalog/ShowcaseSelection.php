<?php

namespace App\Services\Catalog;

final class ShowcaseSelection
{
    // Shared only by sections in the same rebuild. Quotas restart for each pick.
    private array $usedIds = [];

    private array $usedOfferGroups = [];

    private array $usedModelCodes = [];

    /**
     * Алгоритм разнообразия (Diversity Re-ranking).
     *
     * @param  array<int, array{product: object, l1: string, score: float, rule_key: ?string}>  $candidates
     * @return array<int, int>
     */
    public function pick(
        array $candidates,
        int $limit,
        int $maxPerBrandFirstHalf = 1,
        int $maxPerBrandTotal = 2,
        int $maxPerL1FirstHalf = 2,
        int $maxPerL1Total = 4,
        int $maxPerFeedTotal = 6
    ): array {
        if ($limit <= 0 || $candidates === []) {
            return [];
        }

        $selected = [];
        $brandCount = [];
        $l1Count = [];
        $feedCount = [];
        $ruleUsed = [];

        foreach ([false, true] as $relaxed) {
            foreach ($candidates as $item) {
                if (count($selected) >= $limit) {
                    break 2;
                }

                $p = $item['product'];
                $id = (int) $p->id;
                $offerKey = ! empty($p->offer_group_key) ? mb_strtolower((string) $p->offer_group_key) : null;
                $modelKey = $p->color_family ?? mb_strtolower(trim((string) ($p->model_code ?: $p->sku ?: $p->name)));

                if (isset($this->usedIds[$id])) {
                    continue;
                }
                if ($offerKey !== null && isset($this->usedOfferGroups[$offerKey])) {
                    continue;
                }
                if (isset($this->usedModelCodes[$modelKey])) {
                    continue;
                }

                $brandKey = mb_strtolower(trim((string) ($p->brand ?: $p->feed)));
                $l1 = $item['l1'];
                $feed = (string) $p->feed;
                $rk = $item['rule_key'];

                $inFirstHalf = count($selected) < 6;
                $brandLimit = $relaxed
                    ? max(3, $maxPerBrandTotal + 1)
                    : ($inFirstHalf ? $maxPerBrandFirstHalf : $maxPerBrandTotal);
                $l1Limit = $relaxed
                    ? $limit
                    : ($inFirstHalf ? $maxPerL1FirstHalf : $maxPerL1Total);
                $feedLimit = $relaxed ? $limit : $maxPerFeedTotal;

                if (($brandCount[$brandKey] ?? 0) >= $brandLimit) {
                    continue;
                }
                if (($l1Count[$l1] ?? 0) >= $l1Limit) {
                    continue;
                }
                if (($feedCount[$feed] ?? 0) >= $feedLimit) {
                    continue;
                }
                if (! $relaxed && $rk !== null && isset($ruleUsed[$rk])) {
                    continue;
                }

                $selected[] = $id;
                $this->usedIds[$id] = true;
                if ($offerKey !== null) {
                    $this->usedOfferGroups[$offerKey] = true;
                }
                $this->usedModelCodes[$modelKey] = true;
                $brandCount[$brandKey] = ($brandCount[$brandKey] ?? 0) + 1;
                $l1Count[$l1] = ($l1Count[$l1] ?? 0) + 1;
                $feedCount[$feed] = ($feedCount[$feed] ?? 0) + 1;
                if ($rk !== null) {
                    $ruleUsed[$rk] = true;
                }
            }
        }

        return $selected;
    }
}
