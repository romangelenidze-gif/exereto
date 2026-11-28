<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class CurrencyService
{
    public const COOKIE_NAME = 'exereto_currency';
    public const CACHE_KEY = 'currency:rate:EUR_GEL';
    public const FALLBACK_EUR_GEL = 2.95;

    /** @var array{rate: float, date: ?string}|null */
    private ?array $memoRate = null;

    /**
     * Активная валюта текущего запроса:
     * 1) ручной выбор из cookie;
     * 2) иначе GEL только для грузинского (/ka), EUR для /en и /ru.
     */
    public function code(): string
    {
        $cookie = strtoupper((string) request()->cookie(self::COOKIE_NAME, ''));
        if (in_array($cookie, ['EUR', 'GEL'], true)) {
            return $cookie;
        }

        return app()->getLocale() === 'ka' ? 'GEL' : 'EUR';
    }

    public function isGel(): bool
    {
        return $this->code() === 'GEL';
    }

    public function symbol(?string $code = null): string
    {
        return ($code ?? $this->code()) === 'GEL' ? '₾' : '€';
    }

    /**
     * Текущий курс 1 EUR → GEL (NBG), кэшированный в памяти процесса и Redis.
     */
    public function eurToGelRate(): float
    {
        return $this->rateMeta()['rate'];
    }

    public function rateDate(): ?string
    {
        return $this->rateMeta()['date'];
    }

    /**
     * @return array{rate: float, date: ?string}
     */
    public function rateMeta(): array
    {
        if ($this->memoRate !== null) {
            return $this->memoRate;
        }

        $cached = Cache::remember(self::CACHE_KEY, now()->addHours(12), function (): array {
            try {
                $row = DB::table('exchange_rates')
                    ->where('pair', 'EUR_GEL')
                    ->first(['rate', 'rate_date']);

                if ($row && (float) $row->rate > 0) {
                    return [
                        'rate' => (float) $row->rate,
                        'date' => $row->rate_date ? (string) $row->rate_date : null,
                    ];
                }
            } catch (\Throwable) {
            }

            return [
                'rate' => self::FALLBACK_EUR_GEL,
                'date' => null,
            ];
        });

        return $this->memoRate = [
            'rate' => (float) ($cached['rate'] ?? self::FALLBACK_EUR_GEL),
            'date' => isset($cached['date']) ? (string) $cached['date'] : null,
        ];
    }

    /**
     * Конвертирует сумму из EUR в активную (или указанную) валюту.
     */
    public function convert(float $eurAmount, ?string $toCurrency = null): float
    {
        $code = $toCurrency ?? $this->code();
        if ($code === 'GEL') {
            return round($eurAmount * $this->eurToGelRate(), 2);
        }

        return round($eurAmount, 2);
    }

    /**
     * Переводит сумму из активной валюты обратно в EUR (для фильтров Meilisearch/БД).
     */
    public function toEur(float $displayAmount, ?string $fromCurrency = null): float
    {
        $code = $fromCurrency ?? $this->code();
        if ($code === 'GEL') {
            $rate = $this->eurToGelRate();
            return $rate > 0 ? round($displayAmount / $rate, 2) : $displayAmount;
        }

        return round($displayAmount, 2);
    }

    /**
     * Форматирует сумму из EUR: `€88.00` или `256.40 ₾`.
     */
    public function format(float $eurAmount, ?string $toCurrency = null): string
    {
        $code = $toCurrency ?? $this->code();
        $amount = $this->convert($eurAmount, $code);
        $formatted = number_format($amount, 2, '.', ',');

        return $code === 'GEL'
            ? $formatted . ' ₾'
            : '€' . $formatted;
    }

    /**
     * Форматирует уже введённое целое значение в активной валюте (для чипов фильтра).
     */
    public function formatRawInt(int|float $amount, ?string $currency = null): string
    {
        $code = $currency ?? $this->code();
        $num = (string) (int) round((float) $amount);

        return $code === 'GEL' ? $num . ' ₾' : '€' . $num;
    }

    /**
     * Обновляет кэш в памяти и Redis после синхронизации с NBG.
     */
    public function putRateCache(float $rate, ?string $rateDate): void
    {
        $payload = ['rate' => $rate, 'date' => $rateDate];
        Cache::put(self::CACHE_KEY, $payload, now()->addHours(24));
        $this->memoRate = $payload;
    }
}