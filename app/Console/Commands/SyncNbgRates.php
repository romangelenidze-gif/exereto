<?php

namespace App\Console\Commands;

use App\Services\CurrencyService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class SyncNbgRates extends Command
{
    protected $signature = 'currency:sync-nbg';
    protected $description = 'Синхронизирует официальный курс EUR → GEL из API Национального банка Грузии (NBG)';

    public function handle(CurrencyService $currency): int
    {
        $url = 'https://nbg.gov.ge/gw/api/ct/monetarypolicy/currencies/en/json/?currencies=EUR';

        try {
            $response = Http::timeout(10)
                ->retry(2, 500)
                ->acceptJson()
                ->get($url);

            if (!$response->successful()) {
                $this->error('NBG API HTTP ' . $response->status());
                return self::FAILURE;
            }

            $payload = $response->json();
            $currencies = $payload[0]['currencies'] ?? [];
            $eur = null;

            foreach ($currencies as $item) {
                if (strtoupper((string) ($item['code'] ?? '')) === 'EUR') {
                    $eur = $item;
                    break;
                }
            }

            if (!$eur || empty($eur['rate'])) {
                $this->error('EUR rate not found in NBG response.');
                return self::FAILURE;
            }

            $quantity = max(1, (int) ($eur['quantity'] ?? 1));
            $unitRate = round((float) $eur['rate'] / $quantity, 6);

            // Защита от битого ответа API
            if ($unitRate < 1.5 || $unitRate > 10.0) {
                $this->error("Unexpected EUR/GEL rate: {$unitRate}");
                return self::FAILURE;
            }

            $rawDate = $eur['validFromDate'] ?? $payload[0]['date'] ?? null;
            $rateDate = $rawDate ? Carbon::parse((string) $rawDate)->toDateString() : now()->toDateString();

            DB::table('exchange_rates')->updateOrInsert(
                ['pair' => 'EUR_GEL'],
                [
                    'rate' => $unitRate,
                    'source' => 'nbg',
                    'rate_date' => $rateDate,
                    'fetched_at' => now(),
                    'updated_at' => now(),
                    'created_at' => now(),
                ]
            );

            $currency->putRateCache($unitRate, $rateDate);

            $this->info("NBG EUR/GEL synced: 1 EUR = {$unitRate} GEL (valid from {$rateDate})");
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('NBG sync failed: ' . $e->getMessage());
            return self::FAILURE;
        }
    }
}