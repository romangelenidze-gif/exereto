<?php

namespace App\Console\Commands;

use App\Models\FeedProduct;
use App\Services\Feeds\FeedVariantGrouper;
use Illuminate\Console\Command;

class GroupFeedVariantsCommand extends Command
{
    protected $signature = 'feeds:group-variants
                            {--inspect= : При --dry-run показать исходные названия и будущие группы по фрагменту названия, до 40 строк на фид}
                            {--feed= : Обработать только указанный фид}
                            {--dry-run : Показать статистику без изменений в БД}
                            {--sync-meili : Переиндексировать изменённые товары в Meilisearch}';

    protected $description = 'Глобальная группировка вариантов (память, связь, цвета, объёмы) и расчёт цен «от» по всем фидам';

    public function handle(FeedVariantGrouper $grouper): int
    {
        $started = microtime(true);
        $onlyFeed = $this->option('feed') ? (string) $this->option('feed') : null;
        $dryRun = (bool) $this->option('dry-run');

        if ($dryRun) {
            $baseline = memory_get_usage();
            memory_reset_peak_usage();
        }
        $inspect = trim((string) $this->option('inspect'));
        if ($inspect !== '' && ! $dryRun) {
            $this->error('--inspect requires --dry-run');

            return self::INVALID;
        }
        $stats = $grouper->process($onlyFeed, $dryRun, $inspect !== '' ? $inspect : null);
        foreach ($stats['inspection'] ?? [] as $row) {
            $this->line(json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        }

        $mode = $dryRun ? '[DRY-RUN] ' : '';
        $elapsed = round(microtime(true) - $started, 2);

        $this->info("{$mode}Группировка вариантов завершена за {$elapsed} сек:");
        $this->line(sprintf(
            '  Фидов: %d | Товаров: %d | Сгруппировано моделей: %d (%d товаров) | Цветов извлечено: %d | Конфигураций: %d | Диапазонов цен: %d | Обновлено строк: %d',
            $stats['feeds'],
            $stats['scanned'],
            $stats['grouped_models'],
            $stats['grouped_products'],
            $stats['colors_extracted'],
            $stats['variants_labeled'],
            $stats['price_ranges'],
            $stats['updated_rows'],
        ));

        if ($dryRun) {
            $this->line("Measures preserved={$stats['measures_preserved']}");
            $this->line("EAN measures preserved={$stats['ean_measures_preserved']}");
            foreach ($stats['change_fields'] as $field => $count) {
                $this->line("  {$field}={$count}");
            }
            $this->info(sprintf('PHP peak=%.1f MiB | growth=%.1f MiB | Search changes=%d',
                memory_get_peak_usage() / 1048576, (memory_get_peak_usage() - $baseline) / 1048576, count($stats['changed_ids'])));
        }

        if (! $dryRun && $this->option('sync-meili') && config('scout.driver') === 'meilisearch') {
            $changedIds = array_values(array_unique($stats['changed_ids']));
            if ($changedIds !== []) {
                $this->info('Синхронизация '.count($changedIds).' изменённых товаров с Meilisearch...');
                foreach (array_chunk($changedIds, max(1, (int) config('scout.chunk.searchable', 500))) as $idChunk) {
                    FeedProduct::query()
                        ->whereIn('id', $idChunk)
                        ->visible()
                        ->get()
                        ->searchable();
                }
            }
        }

        return self::SUCCESS;
    }
}
