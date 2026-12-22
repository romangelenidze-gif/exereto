<?php

namespace App\Console\Commands;

use App\Services\TelegramDealSelection;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class PrepareTelegramDealsCommand extends Command
{
    protected $signature = 'deals:prepare';

    protected $description = 'Подготовить грузинские публикации после успешного импорта без отправки';

    public function handle(TelegramDealSelection $selection): int
    {
        $now = now('Asia/Tbilisi');
        $day = $now->toDateString();
        if ($day !== now('UTC')->toDateString() || ! Cache::has('catalog:post-import:'.$day)) {
            $this->warn('Нет подтверждения успешного синка за сегодня.');

            return self::SUCCESS;
        }
        $hours = array_values(array_filter(TelegramDealSelection::HOURS, fn (int $hour): bool => $hour > $now->hour));
        if ($hours === [] || DB::table('telegram_deal_posts')->where('day', $day)->exists()) {
            $this->info('План уже создан или время публикаций прошло.');

            return self::SUCCESS;
        }

        $blocked = ['sending', 'sent', 'unconfirmed'];
        $recent = DB::table('telegram_deal_posts')->where('day', '>=', $now->copy()->subDays(14)->toDateString())
            ->where(fn (Builder $query) => $query->whereIn('status', $blocked)->orWhereIn('facebook_status', $blocked))
            ->get(['price_key', 'product_id']);
        $keys = $recent->pluck('price_key')->flip();
        $ids = $recent->pluck('product_id')->flip();
        $brands = $stores = $categories = $posts = [];
        foreach ($selection->candidates()['cards'] as $card) {
            $brand = $card['brand'] ?: mb_strtolower($card['title']);
            if (! $card['store'] || isset($stores[$card['feed']]) || isset($brands[$brand])
                || isset($categories[$card['category']]) || isset($keys[$card['key']]) || isset($ids[$card['id']])) {
                continue;
            }
            $stores[$card['feed']] = $brands[$brand] = $categories[$card['category']] = true;
            $posts[] = [
                'day' => $day, 'hour' => $hours[count($posts)], 'price_key' => $card['key'],
                'product_id' => $card['id'], 'card' => json_encode($card, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'created_at' => now(), 'updated_at' => now(),
            ];
            if (count($posts) === count($hours)) {
                break;
            }
        }
        if ($posts !== []) {
            DB::table('telegram_deal_posts')->insert($posts);
        }
        $this->info('Подготовлено без отправки: '.count($posts));

        return self::SUCCESS;
    }
}
