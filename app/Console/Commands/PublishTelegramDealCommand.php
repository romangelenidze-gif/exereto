<?php

namespace App\Console\Commands;

use App\Models\FeedProduct;
use App\Services\TelegramDealPost;
use App\Services\TelegramDealSelection;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class PublishTelegramDealCommand extends Command
{
    protected $signature = 'deals:publish';

    protected $description = 'Отправить одну подготовленную скидку в назначенную минуту по Тбилиси';

    public function handle(TelegramDealPost $post): int
    {
        $now = now('Asia/Tbilisi');
        $day = $now->toDateString();
        if (config('services.telegram_deals.enabled') !== true || $now->minute !== 0
            || ! in_array($now->hour, TelegramDealSelection::HOURS, true)
            || ! Cache::has('catalog:post-import:'.$day)) {
            $this->info('Отправка отключена или условия публикации не выполнены.');

            return self::SUCCESS;
        }

        $slot = DB::table('telegram_deal_posts')->where('day', $day)->where('hour', $now->hour)->where('status', 'ready');
        $row = $slot->first();
        if (! $row) {
            return self::SUCCESS;
        }
        $card = json_decode($row->card, true, flags: JSON_THROW_ON_ERROR);
        $product = FeedProduct::query()->visible()->where('in_stock', true)->where('currency', 'EUR')
            ->where('feed', $card['feed'])->where('sku', $card['sku'])->where('price', $card['price'])
            ->where('image_url', $card['photo'])->find($row->product_id);
        if (! $product || $product->priceKey() !== $row->price_key
            || (float) ($product->offer_min_price ?: $product->price) !== (float) $card['price']) {
            $slot->update(['status' => 'skipped', 'updated_at' => now()]);

            return self::SUCCESS;
        }

        $caption = $post->caption($card, $card['title']);
        if ($slot->update(['status' => 'sending', 'updated_at' => now()]) !== 1) {
            return self::SUCCESS;
        }

        $sent = $post->sendToChannel($caption, $card['photo'], $card['url']);
        DB::table('telegram_deal_posts')->where('id', $row->id)
            ->update(['status' => $sent ? 'sent' : 'unconfirmed', 'updated_at' => now()]);

        return $sent ? self::SUCCESS : self::FAILURE;
    }
}
