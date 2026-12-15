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
        'image_url', 'deep_link', 'merchant_url', 'delivery_cost', 'search_text', 'is_active', 'cascade_hidden',
        'last_seen_at', 'updated_at',
    ];

    public function __construct(
        protected FeedImportGatekeeper $gatekeeper,
        private readonly FeedSource $sourceLoader,
        private readonly FeedCsvReader $reader,
    ) {}

    /**
     * @return array{total:int, imported:int, skipped:int, deactivated:int, deactivation_skipped:bool}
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
        $stats = $this->sourceLoader->withFile($source, fn (string $path): array => $this->process(
            $feedKey, $cfg, $path, $startedAt, max(0, $limit), $forceDeactivate
        ));
        Cache::forget("home.category_chips.v2.{$feedKey}");
        Cache::forget('autocomplete.brands.all.v1');

        return $stats;
    }

    protected function process(string $feedKey, array $cfg, string $path, string $startedAt, int $limit = 0, bool $forceDeactivate = false): array
    {
        $network = strtolower((string) ($cfg['network'] ?? 'awin'));
        $activeBefore = DB::table('feed_products')->where('feed', $feedKey)->where('is_active', true)->count();

        $total = 0;
        $validRows = 0;
        $skipped = 0;
        $batch = [];
        $seenSkus = [];
        $mergedMeta = [];
        $dedupeKeyToSku = [];

        foreach ($this->reader->rows($path, $network) as $row) {
            $total++;
            $mapped = self::mapRow($row, $feedKey, $cfg, $startedAt, $this->gatekeeper);

            if ($mapped === null) {
                $skipped++;

                continue;
            }

            $validRows++;

            if ($network === 'linkwise' && ($cfg['merge_variants'] ?? true)) {
                $dedupeKey = self::buildLinkwiseDedupeKey($mapped);
                if ($dedupeKey !== null) {
                    if (isset($dedupeKeyToSku[$dedupeKey])) {
                        $mapped['sku'] = $dedupeKeyToSku[$dedupeKey];
                    } else {
                        $dedupeKeyToSku[$dedupeKey] = (string) $mapped['sku'];
                    }
                }

                $mapped = $this->mergeLinkwiseVariant($mapped, $mergedMeta, $feedKey);
            }

            $seenSkus[$mapped['sku']] = true;
            $batch[$mapped['sku']] = $mapped;

            if ($limit > 0 && count($seenSkus) >= $limit) {
                $this->flush($batch);
                $batch = [];
                break;
            }

            if (count($batch) >= self::BATCH) {
                $this->flush($batch);
                $batch = [];
            }
        }

        $this->flush($batch);
        $imported = count($seenSkus);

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
        }

        Log::info('Feed import finished', [
            'feed' => $feedKey, 'total' => $total, 'valid_rows' => $validRows, 'imported' => $imported, 'skipped' => $skipped, 'deactivated' => $deactivated,
        ]);

        return [
            'total' => $total,
            'imported' => $imported,
            'skipped' => $skipped,
            'deactivated' => $deactivated,
            'deactivation_skipped' => $deactivationSkipped,
        ];
    }

    /**
     * Схлопывает поразмерные строки одного цвета/модели Linkwise в единый массив sizes,
     * сохраняя минимальную цену в наличии и самый полный набор фото.
     *
     * @param  array<string, mixed>  $mapped
     * @param  array<string, array<string, mixed>>  $mergedMeta
     * @return array<string, mixed>
     */
    protected function mergeLinkwiseVariant(array $mapped, array &$mergedMeta, string $feedKey): array
    {
        $sku = (string) $mapped['sku'];
        $incomingSizes = $mapped['sizes'] !== null ? json_decode((string) $mapped['sizes'], true) : [];
        if (! is_array($incomingSizes)) {
            $incomingSizes = [];
        }

        $incomingImages = $mapped['image_urls'] !== null ? json_decode((string) $mapped['image_urls'], true) : [];
        $incomingImageCount = is_array($incomingImages) ? count($incomingImages) : 0;

        if (! isset($mergedMeta[$sku])) {
            $sizeMap = [];
            foreach ($incomingSizes as $entry) {
                $label = trim((string) ($entry['size'] ?? ''));
                if ($label !== '') {
                    $sizeMap[mb_strtolower($label)] = $entry;
                }
            }

            $mergedMeta[$sku] = [
                'sizes' => $sizeMap,
                'in_stock' => (int) $mapped['in_stock'],
                'price' => (float) $mapped['price'],
                'old_price' => $mapped['old_price'],
                'discount_percent' => (int) $mapped['discount_percent'],
                'deep_link' => $mapped['deep_link'],
                'merchant_url' => $mapped['merchant_url'],
                'gender' => $mapped['gender'],
                'model_code' => $mapped['model_code'],
                'ean' => $mapped['ean'],
                'image_url' => $mapped['image_url'],
                'image_urls' => $mapped['image_urls'],
                'image_count' => $incomingImageCount,
            ];

            return $mapped;
        }

        $meta = &$mergedMeta[$sku];

        foreach ($incomingSizes as $entry) {
            $label = trim((string) ($entry['size'] ?? ''));
            if ($label === '') {
                continue;
            }
            $k = mb_strtolower($label);
            if (! isset($meta['sizes'][$k]) || (empty($meta['sizes'][$k]['ean']) && ! empty($entry['ean']))) {
                $meta['sizes'][$k] = $entry;
            }
        }

        $incomingInStock = (int) $mapped['in_stock'];
        $incomingPrice = (float) $mapped['price'];

        if (
            ($incomingInStock === 1 && ($meta['in_stock'] === 0 || $incomingPrice < $meta['price']))
            || ($incomingInStock === 0 && $meta['in_stock'] === 0 && $incomingPrice < $meta['price'])
        ) {
            $meta['in_stock'] = $incomingInStock;
            $meta['price'] = $incomingPrice;
            $meta['old_price'] = $mapped['old_price'];
            $meta['discount_percent'] = (int) $mapped['discount_percent'];
            $meta['deep_link'] = $mapped['deep_link'];
            $meta['merchant_url'] = $mapped['merchant_url'];
        } elseif ($incomingInStock === 1) {
            $meta['in_stock'] = 1;
        }

        if ($meta['ean'] === null && $mapped['ean'] !== null) {
            $meta['ean'] = $mapped['ean'];
        }

        if ($incomingImageCount > $meta['image_count']) {
            $meta['image_url'] = $mapped['image_url'];
            $meta['image_urls'] = $mapped['image_urls'];
            $meta['image_count'] = $incomingImageCount;
        }

        $meta['gender'] = self::mergeGender($meta['gender'], $mapped['gender'] ?? null);
        if ($meta['model_code'] === null && ! empty($mapped['model_code'])) {
            $meta['model_code'] = $mapped['model_code'];
        }

        $sortedSizes = FeedRowNormalizer::sortSizes(array_values($meta['sizes']));

        $mapped['sizes'] = $sortedSizes === [] ? null : json_encode($sortedSizes, JSON_UNESCAPED_UNICODE);
        $mapped['in_stock'] = $meta['in_stock'];
        $mapped['price'] = $meta['price'];
        $mapped['old_price'] = $meta['old_price'];
        $mapped['discount_percent'] = $meta['discount_percent'];
        $mapped['deep_link'] = $meta['deep_link'];
        $mapped['merchant_url'] = $meta['merchant_url'];
        $mapped['gender'] = $meta['gender'];
        $mapped['model_code'] = $meta['model_code'];
        $mapped['ean'] = $meta['ean'];
        $mapped['image_url'] = $meta['image_url'];
        $mapped['image_urls'] = $meta['image_urls'];
        $mapped['priority_score'] = $this->gatekeeper->calculatePriority(
            $feedKey,
            $mapped['brand'] ?? null,
            (int) $mapped['discount_percent']
        );

        return $mapped;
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
        ?FeedImportGatekeeper $gatekeeper = null
    ): ?array {
        $gatekeeper ??= app(FeedImportGatekeeper::class);
        $network = strtolower((string) ($cfg['network'] ?? 'awin'));

        $mapped = $network === 'linkwise'
            ? LinkwiseRowMapper::map($r, $feedKey, $cfg, $seenAt)
            : AwinRowMapper::map($r, $feedKey, $cfg, $seenAt);

        if ($mapped === null) {
            return null;
        }

        if (! $gatekeeper->shouldImport($feedKey, $mapped)) {
            return null;
        }

        $mapped['priority_score'] = $gatekeeper->calculatePriority(
            $feedKey,
            $mapped['brand'] ?? null,
            (int) ($mapped['discount_percent'] ?? 0)
        );

        return $mapped;
    }

    /**
     * Universal per-feed visual dedupe key for Linkwise products.
     *
     * @param  array<string, mixed>  $mapped
     */
    public static function buildLinkwiseDedupeKey(array $mapped): ?string
    {
        $image = trim((string) ($mapped['image_url'] ?? ''));
        $name = mb_strtolower(trim((string) ($mapped['name'] ?? '')));
        if ($image === '' || $name === '') {
            return null;
        }

        $brand = mb_strtolower(trim((string) ($mapped['brand'] ?? '')));
        $colour = mb_strtolower(trim((string) ($mapped['colour'] ?? '')));
        $seed = $brand.'|'.$name.'|'.$colour.'|'.$image;

        if (($mapped['sizes'] ?? null) === null && ! empty($mapped['ean'])) {
            $seed .= '|ean:'.$mapped['ean'];
        }

        return md5($seed);
    }

    public static function mergeGender(?string $current, ?string $incoming): ?string
    {
        $a = $current !== null ? strtolower(trim($current)) : null;
        $b = $incoming !== null ? strtolower(trim($incoming)) : null;

        if ($a === null || $a === '') {
            return $b !== '' ? $b : null;
        }
        if ($b === null || $b === '' || $a === $b) {
            return $a;
        }

        $adult = ['men', 'women', 'unisex'];
        if (in_array($a, $adult, true) && in_array($b, $adult, true)) {
            return 'unisex';
        }

        return $a;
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
