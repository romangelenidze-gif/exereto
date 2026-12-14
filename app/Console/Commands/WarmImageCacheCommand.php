<?php

namespace App\Console\Commands;

use App\Services\ImageProxyService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

class WarmImageCacheCommand extends Command
{
    protected $signature = 'img-cache:warm {--limit=400 : Сколько карточек прогреть} {--preset=card : Пресет (card|pdp)}';

    protected $description = 'Фоновый прогрев WebP-кэша Image Proxy для витрины и топовых товаров';

    public function handle(ImageProxyService $proxy): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $preset = (string) $this->option('preset');
        if (! isset(ImageProxyService::PRESETS[$preset])) {
            $this->error("Unknown preset: {$preset}");

            return self::FAILURE;
        }

        $urls = DB::table('feed_products')
            ->where('is_active', true)
            ->where('in_stock', true)
            ->where('cascade_hidden', false)
            ->whereNotNull('image_url')
            ->where('image_url', '!=', '')
            ->orderByDesc('discount_percent')
            ->orderByDesc('id')
            ->limit($limit)
            ->pluck('image_url')
            ->unique()
            ->values();

        $members = [];
        $ownHost = strtolower((string) parse_url(config('app.url'), PHP_URL_HOST));
        foreach ($urls as $url) {
            $url = trim($url);
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            if (! preg_match('#^https?://#i', $url) || $host === '' || $host === $ownHost || ImageProxyService::isDeniedHost($host)) {
                continue;
            }

            $path = $proxy->buildCachePath($preset, $url);
            if (! is_file($path) || filesize($path) === 0) {
                $members[] = $preset.'|'.$url;
            }
        }

        $queued = 0;
        if ($members !== []) {
            $redis = Redis::connection();
            $queue = config('image_proxy.queue_key', 'exereto:img_warm:queue');
            $capacity = max(500, (int) config('image_proxy.queue_max_size', 5000));
            $remaining = max(0, $capacity - (int) $redis->scard($queue));
            if ($remaining > 0) {
                $queued = (int) $redis->sadd($queue, ...array_slice($members, 0, $remaining));
            }
        }

        $this->info("Image cache warm ({$preset}): queued={$queued}, skipped=".($urls->count() - $queued).'.');

        return self::SUCCESS;
    }
}
