<?php

namespace App\Console\Commands;

use App\Services\CurrencyService;
use App\Services\SystemMonitorService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SyncNbgRates extends Command
{
    public const RETRY_KEY = 'currency:nbg:retry';

    protected $signature = 'currency:sync-nbg';

    protected $description = 'Синхронизирует официальный курс EUR → GEL из API Национального банка Грузии (NBG)';

    public function handle(CurrencyService $currency): int
    {
        $url = 'https://nbg.gov.ge/gw/api/ct/monetarypolicy/currencies/en/json/?currencies=EUR';

        try {
            $currency->activateDueRate();
            $response = Http::connectTimeout(4)
                ->timeout(10)
                ->retry([750, 2000], when: static fn (\Throwable $e): bool => $e instanceof ConnectionException || ($e instanceof RequestException &&
                        ($e->response->serverError() || in_array($e->response->status(), [408, 429], true)))
                )
                ->acceptJson()
                ->get($url)
                ->throw();

            $eur = collect($response->json('0.currencies', []))->firstWhere('code', 'EUR');
            $quantity = $eur['quantity'] ?? 1;
            if (! is_numeric($eur['rate'] ?? null) || ! is_numeric($quantity) || $quantity <= 0) {
                throw new \UnexpectedValueException('Missing or invalid EUR rate/quantity.');
            }

            $rate = round((float) $eur['rate'] / $quantity, 6);
            if (! is_finite($rate) || $rate < 1.5 || $rate > 10.0) {
                throw new \UnexpectedValueException('EUR/GEL outside allowed range.');
            }

            $rawDate = $eur['validFromDate'] ?? $response->json('0.date');
            if (! is_string($rawDate) || ! preg_match('/^\d{4}-\d{2}-\d{2}(?:T00:00:00(?:\.0+)?Z?)?$/D', $rawDate)
                || ! checkdate((int) substr($rawDate, 5, 2), (int) substr($rawDate, 8, 2), (int) $rawDate)) {
                throw new \UnexpectedValueException('Invalid NBG effective date.');
            }

            $date = Carbon::parse($rawDate, 'UTC')->toDateString();
            if ($date > now('UTC')->addDay()->toDateString()) {
                throw new \UnexpectedValueException('Unexpected future NBG date.');
            }

            $currency->storeNbgRate($rate, $date);
            Cache::forget(self::RETRY_KEY);
            $this->info("NBG EUR/GEL synced: 1 EUR = {$rate} GEL (valid from {$date})");

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $reason = match (true) {
                $e instanceof RequestException => 'HTTP '.$e->response->status(),
                $e instanceof ConnectionException, $e instanceof \UnexpectedValueException => mb_substr($e->getMessage(), 0, 300),
                default => $e::class.' ('.$e->getCode().')',
            };
            SystemMonitorService::recordCommandFailure('currency:sync-nbg', $reason);
            Log::error('NBG sync failed: '.$reason);
            $this->error('NBG sync failed: '.$reason);
            Cache::put(self::RETRY_KEY, true, now()->addHour());

            return self::FAILURE;
        }
    }
}
