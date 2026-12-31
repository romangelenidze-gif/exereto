<?php

namespace App\Console\Commands;

use App\Services\Feeds\TranslationPilotQuota;
use App\Services\LlmStatistics;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

#[Signature('translations:rotate {--run-free : Process one configured feed after a successful nightly sync}
    {--defer-publication : Publish automatic titles with the next daily sync}
    {--report : Show the last seven days of recorded rotation results without running a batch}')]
#[Description('Preview bounded translation batches for active feeds or process one feed in rotation')]
class RotateCatalogTranslations extends Command
{
    private const LAST = 'translations:rotation:last';

    public function handle(TranslationPilotQuota $quota): int
    {
        if ($this->option('report')) {
            if ($this->option('run-free')) {
                return self::INVALID;
            }
            $rows = LlmStatistics::titleBatches(7);
            $total = [];
            foreach (['runs', 'errors', 'attempts', 'dictionary', 'gemini', 'queued'] as $field) {
                $total[$field] = array_sum(array_column($rows, $field));
            }
            foreach ($rows + ['TOTAL' => $total] as $feed => $row) {
                $titles = $row['dictionary'] + $row['gemini'] + $row['queued'];
                $share = $titles ? round(100 * $row['queued'] / $titles, 1).'%' : '-';
                $this->line("Feed={$feed} Runs={$row['runs']} Errors={$row['errors']} Requests={$row['attempts']}"
                    ." Dictionary={$row['dictionary']} Gemini={$row['gemini']} Queued={$row['queued']} Review={$share}");
                foreach ($row['languages'] ?? [] as $locale => $counts) {
                    $this->line("  {$locale} Published={$counts['published']} Queued={$counts['queued']}");
                }
            }

            return self::SUCCESS;
        }
        $active = [];
        foreach (config('feeds.feeds', []) as $feed => $settings) {
            if (($settings['enabled'] ?? false) && ! empty($settings['url'])
                && config("feed_rules.stores.{$feed}.enabled", true)) {
                $active[] = $feed;
            }
        }
        $setting = config('services.gemini.title_feeds', '');
        $feeds = $setting === '*' ? $active : array_values(array_unique(array_filter(array_map('trim', explode(',', $setting)))));
        if (array_diff($feeds, $active)) {
            $this->error('Unknown or disabled feed in GEMINI_TITLE_FEEDS.');

            return self::INVALID;
        }
        $usage = $quota->usage();
        $this->info('Active='.count($active).' Rotation='.count($feeds).' Used='.($usage['used'] ?? '?').' Limit='.$usage['limit']);
        if (! $this->option('run-free')) {
            foreach ($feeds ?: $active as $feed) {
                $result = $this->call('translations:preview-gemini', ['feed' => $feed, '--window' => true]);
                if ($result !== self::SUCCESS) {
                    return $result;
                }
            }
            $this->info('Preview only. Requests=0');

            return self::SUCCESS;
        }
        if (! $feeds || ! Cache::has('catalog:post-import:'.now('UTC')->toDateString())) {
            $this->info('Rotation disabled or waiting for the nightly sync.');

            return self::SUCCESS;
        }
        $secondPass = (bool) config('services.gemini.georgian_titles');
        if ($usage['used'] === null || $usage['blocked_until'] !== null || $usage['limit'] - $usage['used'] < ($secondPass ? 3 : 1)) {
            $this->info('Waiting for quota or cooldown.');

            return self::SUCCESS;
        }

        $lock = Cache::lock('translations:rotation:running', 600);
        if (! $lock->get()) {
            return self::SUCCESS;
        }
        try {
            $last = array_search(Cache::get(self::LAST), $feeds, true);
            $feed = $feeds[$last === false ? 0 : ($last + 1) % count($feeds)];
            $this->info('Feed='.$feed);
            $status = $this->call('translations:preview-gemini', [
                'feed' => $feed, '--window' => true, '--run-free' => true,
                '--defer-publication' => $this->option('defer-publication'),
                '--process-next' => true, '--second-pass' => $secondPass,
            ]);
            Cache::forever(self::LAST, $feed);

            return $status;
        } finally {
            $lock->release();
        }
    }
}
