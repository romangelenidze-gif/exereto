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
use Livewire\WithFileUploads;
use Meilisearch\Client;
use UnitEnum;

class ManageCategoryCovers extends Page
{
    use WithFileUploads;

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-photo';
    protected static ?string $navigationLabel = 'Обложки категорий';
    protected static ?string $title = 'Обложки категорий каталога';
    protected static UnitEnum|string|null $navigationGroup = 'Настройки сайта';
    protected static ?int $navigationSort = 20;

    protected string $view = 'filament.pages.manage-category-covers';

    public string $filterMode = 'all'; // all | auto | custom | missing
    public string $activeRootSlug = ''; // по умолчанию первый L1, '' = все L1
    public string $search = '';
    public bool $showEmpty = false;

    /** @var array<int, bool> */
    public array $expandedL2 = [];

    public ?int $selectedCategoryId = null;
    public string $selectedBreadcrumb = '';
    public string $selectedLivePreview = '';
    public string $candidateSearch = '';
    public int $candidateLimit = 24;
    public string $manualUrl = '';
    public $coverUpload = null;

    /** @var array<int, array<string, mixed>> */
    public array $candidates = [];

    public function mount(): void
    {
        if ($this->activeRootSlug === '') {
            $first = Category::query()
                ->where('is_active', true)
                ->whereNull('parent_id')
                ->orderBy('sort_order')
                ->orderBy('id')
                ->value('slug');
            $this->activeRootSlug = (string) ($first ?? '');
        }
    }

