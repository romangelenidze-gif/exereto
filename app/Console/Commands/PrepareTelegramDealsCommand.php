<?php

namespace App\Console\Commands;

use App\Services\TelegramDealSelection;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class PrepareTelegramDealsCommand extends Command
{
    protected $signature = 'deals:prepare {--refresh : Пересобрать только будущие слоты, ожидающие отправки в оба канала}';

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
        $today = DB::table('telegram_deal_posts')->where('day', $day)->get();
        if ($hours === [] || (! $this->option('refresh') && $today->isNotEmpty())) {
            $this->info('План уже создан или время публикаций прошло.');

            return self::SUCCESS;
        }

        $blocked = ['sending', 'sent', 'unconfirmed'];
        $recent = DB::table('telegram_deal_posts')->where('day', '>=', $now->copy()->subDays(14)->toDateString())
            ->where(fn (Builder $query) => $query->whereIn('status', $blocked)->orWhereIn('facebook_status', $blocked))
            ->get(['price_key', 'product_id']);
        $keys = $recent->pluck('price_key')->flip();
        $ids = $recent->pluck('product_id')->flip();
        $planned = $posts = $replace = [];
        foreach ($today as $row) {
            if (in_array($row->hour, $hours, true) && $row->status === 'ready' && $row->facebook_status === 'ready') {
                $replace[] = $row->id;

                continue;
            }
            $hours = array_values(array_diff($hours, [$row->hour]));
            $planned[] = json_decode($row->card, true, flags: JSON_THROW_ON_ERROR);
            $keys->put($row->price_key, true);
            $ids->put($row->product_id, true);
        }
        $cards = array_values(array_filter($selection->candidates()['cards'],
            static fn (array $card): bool => ! isset($keys[$card['key']]) && ! isset($ids[$card['id']])));
        foreach ($selection->pick($cards, count($hours), $planned) as $card) {
            $posts[] = [
                'day' => $day, 'hour' => $hours[count($posts)], 'price_key' => $card['key'],
                'product_id' => $card['id'], 'card' => json_encode($card, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'created_at' => now(), 'updated_at' => now(),
            ];
        }
        DB::transaction(function () use ($replace, $posts, $day): void {
            $current = now('Asia/Tbilisi');
            if ($current->toDateString() !== $day || ($posts && $posts[0]['hour'] <= $current->hour)) {
                throw new \RuntimeException('Время публикации изменилось. Повторите подготовку.');
            }
            if ($replace && DB::table('telegram_deal_posts')->whereIn('id', $replace)->where('hour', '>', $current->hour)
                ->where('status', 'ready')->where('facebook_status', 'ready')->delete() !== count($replace)) {
                throw new \RuntimeException('План изменился. Повторите подготовку.');
            }
            if ($posts) {
                DB::table('telegram_deal_posts')->insert($posts);
            }
        });
        foreach ($posts as $row) {
            $card = json_decode($row['card'], true, flags: JSON_THROW_ON_ERROR);
            $this->info(sprintf('%02d:00 · %s · €%.2f · %s', $row['hour'], $card['gender'], $card['price'], $card['sku']));
        }
        $this->info('Подготовлено без отправки: '.count($posts));

        return self::SUCCESS;
    }
}
