<?php

namespace App\Console\Commands;

use App\Services\ImageProxyService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class WarmImageCacheCommand extends Command
{
    protected $signature = 'img-cache:warm {--limit=400 : Сколько карточек прогреть} {--preset=card : Пресет (card|pdp)}';

    protected $description = 'Фоновый прогрев WebP-кэша Image Proxy для витрины и топовых товаров';

    public function handle(ImageProxyService $proxy): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $preset = (string) $this->option('preset');
        if (!isset(ImageProxyService::PRESETS[$preset])) {
            $this->error("Unknown preset: {$preset}");
            return self::FAILURE;
        }

        $urls = DB::table('feed_products')
            ->whereNotNull('image_url')
            ->where('image_url', '!=', '')
            ->orderByDesc('discount_percent')
            ->orderByDesc('id')
            ->limit($limit)
            ->pluck('image_url')
            ->unique()
            ->values();

        $warmed = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($urls as $sourceUrl) {
            $proxyUrl = ImageProxyService::url((string) $sourceUrl, $preset);
            if (!preg_match('#^/img-cache/(card|pdp)/([a-f0-9]{2})/([a-f0-9]{2})/([a-f0-9]{40})\.webp#', $proxyUrl, $m)) {
                $skipped++;
                continue;
            }

            $destPath = $proxy->cacheAbsolutePath($m[1], $m[2], $m[3], $m[4]);
            if (is_file($destPath) && filesize($destPath) > 0) {
                $skipped++;
                continue;
            }

            $webp = $proxy->fetchProcessAndCache((string) $sourceUrl, $preset, $destPath);
            if ($webp !== null) {
                $warmed++;
            } else {
                $failed++;
            }
        }

        $this->info("Image cache warm ({$preset}): warmed={$warmed}, skipped={$skipped}, failed={$failed}.");

        return self::SUCCESS;
    }
}