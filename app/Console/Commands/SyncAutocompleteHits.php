<?php

namespace App\Console\Commands;

use App\Services\Autocomplete\AutocompleteHitSync;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class SyncAutocompleteHits extends Command
{
    protected $signature = 'autocomplete:sync-hits';

    protected $description = 'Sync search query counts from Redis to autocomplete suggestions';

    public function handle(AutocompleteHitSync $sync): int
    {
        try {
            $sync->sync();

            return self::SUCCESS;
        } catch (Throwable $error) {
            Log::error('Autocomplete hit sync failed', ['exception_type' => $error::class, 'code' => $error->getCode()]);
            $this->error('Autocomplete hit sync failed. Retry after checking Redis and the database.');

            return self::FAILURE;
        }
    }
}
