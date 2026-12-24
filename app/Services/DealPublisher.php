<?php

namespace App\Services;

use App\Models\FeedProduct;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class DealPublisher
{
    public function __construct(private TelegramDealPost $telegram, private TelegramDealSelection $selection) {}

    public function publish(TelegramDealPost|FacebookDealPost $post): bool
    {
        $facebook = $post instanceof FacebookDealPost;
        $column = $facebook ? 'facebook_status' : 'status';
        $setting = $facebook ? 'services.facebook_deals.enabled' : 'services.telegram_deals.enabled';
        $now = now('Asia/Tbilisi');
        $day = $now->toDateString();
        if (config($setting) !== true || $now->minute !== 0
            || ! in_array($now->hour, TelegramDealSelection::HOURS, true)
            || ! Cache::has('catalog:post-import:'.$day)) {

            return true;
        }

        $slot = DB::table('telegram_deal_posts')->where('day', $day)->where('hour', $now->hour)->where($column, 'ready');
        $row = $slot->first();
        if (! $row) {
            return true;
        }
        $card = json_decode($row->card, true, flags: JSON_THROW_ON_ERROR);
        $product = FeedProduct::query()->visible()->where('in_stock', true)->where('currency', 'EUR')
            ->where('feed', $card['feed'])->where('sku', $card['sku'])->where('price', $card['price'])
            ->where('image_url', $card['photo'])->find($row->product_id);
        if (! $product || (int) round($card['price'] * 100) > $this->selection->maxEuroCents() || $product->priceKey() !== $row->price_key
            || (float) ($product->offer_min_price ?: $product->price) !== (float) $card['price']) {
            $slot->update([$column => 'skipped', 'updated_at' => now()]);

            return true;
        }

        $caption = $this->telegram->caption($card, $card['title']);
        if ($slot->update([$column => 'sending', 'updated_at' => now()]) !== 1) {
            return true;
        }

        $sent = $post->sendToChannel($caption, $card['photo'], $card['url']);
        DB::table('telegram_deal_posts')->where('id', $row->id)
            ->update([$column => $sent ? 'sent' : 'unconfirmed', 'updated_at' => now()]);

        return $sent;
    }
}
