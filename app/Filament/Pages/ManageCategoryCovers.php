<?php

namespace App\Filament\Pages;

use App\Models\Category;
use App\Models\FeedProduct;
use App\Services\FeedCategoryTiles;
use App\Services\ImageProxyService;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Cache;
use UnitEnum;

class ManageCategoryCovers extends Page
{
    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-photo';
    protected static ?string $navigationLabel = 'Обложки категорий';
    protected static ?string $title = 'Обложки категорий каталога';
    protected static UnitEnum|string|null $navigationGroup = 'Настройки сайта';
    protected static ?int $navigationSort = 20;

    protected string $view = 'filament.pages.manage-category-covers';

    public string $scope = 'l1';
    public string $search = '';
    public ?int $selectedCategoryId = null;
    public string $candidateSearch = '';
    public string $manualUrl = '';

    /** @var array<int, array<string, mixed>> */
    public array $candidates = [];

    public function getCategoriesProperty(): array
    {
        $query = Category::query()
            ->where('is_active', true)
            ->orderBy('parent_id')
            ->orderBy('sort_order')
            ->orderBy('id');

        if ($this->scope === 'l1') {
            $query->whereNull('parent_id');
        } elseif ($this->scope === 'sub') {
            $query->whereNotNull('parent_id');
        } elseif ($this->scope === 'custom') {
            $query->whereNotNull('custom_image_url')->where('custom_image_url', '!=', '');
        }

        $q = trim($this->search);
        if ($q !== '') {
            $query->where(function ($sub) use ($q) {
                $sub->where('name_ru', 'like', "%{$q}%")
                    ->orWhere('name_en', 'like', "%{$q}%")
                    ->orWhere('slug', 'like', "%{$q}%");
            });
        }

        $parentNames = Category::query()->whereNull('parent_id')->pluck('name_ru', 'id')->all();

        return $query->limit(120)->get()->map(function (Category $cat) use ($parentNames): array {
            $rawImg = trim((string) ($cat->custom_image_url ?? ''));
            $preview = $rawImg !== '' && preg_match('#^https?://#i', $rawImg)
                ? ImageProxyService::url($rawImg, 'chip')
                : $rawImg;

            return [
                'id' => (int) $cat->id,
                'slug' => (string) $cat->slug,
                'name_ru' => (string) ($cat->name_ru ?: $cat->name_en),
                'name_en' => (string) $cat->name_en,
                'parent_label' => $cat->parent_id ? ($parentNames[$cat->parent_id] ?? null) : null,
                'custom_image_url' => $rawImg,
                'preview_url' => $preview,
            ];
        })->all();
    }

    public function getSelectedCategoryProperty(): ?Category
    {
        return $this->selectedCategoryId ? Category::find($this->selectedCategoryId) : null;
    }

    public function openPicker(int $categoryId): void
    {
        $cat = Category::find($categoryId);
        if (!$cat) {
            return;
        }

        $this->selectedCategoryId = $categoryId;
        $this->candidateSearch = '';
        $this->manualUrl = (string) ($cat->custom_image_url ?? '');
        $this->loadCandidates();
    }

    public function closePicker(): void
    {
        $this->selectedCategoryId = null;
        $this->candidates = [];
        $this->candidateSearch = '';
        $this->manualUrl = '';
    }

    public function updatedCandidateSearch(): void
    {
        $this->loadCandidates();
    }

    public function loadCandidates(): void
    {
        if (!$this->selectedCategoryId) {
            $this->candidates = [];
            return;
        }

        $descendantIds = $this->collectDescendantCategoryIds($this->selectedCategoryId);

        $query = FeedProduct::visible()
            ->where('in_stock', true)
            ->whereIn('category_id', $descendantIds)
            ->whereNotNull('image_url')
            ->where('image_url', '!=', '');

        $q = trim($this->candidateSearch);
        if ($q !== '') {
            $query->where(function ($sub) use ($q) {
                $sub->where('name', 'like', "%{$q}%")
                    ->orWhere('brand', 'like', "%{$q}%");
            });
        }

        $rows = $query
            ->orderByDesc('priority_score')
            ->limit(60)
            ->get(['id', 'brand', 'name', 'feed', 'image_url']);

        $seen = [];
        $list = [];
        foreach ($rows as $row) {
            $url = trim((string) $row->image_url);
            if ($url === '' || isset($seen[$url])) {
                continue;
            }
            $seen[$url] = true;
            $list[] = [
                'id' => (int) $row->id,
                'brand' => (string) ($row->brand ?? ''),
                'name' => (string) $row->name,
                'feed' => (string) $row->feed,
                'url' => $url,
                'preview' => ImageProxyService::url($url, 'chip'),
            ];
            if (count($list) >= 24) {
                break;
            }
        }

        $this->candidates = $list;
    }

    public function pickCover(string $imageUrl): void
    {
        $cat = $this->selectedCategory;
        if (!$cat) {
            return;
        }

        $clean = trim($imageUrl);
        $cat->update(['custom_image_url' => $clean !== '' ? $clean : null]);
        $this->manualUrl = $clean;

        if ($clean !== '' && preg_match('#^https?://#i', $clean)) {
            ImageProxyService::url($clean, 'chip');
        }

        $this->flushCategoryCaches();

        Notification::make()
            ->title("Обложка сохранена: {$cat->name_ru}")
            ->body('Кэш категорий обновлён. Новое фото появится на сайте в течение 1–2 минут (или сразу после сброса RAM-кэша Nginx).')
            ->success()
            ->send();
    }

    public function saveManualUrl(): void
    {
        $this->pickCover($this->manualUrl);
    }

    public function resetCover(int $categoryId): void
    {
        $cat = Category::find($categoryId);
        if (!$cat) {
            return;
        }

        $cat->update(['custom_image_url' => null]);
        if ($this->selectedCategoryId === $categoryId) {
            $this->manualUrl = '';
        }

        $this->flushCategoryCaches();

        Notification::make()
            ->title("Сброшено на автоподбор: {$cat->name_ru}")
            ->success()
            ->send();
    }

    /** @return int[] */
    private function collectDescendantCategoryIds(int $rootId): array
    {
        $all = Category::query()->where('is_active', true)->get(['id', 'parent_id']);
        $children = [];
        foreach ($all as $c) {
            if ($c->parent_id) {
                $children[(int) $c->parent_id][] = (int) $c->id;
            }
        }

        $ids = [];
        $stack = [$rootId];
        while ($stack !== []) {
            $curr = array_pop($stack);
            $ids[] = $curr;
            foreach ($children[$curr] ?? [] as $cid) {
                $stack[] = $cid;
            }
        }

        return $ids;
    }

    private function flushCategoryCaches(): void
    {
        Category::flushTreeCache();
        Cache::forget('catalog.categories_map.v1');

        try {
            $tiles = app(FeedCategoryTiles::class);
            $v = $tiles->catalogVersion();
            Cache::forget("home.category_tiles.v{$v}.all");
            Cache::forget("catalog.tree_by_gender.v{$v}");
            foreach (['en', 'ru', 'ka', 'el'] as $loc) {
                Cache::forget("home.hero_meta.v1.{$loc}");
            }
            // Инкрементируем версию каталога, чтобы все подкатегории подхватили новую обложку
            if (method_exists($tiles, 'bumpCatalogVersion')) {
                $tiles->bumpCatalogVersion();
            } else {
                Cache::forever('catalog:version', $v + 1);
            }
        } catch (\Throwable) {
        }
    }
}
