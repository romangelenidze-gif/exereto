<?php

namespace App\Console\Commands;

use App\Models\FeedProduct;
use Illuminate\Console\Command;
use Meilisearch\Client;

class ConfigureMeilisearchCommand extends Command
{
    protected $signature = 'feeds:configure-search';

    protected $description = 'Настройка атрибутов, фасетов, пагинации, сортировки и синонимов в Meilisearch';

    public function handle(): int
    {
        $host = (string) (config('scout.meilisearch.host') ?: config('scout.meilisearch.url'));
        $key = (string) config('scout.meilisearch.key');

        if ($host === '') {
            $this->error('MEILISEARCH_HOST не задан в конфигурации.');

            return self::FAILURE;
        }

        $client = new Client($host, $key ?: null);
        $indexName = (new FeedProduct)->searchableAs();
        $index = $client->index($indexName);

        $this->info("Настройка индекса «{$indexName}»...");

        $index->updateSettings([
            'distinctAttribute' => 'group_key',
            'pagination' => [
                'maxTotalHits' => 20000,
            ],
            'faceting' => [
                'maxValuesPerFacet' => 250,
                'sortFacetValuesBy' => [
                    '*' => 'count',
                ],
            ],
            'rankingRules' => [
                'words',
                'sort',
                'typo',
                'proximity',
                'attribute',
                'exactness',
                'catalog_score:desc',
            ],
            'typoTolerance' => [
                'enabled' => true,
                'minWordSizeForTypos' => [
                    'oneTypo' => 4,
                    'twoTypos' => 7,
                ],
            ],
            'searchableAttributes' => [
                'brand',
                'model_code',
                'title_ru',
                'title_ka',
                'title_en',
                'title_el',
                'sku',
                'category_keywords',
                'color_keywords',
                'gender_keywords',
                'search_text',
            ],
            'filterableAttributes' => [
                'id',
                'has_multiple_offers',
                'is_active',
                'in_stock',
                'feed',
                'brand',
                'gender',
                'category_top',
                'category_id',
                'category_slugs',
                'tile_slugs',
                'sub_keys',
                'colour_main',
                'sizes_list',
                'spec_tags',
                'price',
                'discount_percent',
                'priority_score',
            ],
            'sortableAttributes' => [
                'catalog_score',
                'priority_score',
                'price',
                'rating',
                'discount_percent',
                'id',
            ],
            'synonyms' => [
                'adidas' => ['адидас', 'ადიდასი', 'ადიდას'],
                'адидас' => ['adidas', 'ადიდასი'],
                'ადიდასი' => ['adidas', 'адидас'],
                'nike' => ['найк', 'найки', 'ნაიკი'],
                'найк' => ['nike', 'ნაიკი'],
                'ნაიკი' => ['nike', 'найк'],
                'кроссовки' => ['sneakers', 'shoes', 'running shoes', 'παπουτσια', 'ფეხსაცმელი', 'ბოტასები'],
                'sneakers' => ['кроссовки', 'shoes', 'παπουτσια', 'ფეხსაცმელი', 'ბოტასები'],
                'ფეხსაცმელი' => ['кроссовки', 'sneakers', 'shoes', 'παπουτσια', 'ბოტასები'],
                'ბოტასები' => ['кроссовки', 'sneakers', 'shoes', 'ფეხსაცმელი'],
                'куртка' => ['jacket', 'μπουφαν', 'ქურთუკი', 'ветровка', 'пуховик'],
                'jacket' => ['куртка', 'μπουφαν', 'ქურთუკი'],
                'ქურთუკი' => ['куртка', 'jacket', 'μπουφαν'],
                'худи' => ['hoodie', 'sweatshirt', 'φουτερ', 'ჰუდი', 'толстовка'],
                'hoodie' => ['худи', 'φουτερ', 'ჰუდი', 'толстовка'],
                'ჰუდი' => ['худи', 'hoodie', 'φουτερ'],
                'футболка' => ['t-shirt', 'tee', 'top', 'μπλουζα', 'მაისური'],
                'მაისური' => ['футболка', 't-shirt', 'μπλουζα'],
                'брюки' => ['pants', 'track pants', 'παντελονι', 'შარვალი', 'штаны'],
                'შარვალი' => ['брюки', 'pants', 'παντελονι'],
                'шорты' => ['shorts', 'σορτσ', 'შორტი'],
                'შორტი' => ['шорты', 'shorts', 'σορτσ'],
                'рюкзак' => ['backpack', 'σακιδιο', 'ზურგჩანთა'],
                'ზურგჩანთა' => ['рюкзак', 'backpack', 'σακιδιο'],
                'сандалии' => ['sandals', 'πεδιλα', 'σανδαλια', 'სანდლები', 'босоножки'],
                'სანდლები' => ['сандалии', 'sandals', 'πεδιλα'],
                'бутсы' => ['football boots', 'cleats', 'ποδοσφαιρικα', 'ბუცები'],
                'ბუცები' => ['бутсы', 'football boots', 'ποδοσφαιρικα'],
            ],
        ]);

        $this->info('Настройки индекса Meilisearch успешно применены!');

        return self::SUCCESS;
    }
}
