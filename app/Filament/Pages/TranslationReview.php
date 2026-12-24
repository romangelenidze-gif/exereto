<?php

namespace App\Filament\Pages;

use App\Models\FeedProduct;
use App\Services\Feeds\CatalogTermDictionary;
use App\Services\Feeds\CatalogTitleMemory;
use App\Services\Feeds\CatalogTitleTranslator;
use App\Services\Feeds\FeedEntityLocalizer;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use RuntimeException;

class TranslationReview extends Page
{
    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-language';

    protected static ?string $navigationLabel = 'Контроль переводов';

    protected static ?string $title = 'Контроль переводов';

    protected string $view = 'filament.pages.translation-review';

    public string $localeFilter = 'ka';

    public string $feedFilter = '';

    public string $draft = '';

    public string $merchant = '';

    public string $sku = '';

    #[Locked]
    public ?int $revision = null;

    private const REASONS = [
        'manual' => 'Добавлено вручную',
        'source_changed' => 'Изменился оригинал', 'greek' => 'Остался греческий текст',
        'mixed' => 'Смешение языков', 'codes' => 'Проверьте артикул', 'numbers' => 'Изменились числа',
        'brand' => 'Пропал бренд', 'model' => 'Изменилась модель', 'added_brand' => 'Добавлен бренд',
        'added_model' => 'Добавлена модель', 'ambiguous' => 'Неоднозначный перевод',
        'no_georgian' => 'Нет грузинского текста', 'suffix' => 'Проверьте окончание',
        'untranslated_term' => 'Остался непереведённый термин',
        'no_russian' => 'Нет русского текста',
        'wrong_script' => 'Посторонний алфавит',
        'invalid_title' => 'Проверьте длину и символы',
        'missing:short' => 'Проверьте признак «короткий»',
        'missing:long' => 'Проверьте признак «длинный»',
    ];

    public static function canAccess(): bool
    {
        return in_array(Filament::auth()->user()?->role, ['super_admin', 'manager'], true);
    }

    public function mount(): void
    {
        $this->advance();
    }

    public function updatedLocaleFilter(): void
    {
        $this->advance();
    }

    public function updatedFeedFilter(): void
    {
        $this->advance();
    }

    public function skip(): void
    {
        $this->advance($this->revision);
    }

    public function refreshQueue(): void
    {
        $this->advance();
    }

    public function addProduct(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->validate([
            'merchant' => ['required', 'string', 'max:64'],
            'sku' => ['required', 'string', 'max:64'],
            'localeFilter' => ['required', 'in:ka,ru,en'],
        ]);
        $product = FeedProduct::query()->where('feed', trim($this->merchant))->where('sku', trim($this->sku))->first();
        if (! $product) {
            $this->addError('sku', 'Товар с таким фидом и артикулом не найден.');

            return;
        }

        $title = app(FeedEntityLocalizer::class)->localizeProduct($product, $this->localeFilter)['title'];
        $id = app(CatalogTitleMemory::class)->propose($product, $this->localeFilter, $title, ['manual']);
        $this->feedFilter = '';
        $row = $this->queue()->where('id', $id)->first();
        if (! $row) {
            $this->addError('sku', 'Этот перевод уже подтверждён.');

            return;
        }
        $this->resetValidation();
        $this->revision = $id;
        $this->draft = $this->suggest($row);
    }

    private function queue(): Builder
    {
        abort_unless(static::canAccess(), 403);

        return DB::table('catalog_title_memories')
            ->whereNotNull('current_key')->where('status', 'review')
            ->where('locale', $this->localeFilter)
            ->when($this->feedFilter !== '', fn (Builder $query) => $query->where('feed', $this->feedFilter));
    }

    private function advance(?int $after = null): void
    {
        $this->resetValidation();
        $query = $this->queue()->orderBy('id');
        $row = $after ? (clone $query)->where('id', '>', $after)->first() : null;
        $row ??= $query->first();
        $this->revision = $row?->id;
        $this->draft = $row ? $this->suggest($row) : '';
    }

