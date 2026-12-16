<?php

namespace App\Services\Feeds;

/** Prefer positive in-stock prices. If none qualify, count all members and use all positive prices. */
final class VariantPriceRange
{
    private int $members = 0;

    private int $available = 0;

    private ?int $min = null;

    private ?int $max = null;

    public function add(float $price, bool $inStock): void
    {
        $this->members++;
        if ($price <= 0 || (! $inStock && $this->available > 0)) {
            return;
        }

        $cents = (int) round($price * 100);
        if ($inStock && ++$this->available === 1) {
            $this->min = $this->max = $cents;
        }
        $this->min = min($this->min ?? $cents, $cents);
        $this->max = max($this->max ?? $cents, $cents);
    }

    public function minimum(): ?float
    {
        return $this->min === null ? null : $this->min / 100;
    }

    public function count(): int
    {
        return min(65000, $this->available ?: $this->members);
    }

    public function hasRange(): bool
    {
        return $this->min !== null && $this->max - $this->min >= 50;
    }
}
