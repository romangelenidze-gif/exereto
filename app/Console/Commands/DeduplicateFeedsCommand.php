<?php

namespace App\Console\Commands;

use App\Services\FeedCategoryTiles;
use App\Services\Feeds\FeedDeduplicator;
use App\Services\Feeds\OfferMeasureAudit;
use App\Services\Feeds\OfferSeparationPreview;
use Illuminate\Console\Command;

class DeduplicateFeedsCommand extends Command
{
    protected $signature = 'feeds:deduplicate
                            {--dry-run : Рассчитать изменения без записи, индексации и прогрева}
                            {--measures : Проверить фасовки сравниваемых предложений только в режиме --dry-run}
                            {--preview-separation : Оценить разделение групп с конфликтом фасовок в данных фидов}
                            {--defer-search=* : Фиды с финальной сверкой индекса в feeds:sync-all}
                            {--no-warm : Не прогревать кэш категорий}';

    protected $description = 'Каскадная дедупликация по EAN-13 и номерам наборов с синхронизацией Meilisearch';

    public function handle(FeedDeduplicator $deduplicator, FeedCategoryTiles $tiles): int
    {
        $preview = (bool) $this->option('dry-run');
        $separation = $this->option('preview-separation') ? new OfferSeparationPreview : null;
        if (($this->option('measures') || $separation !== null) && ! $preview) {
            $this->error('Для проверки фасовок добавьте --dry-run.');

            return self::INVALID;
        }
        if ($preview) {
            memory_reset_peak_usage();
        }
        $started = hrtime(true);
        $audit = ($this->option('measures') || $separation !== null) ? new OfferMeasureAudit($separation) : null;
        $stats = $deduplicator->run(dryRun: $preview, deferredFeeds: $this->option('defer-search'), audit: $audit);

        if ($preview) {
            if ($separation !== null) {
                $this->info('[DRY-RUN] После разделения конфликтующих групп');
                $this->line("  new_retired_keys={$stats['new_retired_keys']}");
                foreach ($separation->summary() as $name => $count) {
                    $this->line("  {$name}={$count}");
                }
            }
            $this->info("Preview: groups={$stats['offer_groups']} hidden={$stats['hidden']} restored={$stats['restored']} would_update={$stats['updated']}");
            $this->line(sprintf('Candidates=%d | Scan=%d ms | Total=%.2f s | PHP peak=%.1f MiB',
                $stats['candidates'], $stats['scan_ms'], (hrtime(true) - $started) / 1e9, memory_get_peak_usage() / 1048576));
            if ($audit !== null) {
                $this->line('Проверка фасовок до разделения');
                $summary = $audit->summary();
                foreach ($summary['counts'] + $summary['evidence'] as $name => $count) {
                    $this->line("  {$name}={$count}");
                }
                foreach ($summary['feeds'] as $feed => $count) {
                    $this->line("  {$feed} | conflicting_groups={$count}");
                }
                foreach ($summary['examples'] as $example) {
                    $this->line("  {$example}");
                }
            }

            return self::SUCCESS;
        }

        if ($stats['groups'] === []) {
            $this->warn('Каскадные группы в config/feed_rules.php не настроены.');

            return self::SUCCESS;
        }

        foreach ($stats['groups'] as $group => $order) {
            $this->info("Группа «{$group}»: ".implode(' -> ', $order));
        }
        $this->info("Восстановлено: {$stats['restored']} | Скрыто дублей: {$stats['hidden']}");

        if (! $this->option('no-warm')) {
            $tiles->warmAll();
            $this->info('Кэш витрины прогрет.');
        }

        return self::SUCCESS;
    }
}