    private function suggest(object $row): string
    {
        $title = (string) $row->title;
        if (! in_array($row->locale, ['ka', 'ru'], true)) {
            return $title;
        }
        $product = FeedProduct::query()->where('feed', $row->feed)->where('sku', $row->sku)->first();

        return $product && $product->name === $row->source
            ? app(CatalogTermDictionary::class)->draft($product, $title, $row->locale)
            : $title;
    }

    /** @return array{0:object|null,1:FeedProduct|null} */
    private function current(): array
    {
        $row = $this->queue()->where('id', $this->revision)->first();
        $product = $row ? FeedProduct::query()->where('feed', $row->feed)->where('sku', $row->sku)->first() : null;

        return [$row, $product && $product->name === $row->source ? $product : null];
    }

    public function confirm(): void
    {
        [$row, $product] = $this->current();
        if (! $product) {
            $this->addError('draft', 'Запись изменилась. Обновите очередь.');

            return;
        }

        $this->draft = trim($this->draft);
        $this->validate(['draft' => ['required', 'string', 'max:1000', 'not_regex:/[<>\r\n]/u']], [
            'draft.required' => 'Введите перевод.',
            'draft.max' => 'Не более 1000 символов.',
            'draft.not_regex' => 'Введите название в одну строку без угловых скобок.',
        ]);

        try {
            app(CatalogTitleMemory::class)->confirm($product, $row->locale, $this->draft, (int) Filament::auth()->id(), $row->id);
        } catch (RuntimeException $error) {
            if ($error::class !== RuntimeException::class) {
                throw $error;
            }
            $this->addError('draft', 'Оригинал или перевод уже изменился. Обновите очередь.');

            return;
        }

        $this->advance($row->id);
        Notification::make()->title('Перевод сохранён в памяти')->success()->send();
    }

    public function retryTranslation(): void
    {
        [$row, $product] = $this->current();
        if (! $product || $row->locale !== 'ka') {
            $this->addError('draft', 'Повторный перевод доступен для актуального грузинского заголовка.');

            return;
        }

        $key = trim((string) config('services.gemini.api_key'));
        $lock = Cache::lock('translations:pilot:ka-v2', 180);
        if ($key === '' || ! $lock->get()) {
            $this->addError('draft', $key === '' ? 'Ключ Gemini не настроен.' : 'Уже идёт перевод. Попробуйте позже.');

            return;
        }

        try {
            $hint = app(CatalogTitleMemory::class)->hintFor($product);
            $result = app(CatalogTitleTranslator::class)->translateWithContext([[
                'id' => 1, 'source' => $row->source, 'candidate' => $row->title,
                ...($hint === null ? [] : ['georgian_term' => $hint]),
                'checks' => json_decode($row->reasons, true, flags: JSON_THROW_ON_ERROR),
                'context' => ['brand' => (string) $product->brand, 'model' => (string) $product->model_code,
                    'category' => (string) $product->category_path],
            ]], $key);
            $this->resetValidation();
            $this->draft = $result[1]['title'];
            Notification::make()->title('Новый черновик готов. Проверьте перед сохранением.')->send();
        } catch (RuntimeException|\JsonException $error) {
            $this->addError('draft', 'Gemini недоступен или достигнут лимит. Черновик сохранён в форме.');
        } finally {
            $lock->release();
        }
    }

    /** @return array<string,mixed> */
    protected function getViewData(): array
    {
        [$row, $product] = $this->current();
        $reasons = $row ? json_decode($row->reasons, true, flags: JSON_THROW_ON_ERROR) : [];

        return [
            'feeds' => DB::table('catalog_title_memories')->whereNotNull('current_key')->where('status', 'review')
                ->distinct()->orderBy('feed')->pluck('feed'),
            'row' => $row, 'product' => $product, 'remaining' => $this->queue()->count(),
            'reasons' => array_map(static fn (string $code): string => match (true) {
                str_starts_with($code, 'possible_model:') => 'Возможное название модели · '.substr($code, 15),
                str_starts_with($code, 'term:') => 'Проверьте термин · '.substr($code, 5),
                default => self::REASONS[$code] ?? $code,
            }, $reasons),
        ];
    }
}