    /**
     * Строит живую иерархию L1 -> L2 (-> L3 при раскрытии) с реальными картинками сайта.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getHierarchyProperty(): array
    {
        $tiles = app(FeedCategoryTiles::class);

        $allCats = Category::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'parent_id', 'slug', 'name_ru', 'name_en', 'custom_image_url', 'sort_order']);

        $byParent = [];
        foreach ($allCats as $cat) {
            $pid = (int) ($cat->parent_id ?? 0);
            $byParent[$pid][] = $cat;
        }

        $liveL1 = [];
        try {
            foreach ($tiles->get() as $t) {
                $s = (string) ($t['slug'] ?? '');
                if ($s !== '') {
                    $liveL1[$s] = [
                        'image' => (string) ($t['image'] ?? ''),
                        'count' => (int) ($t['count'] ?? 0),
                    ];
                }
            }
        } catch (\Throwable) {
        }

        $q = mb_strtolower(trim($this->search));
        // При поиске ищем сразу по всем разделам
        $effectiveRoot = $q !== '' ? '' : $this->activeRootSlug;

        $roots = $byParent[0] ?? [];
        $sections = [];

        foreach ($roots as $root) {
            $rSlug = (string) $root->slug;
            if ($effectiveRoot !== '' && $effectiveRoot !== $rSlug) {
                continue;
            }

            $rInfo = $liveL1[$rSlug] ?? ['image' => '', 'count' => 0];
            $rCustom = trim((string) ($root->custom_image_url ?? ''));
            $rRawImg = $rCustom !== '' ? $rCustom : trim((string) ($rInfo['image'] ?? ''));

            $liveL2 = $this->fetchLiveSubImages($tiles, $rSlug);

            $l2Items = [];
            foreach ($byParent[(int) $root->id] ?? [] as $l2) {
                $l2Slug = (string) $l2->slug;
                $l2Info = $liveL2[$l2Slug] ?? ['image' => '', 'count' => 0];
                $l2Custom = trim((string) ($l2->custom_image_url ?? ''));
                $l2RawImg = $l2Custom !== '' ? $l2Custom : trim((string) ($l2Info['image'] ?? ''));
                $l2Count = (int) ($l2Info['count'] ?? 0);

                $l3Models = $byParent[(int) $l2->id] ?? [];
                $l3CountTotal = count($l3Models);
                $isExpanded = !empty($this->expandedL2[(int) $l2->id]);

                $l3Items = [];
                if ($isExpanded && $l3Models !== []) {
                    $liveL3 = $this->fetchLiveSubImages($tiles, $l2Slug);
                    foreach ($l3Models as $l3) {
                        $l3Slug = (string) $l3->slug;
                        $l3Info = $liveL3[$l3Slug] ?? ['image' => '', 'count' => 0];
                        $l3Custom = trim((string) ($l3->custom_image_url ?? ''));
                        $l3RawImg = $l3Custom !== '' ? $l3Custom : trim((string) ($l3Info['image'] ?? ''));
                        $l3Cnt = (int) ($l3Info['count'] ?? 0);

                        if (!$this->showEmpty && $l3Cnt === 0 && $l3Custom === '' && $liveL3 !== []) {
                            continue;
                        }
                        if (!$this->matchesFilterMode($l3Custom, $l3RawImg)) {
                            continue;
                        }
                        if ($q !== '' && !$this->matchesSearch($l3, $q)) {
                            continue;
                        }

                        $l3Items[] = [
                            'id' => (int) $l3->id,
                            'slug' => $l3Slug,
                            'name' => (string) ($l3->name_ru ?: $l3->name_en),
                            'count' => $l3Cnt,
                            'is_custom' => $l3Custom !== '',
                            'preview' => $this->toChipPreview($l3RawImg),
                            'breadcrumb' => ($root->name_ru ?: $root->name_en) . ' → ' . ($l2->name_ru ?: $l2->name_en) . ' → ' . ($l3->name_ru ?: $l3->name_en),
                        ];
                    }
                }

                if (!$this->showEmpty && $l2Count === 0 && $l2Custom === '' && $liveL2 !== [] && $l3Items === []) {
                    continue;
                }

                $selfMatchFilter = $this->matchesFilterMode($l2Custom, $l2RawImg);
                $selfMatchSearch = $q === '' || $this->matchesSearch($l2, $q) || $this->matchesSearch($root, $q);

                if (!$selfMatchFilter && $l3Items === []) {
                    continue;
                }
                if (!$selfMatchSearch && $l3Items === []) {
                    continue;
                }

                $l2Items[] = [
                    'id' => (int) $l2->id,
                    'slug' => $l2Slug,
                    'name' => (string) ($l2->name_ru ?: $l2->name_en),
                    'count' => $l2Count,
                    'is_custom' => $l2Custom !== '',
                    'preview' => $this->toChipPreview($l2RawImg),
                    'l3_total' => $l3CountTotal,
                    'expanded' => $isExpanded,
                    'l3_items' => $l3Items,
                    'breadcrumb' => ($root->name_ru ?: $root->name_en) . ' → ' . ($l2->name_ru ?: $l2->name_en),
                ];
            }

            $rootMatches = $this->matchesFilterMode($rCustom, $rRawImg) && ($q === '' || $this->matchesSearch($root, $q));
            if (!$rootMatches && $l2Items === []) {
                continue;
            }

            $sections[] = [
                'id' => (int) $root->id,
                'slug' => $rSlug,
                'name' => (string) ($root->name_ru ?: $root->name_en),
                'count' => (int) ($rInfo['count'] ?? 0),
                'is_custom' => $rCustom !== '',
                'preview' => $this->toChipPreview($rRawImg),
                'children' => $l2Items,
            ];
        }

        return $sections;
    }

    /**
     * @return array<int, array{slug: string, name: string}>
     */
    public function getRootNavProperty(): array
    {
        return Category::query()
            ->where('is_active', true)
            ->whereNull('parent_id')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['slug', 'name_ru', 'name_en'])
            ->map(fn (Category $c): array => [
                'slug' => (string) $c->slug,
                'name' => (string) ($c->name_ru ?: $c->name_en),
            ])
            ->all();
    }

    public function getSelectedCategoryProperty(): ?Category
    {
        return $this->selectedCategoryId ? Category::find($this->selectedCategoryId) : null;
    }

    public function toggleL2(int $l2Id): void
    {
        if (!empty($this->expandedL2[$l2Id])) {
            unset($this->expandedL2[$l2Id]);
        } else {
            $this->expandedL2[$l2Id] = true;
        }
    }

    public function openPicker(int $categoryId, string $breadcrumb = '', string $currentPreview = ''): void
    {
        $cat = Category::find($categoryId);
        if (!$cat) {
            return;
        }

        $this->selectedCategoryId = $categoryId;
        $this->selectedBreadcrumb = $breadcrumb !== '' ? $breadcrumb : (string) ($cat->name_ru ?: $cat->name_en);
        $this->selectedLivePreview = $currentPreview;
        $this->candidateSearch = '';
        $this->candidateLimit = 24;
        $this->manualUrl = (string) ($cat->custom_image_url ?? '');
        $this->coverUpload = null;
        $this->resetValidation();
        $this->loadCandidates();
    }

    public function closePicker(): void
    {
        $this->selectedCategoryId = null;
        $this->selectedBreadcrumb = '';
        $this->selectedLivePreview = '';
        $this->candidates = [];
        $this->candidateSearch = '';
        $this->candidateLimit = 24;
        $this->manualUrl = '';
        $this->coverUpload = null;
        $this->resetValidation();
        unset($this->selectedCategory);
    }

    public function updatedCandidateSearch(): void
    {
        $this->candidateLimit = 24;
        $this->loadCandidates();
    }

    public function loadMoreCandidates(): void
    {
        $this->candidateLimit = min(96, $this->candidateLimit + 24);
        $this->loadCandidates();
    }

    public function loadCandidates(): void
    {
        $cat = $this->selectedCategoryId ? Category::find($this->selectedCategoryId) : null;
        if (!$cat) {
            $this->candidates = [];
            return;
        }

        // 1. Быстрый путь через Meilisearch (5-15 мс, 0 нагрузки на MariaDB)
        $meiliHits = $this->searchCandidatesViaMeilisearch((string) $cat->slug, trim($this->candidateSearch), $this->candidateLimit * 2);
        if ($meiliHits !== null) {
            $this->candidates = $this->formatCandidates($meiliHits, $this->candidateLimit);
            return;
        }

        // 2. Резервный путь в БД (БЕЗ ORDER BY priority_score по 922k строк)
        $descendantIds = $this->collectDescendantCategoryIds((int) $cat->id);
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
            ->limit($this->candidateLimit * 2)
            ->get(['id', 'brand', 'name', 'feed', 'image_url'])
            ->map(fn ($r) => $r->toArray())
            ->all();

        $this->candidates = $this->formatCandidates($rows, $this->candidateLimit);
    }

    public function pickCover(string $imageUrl): void
    {
        $cat = $this->selectedCategoryId ? Category::find($this->selectedCategoryId) : null;
        if (!$cat) {
            return;
        }

        $clean = trim($imageUrl);
        $oldUrl = (string) ($cat->custom_image_url ?? '');
        $cat->update(['custom_image_url' => $clean !== '' ? $clean : null]);
        if ($oldUrl !== '' && $oldUrl !== $clean) {
            $this->deleteLocalCustomCover($oldUrl);
        }

        if ($clean !== '' && preg_match('#^https?://#i', $clean)) {
            ImageProxyService::url($clean, 'chip');
        }

        $this->flushCategoryCaches();
        $this->closePicker();

        Notification::make()
            ->title('Обложка сохранена: ' . ($cat->name_ru ?: $cat->name_en))
            ->success()
            ->send();
    }

    public function saveManualUrl(): void
    {
        $this->pickCover($this->manualUrl);
    }

    public function uploadCover(): void
    {
        $cat = $this->selectedCategoryId ? Category::find($this->selectedCategoryId) : null;
        if (!$cat) {
            return;
        }

        $this->validate([
            'coverUpload' => ['required', 'file', 'mimes:webp', 'max:2048'],
        ], [
            'coverUpload.required' => 'Выберите .webp файл.',
            'coverUpload.mimes' => 'Допускается только формат .webp.',
            'coverUpload.max' => 'Максимальный размер файла — 2 МБ.',
        ]);

        $dir = public_path('images/categories/custom');
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $safeSlug = preg_replace('/[^a-z0-9_-]+/i', '-', (string) $cat->slug) ?: 'cat-' . $cat->id;
        $filename = strtolower($safeSlug) . '-' . time() . '.webp';
        $dest = $dir . DIRECTORY_SEPARATOR . $filename;

        file_put_contents($dest, file_get_contents($this->coverUpload->getRealPath()));
        $this->coverUpload = null;

        $this->pickCover('/images/categories/custom/' . $filename);
    }

    private function deleteLocalCustomCover(?string $url): void
    {
        $clean = trim((string) $url);
        if (!str_starts_with($clean, '/images/categories/custom/')) {
            return;
        }
        $path = public_path(ltrim($clean, '/'));
        if (is_file($path)) {
            @unlink($path);
        }
    }

    public function resetCover(int $categoryId): void
    {
        $cat = Category::find($categoryId);
        if (!$cat) {
            return;
        }

        $oldUrl = (string) ($cat->custom_image_url ?? '');
        $cat->update(['custom_image_url' => null]);
        $this->deleteLocalCustomCover($oldUrl);
        if ($this->selectedCategoryId === $categoryId) {
            $this->closePicker();
        }

        $this->flushCategoryCaches();

        Notification::make()
            ->title('Сброшено в автоподбор: ' . ($cat->name_ru ?: $cat->name_en))
            ->success()
            ->send();
    }

    /**
     * @return array<int, array<string, mixed>>|null
     */
    private function searchCandidatesViaMeilisearch(string $slug, string $q, int $limit): ?array
    {
        $host = trim((string) config('scout.meilisearch.host', ''));
        if ($host === '' || !class_exists(Client::class)) {
            return null;
        }

        try {
            $key = trim((string) config('scout.meilisearch.key', ''));
            $client = new Client($host, $key !== '' ? $key : null);
            $index = $client->index((new FeedProduct())->searchableAs());
            $slugQuoted = '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $slug) . '"';

            $res = $index->search($q, [
                'filter' => "is_active = true AND in_stock = true AND category_slugs = {$slugQuoted}",
                'sort' => ['priority_score:desc'],
                'limit' => $limit,
                'attributesToRetrieve' => ['id', 'brand', 'name', 'feed', 'image_url'],
            ]);

            $hits = is_object($res) ? $res->getHits() : ($res['hits'] ?? []);

            return is_array($hits) ? $hits : [];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function formatCandidates(array $rows, int $limit): array
    {
        $seen = [];
        $list = [];
        foreach ($rows as $row) {
            $url = trim((string) ($row['image_url'] ?? ''));
            if ($url === '' || isset($seen[$url])) {
                continue;
            }
            $seen[$url] = true;
            $list[] = [
                'id' => (int) ($row['id'] ?? 0),
                'brand' => (string) ($row['brand'] ?? ''),
                'name' => (string) ($row['name'] ?? ''),
                'feed' => (string) ($row['feed'] ?? ''),
                'url' => $url,
                'preview' => $this->toChipPreview($url),
            ];
            if (count($list) >= $limit) {
                break;
            }
        }

        return $list;
    }

    /**
     * @return array<string, array{image: string, count: int}>
     */
    private function fetchLiveSubImages(FeedCategoryTiles $tiles, string $parentSlug): array
    {
        $map = [];
        try {
            $tile = $tiles->tile($parentSlug);
            if (!$tile) {
                return [];
            }
            $subs = $tiles->buildSubcategories($tile);
            foreach ($subs as $sub) {
                $slug = (string) ($sub['slug'] ?? '');
                if ($slug === '' && !empty($sub['url'])) {
                    $path = (string) parse_url((string) $sub['url'], PHP_URL_PATH);
                    $slug = trim((string) basename($path));
                }
                if ($slug !== '') {
                    $map[$slug] = [
                        'image' => (string) ($sub['image'] ?? ''),
                        'count' => (int) ($sub['count'] ?? 0),
                    ];
                }
            }
        } catch (\Throwable) {
        }

        return $map;
    }

    private function toChipPreview(string $rawUrl): string
    {
        $clean = trim($rawUrl);
        if ($clean === '') {
            return '';
        }

        return preg_match('#^https?://#i', $clean)
            ? ImageProxyService::url($clean, 'chip')
            : $clean;
    }

    private function matchesFilterMode(string $custom, string $rawImg): bool
    {
        return match ($this->filterMode) {
            'custom' => $custom !== '',
            'auto' => $custom === '',
            'missing' => $rawImg === '',
            default => true,
        };
    }

    private function matchesSearch(Category $cat, string $q): bool
    {
        $haystack = mb_strtolower(
            ($cat->name_ru ?? '') . ' ' . ($cat->name_en ?? '') . ' ' . ($cat->slug ?? '')
        );

        return str_contains($haystack, $q);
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
    }
}
