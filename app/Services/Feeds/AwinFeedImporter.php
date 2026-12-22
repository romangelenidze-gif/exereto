<?php

namespace App\Services\Feeds;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AwinFeedImporter
{
    protected const BATCH = 500;

    protected const UPDATE_COLUMNS = [
        'image_urls', 'model_code', 'ean', 'brand', 'name', 'colour', 'category_path', 'category_top', 'gender', 'price',
        'old_price', 'discount_percent', 'currency', 'rating', 'in_stock', 'priority_score', 'sizes', 'specs',
        'image_url', 'deep_link', 'merchant_url', 'delivery_cost', 'search_text', 'is_active',
        'last_seen_at', 'updated_at',
    ];

    public function __construct(
        protected FeedImportGatekeeper $gatekeeper,
        private readonly FeedSource $sourceLoader,
        private readonly FeedCsvReader $reader,
    ) {}

    /**
     * @return array{total:int, imported:int, skipped:int, invalid_rows:int, filtered_rows:int, merged_rows:int, deactivated:int, deactivation_skipped:bool, timings:array<string,int>}
     */
    public function import(string $feedKey, ?string $source = null, int $limit = 0, bool $forceDeactivate = false): array
    {
        $cfg = config("feeds.feeds.{$feedKey}");

        if (! is_array($cfg)) {
            throw new \InvalidArgumentException("Неизвестный фид: {$feedKey}");
        }

        if (($cfg['enabled'] ?? true) === false) {
            throw new \RuntimeException("Фид «{$feedKey}» отключён в config/feeds.php (enabled = false).");
        }

        $source = $source ?: ($cfg['url'] ?? null);

        if (! $source) {
            $envPrefix = strtoupper((string) ($cfg['network'] ?? 'AWIN'));
            throw new \RuntimeException("Не задан URL фида: добавьте {$envPrefix}_".strtoupper($feedKey).'_FEED_URL в .env или передайте --source.');
        }

        $startedAt = now()->toDateTimeString();
        $start = hrtime(true);
        $stats = $this->sourceLoader->withFile($source, function (string $path) use ($source, $start, $feedKey, $cfg, $startedAt, $limit, $forceDeactivate): array {
            $downloadMs = $path === $source ? 0 : (int) round((hrtime(true) - $start) / 1e6);
            clearstatcache(true, $path);
            $bytes = (int) filesize($path);
            $result = $this->process($feedKey, $cfg, $path, $startedAt, max(0, $limit), $forceDeactivate);
            $result['timings'] += ['download_ms' => $downloadMs, 'source_bytes' => $bytes];

            return $result;
        });
        Cache::forget("home.category_chips.v2.{$feedKey}");
        Cache::forget('autocomplete.brands.all.v1');

        return $stats;
    }

