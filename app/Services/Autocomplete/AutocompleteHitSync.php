<?php

namespace App\Services\Autocomplete;

use App\Services\Feeds\FeedText;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use RuntimeException;

class AutocompleteHitSync
{
    private const LIVE = 'autocomplete_hits_counter';

    public function sync(): void
    {
        $batch = DB::transaction(function (): ?string {
            $state = DB::table('autocomplete_sync_state')->where('id', 1)->lockForUpdate()->firstOrFail();
            $last = (int) $state->last_batch;
            $previous = self::LIVE.':batch:'.$last;

            // A crash after commit can leave a batch awaiting acknowledgement.
            if ($last > 0 && Redis::exists($previous)) {
                $this->acknowledge($previous);
            }

            $pending = self::LIVE.':batch:'.($last + 1);
            if (! Redis::exists($pending)) {
                if (! Redis::exists(self::LIVE)) {
                    return null;
                }
                if (! Redis::renamenx(self::LIVE, $pending)) {
                    throw new RuntimeException('Cannot reserve autocomplete hits.');
                }
            }

            $hits = Redis::hgetall($pending);
            if (! $hits) {
                throw new RuntimeException('Cannot read reserved autocomplete hits.');
            }

            $this->record($hits);
            DB::table('autocomplete_sync_state')->where('id', 1)->update(['last_batch' => $last + 1]);

            return $pending;
        });

        if ($batch !== null) {
            $this->acknowledge($batch);
        }
    }

    private function acknowledge(string $batch): void
    {
        if (Cache::increment('autocomplete:cache_ver') === false || Redis::del($batch) === false) {
            throw new RuntimeException('Cannot acknowledge autocomplete hits.');
        }
    }

    /** @param array<string|int, string|int> $hits */
    private function record(array $hits): void
    {
        $counts = [];
        foreach ($hits as $query => $count) {
            $query = trim((string) $query);
            if ($query === '' || (int) $count <= 0) {
                continue;
            }

            DB::table('learned_autocomplete')->where('query', $query)->increment('hits', (int) $count);
            $normalized = FeedText::normalize($query);
            if ($normalized !== '') {
                $counts[$normalized] = ($counts[$normalized] ?? 0) + (int) $count;
            }
        }

        if ($counts === []) {
            return;
        }

        $entries = DB::table('autocomplete_entries')
            ->where('is_active', true)
            ->select(['id', 'title_en', 'title_ru', 'title_ka', 'title_el'])
            ->lazyById(500);

        foreach ($entries as $entry) {
            $titles = array_unique([$entry->title_en, $entry->title_ru, $entry->title_ka, $entry->title_el]);
            $labels = array_unique(array_map(FeedText::normalize(...), $titles));
            $increment = 0;
            foreach ($labels as $label) {
                $increment += $counts[$label] ?? 0;
            }

            if ($increment > 0) {
                DB::table('autocomplete_entries')->where('id', $entry->id)->increment('popularity_hits', $increment);
            }
        }
    }
}