    protected function process(string $feedKey, array $cfg, string $path, string $startedAt, int $limit = 0, bool $forceDeactivate = false): array
    {
        $network = strtolower((string) ($cfg['network'] ?? 'awin'));
        $timings = new FeedImportTimings;
        $activeBefore = DB::table('feed_products')->where('feed', $feedKey)->where('is_active', true)->count();
        $timings->finish('count');

        $total = 0;
        $validRows = 0;
        $invalidRows = 0;
        $filteredRows = 0;
        $batch = [];
        $seenSkus = [];
        $variants = $network === 'linkwise' && ($cfg['merge_variants'] ?? true)
            ? new LinkwiseVariantMerger($feedKey, $this->gatekeeper)
            : null;
        $buffer = $variants !== null && in_array($feedKey, ['modivo', 'epapoutsia'], true)
            ? new LinkwiseWriteBuffer
            : null;
        if ($variants !== null && $feedKey === 'notos' && $limit === 0) {
            $variants->prepareNotosSkus($this->reader->rows($path, $network), $cfg, $startedAt);
            $timings->finish('merge');
        }
        $imported = 0;

        foreach ($this->reader->rows($path, $network) as $row) {
            $timings->finish('csv');
            $total++;
            $mapped = self::mapRow($row, $feedKey, $cfg, $startedAt, $this->gatekeeper, $filteredByRules);
            $timings->finish('mapping');

            if ($mapped === null) {
                if ($filteredByRules) {
                    $filteredRows++;
                } else {
                    $invalidRows++;
                }

                continue;
            }

            $validRows++;

            if ($variants !== null) {
                $mapped = $variants->merge($mapped, LinkwiseRowMapper::rawSku($row));
                $imported = $variants->count();
            } else {
                $seenSkus[$mapped['sku']] = true;
                $imported = count($seenSkus);
            }
            $batch[$mapped['sku']] = $mapped;
            $timings->finish('merge');

            if ($limit > 0 && $imported >= $limit) {
                break;
            }

            if (count($batch) >= self::BATCH) {
                $this->writeBatch($batch, $buffer, $timings, false);
                $batch = [];
            }
        }

        $timings->finish('csv');
        $this->writeBatch($batch, $buffer, $timings, true);

        if ($imported === 0) {
            throw new \RuntimeException('В фиде не нашлось ни одного пригодного товара: база не изменена.');
        }

        $minRatio = (float) config('feeds.min_import_ratio', 0.5);
        // Compare unique SKUs on both sides. A single product can span many size rows.
        $deactivationSkipped = $limit > 0
            || (! $forceDeactivate && $activeBefore > 0 && $imported < $activeBefore * $minRatio);
        $deactivated = 0;

        if ($deactivationSkipped) {
            Log::warning('Feed import: деактивация пропущена (тестовый лимит или малый объём фида)', [
                'feed' => $feedKey, 'imported' => $imported, 'valid_rows' => $validRows, 'active_before' => $activeBefore, 'limit' => $limit,
            ]);
        } else {
            $deactivated = DB::table('feed_products')
                ->where('feed', $feedKey)
                ->where('is_active', true)
                ->where('last_seen_at', '<', $startedAt)
                ->update(['is_active' => false, 'updated_at' => $startedAt]);
            $timings->finish('deactivate');
        }

        $stats = [
            'total' => $total,
            'imported' => $imported,
            'skipped' => $invalidRows + $filteredRows,
            'invalid_rows' => $invalidRows,
            'filtered_rows' => $filteredRows,
            'merged_rows' => $validRows - $imported,
            'deactivated' => $deactivated,
            'deactivation_skipped' => $deactivationSkipped,
        ];
        Log::info('Feed import finished', ['feed' => $feedKey, 'valid_rows' => $validRows] + $stats);

        return $stats + ['timings' => $timings->summary()];
    }

    private function writeBatch(array $batch, ?LinkwiseWriteBuffer $buffer, FeedImportTimings $timings, bool $final): void
    {
        if ($buffer === null) {
            if ($batch !== []) {
                $timings->wroteBatch($this->flush($batch));
            }

            return;
        }

        $buffer->append($batch);
        $timings->finish('merge');
        if ($final || $buffer->full()) {
            foreach ($buffer->drain(self::BATCH) as $rows) {
                $timings->finish('merge');
                $timings->wroteBatch($this->flush($rows));
            }
        }
    }

    protected function flush(array $batch): int
    {
        if ($batch === []) {
            return 0;
        }

        $rows = array_values($batch);

        DB::table('feed_products')->upsert($rows, ['feed', 'sku'], self::UPDATE_COLUMNS);

        return count($rows);
    }

    public static function mapRow(
        array $r,
        string $feedKey,
        array $cfg,
        string $seenAt,
        ?FeedImportGatekeeper $gatekeeper = null,
        ?bool &$filteredByRules = null,
    ): ?array {
        $filteredByRules = false;
        $gatekeeper ??= app(FeedImportGatekeeper::class);
        $network = strtolower((string) ($cfg['network'] ?? 'awin'));

        $mapped = $network === 'linkwise'
            ? LinkwiseRowMapper::map($r, $feedKey, $cfg, $seenAt)
            : AwinRowMapper::map($r, $feedKey, $cfg, $seenAt);

        if ($mapped === null) {
            return null;
        }

        if (! $gatekeeper->shouldImport($feedKey, $mapped)) {
            $filteredByRules = true;

            return null;
        }

        $mapped['priority_score'] = $gatekeeper->calculatePriority(
            $feedKey,
            $mapped['brand'] ?? null,
            (int) ($mapped['discount_percent'] ?? 0)
        );

        return $mapped;
    }

    public static function buildLinkwiseDedupeKey(array $mapped): ?string
    {
        return LinkwiseVariantMerger::buildLinkwiseDedupeKey($mapped);
    }

    public static function mergeGender(?string $current, ?string $incoming): ?string
    {
        return LinkwiseVariantState::mergeGender($current, $incoming);
    }

    public static function parseStructuredColourField(string $raw): array
    {
        return LinkwiseRowMapper::parseStructuredColourField($raw);
    }

    public static function extractEan(?string ...$candidates): ?string
    {
        return FeedRowNormalizer::extractEan(...$candidates);
    }
}
