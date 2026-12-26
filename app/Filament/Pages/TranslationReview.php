<?php

namespace App\Filament\Pages;

use App\Models\FeedProduct;
use App\Services\Feeds\CatalogTermDictionary;
use App\Services\Feeds\CatalogTitleApprovals;
use App\Services\Feeds\CatalogTitleHints;
use App\Services\Feeds\CatalogTitleInputs;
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

    public bool $english = false;

    public string $feedFilter = '';

    /** @var array<string,string> */
    public array $drafts = [];

    /** @var array<string,string> */
    #[Locked]
    public array $initial = [];

    /** @var array<string,string> */
    #[Locked]
    public array $suggestions = [];

    /** @var array<string,int|null> */
    #[Locked]
    public array $versions = [];

    public string $merchant = '';

    public string $sku = '';

    #[Locked]
    public ?int $revision = null;

    private const REASONS = [
        'manual' => 'Добавлено вручную',
        'source_changed' => 'Изменился оригинал', 'greek' => 'Остался греческий текст',
        'mixed' => 'Смешение языков', 'codes' => 'Проверьте артикул', 'numbers' => 'Изменились числа',
        'brand' => 'Пропал бренд', 'model' => 'Изменилась модель', 'added_brand' => 'Добавлен бренд',
        'protected_name' => 'Проверьте название модели по справочнику',
        'child_gender' => 'Проверьте, указан ли пол ребёнка в оригинале',
        'added_model' => 'Добавлена модель', 'ambiguous' => 'Неоднозначный перевод',
        'no_georgian' => 'Нет грузинского текста', 'suffix' => 'Проверьте окончание',
        'untranslated_term' => 'Остался непереведённый термин',
        'no_russian' => 'Нет русского текста',
        'wrong_script' => 'Посторонний алфавит',
        'units' => 'Проверьте вес или объём',
        'added_latin' => 'В переводе появились новые слова латиницей',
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

    public function updatedEnglish(): void
    {
        $this->advance();
    }

    public function updatedFeedFilter(): void
    {
        $this->advance();
    }

    public function skip(): void
    {
        [$row] = $this->current();
        $cursor = $row ? $this->queue()->where('feed', $row->feed)->where('sku', $row->sku)->min('id') : null;
        $this->advance($cursor ?? $this->revision);
    }

    public function refreshQueue(): void
    {
        $this->advance();
    }

    public function addProduct(?string $language = null): void
    {
        abort_unless(static::canAccess(), 403);
        $this->validate([
            'merchant' => ['required', 'string', 'max:64'],
            'sku' => ['required', 'string', 'max:64'],
        ]);
        $product = FeedProduct::query()->where('feed', trim($this->merchant))->where('sku', trim($this->sku))->first();
        if (! $product) {
            $this->addError('sku', 'Товар с таким фидом и артикулом не найден.');

            return;
        }

        $locale = $language ?? $this->locales()[0];
        abort_unless(in_array($locale, $this->locales(), true), 403);
        $title = app(FeedEntityLocalizer::class)->localizeProduct($product, $locale)['title'];
        $id = app(CatalogTitleMemory::class)->propose($product, $locale, $title, ['manual']);
        $this->feedFilter = '';
        $row = $this->queue()->where('id', $id)->first();
        if (! $row) {
            $this->addError('sku', 'Этот перевод уже подтверждён.');

            return;
        }
        $this->resetValidation();
        $this->openProduct($row->id);
    }

    private function queue(): Builder
    {
        abort_unless(static::canAccess(), 403);

        return DB::table('catalog_title_memories')
            ->whereNotNull('current_key')->where('status', 'review')
            ->whereIn('locale', $this->locales())
            ->when($this->feedFilter !== '', fn (Builder $query) => $query->where('feed', $this->feedFilter));
    }

    /** @return list<string> */
    private function locales(): array
    {
        return $this->english ? ['en'] : CatalogTitleMemory::translationLocales();
    }

    private function advance(?int $after = null): void
    {
        $this->resetValidation();
        $query = $this->queue()->selectRaw('MIN(id) AS first_id')->groupBy('feed', 'sku')->orderBy('first_id');
        $next = $after ? (clone $query)->havingRaw('MIN(id) > ?', [$after])->first() : null;
        $this->openProduct(($next ?? $query->first())?->first_id);
    }

    private function openProduct(?int $revision): void
    {
        $this->revision = $revision;
        $this->versions = $this->drafts = $this->initial = $this->suggestions = [];
        [, $product, $translations] = $this->current();
        if (! $product) {
            return;
        }
        $hints = $this->english ? [] : app(CatalogTitleHints::class)->forProduct($product);
        foreach ($this->locales() as $locale) {
            $entry = $translations[$locale] ?? null;
            $this->versions[$locale] = $entry?->id;
            $title = $entry?->source === $product->name
                ? $entry->title
                : app(FeedEntityLocalizer::class)->localizeProduct($product, $locale)['title'];
            if ($locale !== 'en' && (! $entry || $entry->status === 'review')) {
                if (! $entry || config('services.gemini.georgian_titles')) {
                    $title = app(CatalogTermDictionary::class)->draft($product, $title, $locale);
                }
                if (isset($hints[$locale])) {
                    $this->suggestions[$locale] = trim($product->brand).' '.$hints[$locale];
                }
            }
            $this->initial[$locale] = $this->drafts[$locale] = $title;
        }
    }

    /** @return array{0:object|null,1:FeedProduct|null,2:array<string,object>} */
    private function current(): array
    {
        abort_unless(static::canAccess(), 403);
        $row = $this->revision ? DB::table('catalog_title_memories')->find($this->revision) : null;
        if (! $row || ! in_array($row->locale, $this->locales(), true)) {
            return [null, null, []];
        }
        $product = FeedProduct::query()->where('feed', $row->feed)->where('sku', $row->sku)->first();
        $translations = DB::table('catalog_title_memories')->where('feed', $row->feed)->where('sku', $row->sku)
            ->whereNotNull('current_key')->whereIn('locale', $this->locales())->get()->keyBy('locale')->all();

        return [$row, $product && $product->name === $row->source ? $product : null, $translations];
    }

    public function confirm(string $locale): void
    {
        abort_unless(in_array($locale, $this->locales(), true), 403);
        [$row, $product, $translations] = $this->current();
        $field = 'drafts.'.$locale;
        $entry = $translations[$locale] ?? null;
        if (! $product || ! array_key_exists($locale, $this->versions)
            || $entry?->id !== $this->versions[$locale] || ($entry && $entry->source !== $product->name)) {
            $this->addError($field, 'Запись изменилась. Обновите очередь.');

            return;
        }
        $this->validate([$field => ['required', 'string', 'max:1000', 'not_regex:/[<>\r\n]/u']], [
            $field.'.required' => 'Введите перевод.',
            $field.'.max' => 'Не более 1000 символов.',
            $field.'.not_regex' => 'Введите название в одну строку без угловых скобок.',
        ]);

        try {
            $title = trim($this->drafts[$locale]);
            $id = app(CatalogTitleMemory::class)->confirm($product, $locale, $title, (int) Filament::auth()->id(), $entry?->id);
        } catch (RuntimeException $error) {
            if ($error::class !== RuntimeException::class) {
                throw $error;
            }
            $this->addError($field, 'Оригинал или перевод уже изменился. Обновите очередь.');

            return;
        }

        $similar = 0;
        if ($entry?->status === 'review' && $entry->editor_id === null && $entry->title === $title
            && $title === ($this->initial[$locale] ?? null) && in_array($locale, ['ru', 'en'], true)) {
            $similar = rescue(fn (): int => app(CatalogTitleApprovals::class)->publishSimilar($product, $entry, $id));
        }
        $this->versions[$locale] = $id;
        $this->initial[$locale] = $this->drafts[$locale];
        $notice = Notification::make()->title('Перевод сохранён · '.strtoupper($locale));
        if ($similar === null) {
            $notice->body('Не удалось завершить проверку похожих переводов.')->warning()->send();
        } else {
            $notice->body($similar ? "Также опубликовано похожих переводов — {$similar}" : null)->success()->send();
        }
        foreach ($this->locales() as $other) {
            if ($other !== $locale && (($translations[$other]->status ?? null) === 'review'
                || ($this->drafts[$other] ?? '') !== $this->initial[$other])) {
                return;
            }
        }
        $this->advance($row->id);
    }

    public function useSuggestion(string $locale): void
    {
        abort_unless(! $this->english && in_array($locale, $this->locales(), true), 403);
        [, $product, $translations] = $this->current();
        $entry = $translations[$locale] ?? null;
        $hint = $product ? app(CatalogTitleMemory::class)->hintFor($product, $locale) : null;
        if ($hint === null || ($this->suggestions[$locale] ?? null) !== trim($product->brand).' '.$hint
            || $entry?->id !== ($this->versions[$locale] ?? null)
            || ($entry && ($entry->status !== 'review' || $entry->source !== $product->name))) {
            unset($this->suggestions[$locale]);
            $this->addError('drafts.'.$locale, 'Подсказка или запись изменилась. Обновите очередь.');

            return;
        }

        $this->resetValidation('drafts.'.$locale);
        $this->drafts[$locale] = $this->suggestions[$locale];
    }

    public function retryTranslation(string $locale = 'ka'): void
    {
        abort_unless(in_array($locale, $this->locales(), true), 403);
        [, $product, $translations] = $this->current();
        $row = $translations[$locale] ?? null;
        $field = 'drafts.'.$locale;
        if (! $product || ! array_key_exists($locale, $this->versions) || $row?->id !== $this->versions[$locale]
            || ($row && ($row->status !== 'review' || $row->source !== $product->name))) {
            $this->addError($field, 'Запись изменилась. Обновите очередь.');

            return;
        }

        $key = trim((string) config('services.gemini.api_key'));
        $lock = Cache::lock('translations:pilot:ka-v2', 180);
        if ($key === '' || ! $lock->get()) {
            $this->addError($field, $key === '' ? 'Ключ Gemini не настроен.' : 'Уже идёт перевод. Попробуйте позже.');

            return;
        }

        try {
            $hint = app(CatalogTitleMemory::class)->hintFor($product, $locale);
            $translator = app(CatalogTitleTranslator::class);
            if ($locale === 'en') {
                $input = ['id' => 1, 'locales' => ['en']] + CatalogTitleInputs::fromProduct($product);
                $result = [1 => $translator->translateCatalog([$input], $key)[1]['en']];
            } elseif ($locale === 'ka') {
                $input = ['id' => 1] + CatalogTitleInputs::fromProduct($product);
                $russian = trim($this->drafts['ru'] ?? '');
                $edited = $russian !== ($this->initial['ru'] ?? '');
                if ((! $edited && ($translations['ru']->source ?? null) !== $product->name) || $russian === '') {
                    $russian = $translator->translateStage([$input], 'ru', $key)[1]['title'];
                }
                if ($hint !== null) {
                    $input['editor_terms']['ka'] = $hint;
                }
                $result = $translator->translateStage([$translator->georgianInput($input, $russian)], 'ka', $key);
            } else {
                $result = $translator->translateWithContext([[
                    'id' => 1, 'source' => $product->name, 'candidate' => $row?->title ?? $this->initial[$locale],
                    ...($hint === null ? [] : ['editor_term' => $hint]),
                    'checks' => json_decode($row?->reasons ?? '[]', true, flags: JSON_THROW_ON_ERROR),
                    'context' => ['brand' => (string) $product->brand, 'model' => (string) $product->model_code,
                        'category' => (string) $product->category_path],
                ]], $key, $locale);
            }
            $this->resetValidation($field);
            $this->drafts[$locale] = $result[1]['title'];
            Notification::make()->title('Новый черновик готов. Проверьте перед сохранением.')->send();
        } catch (RuntimeException|\JsonException $error) {
            $this->addError($field, 'Gemini недоступен или достигнут лимит. Черновик сохранён в форме.');
        } finally {
            $lock->release();
        }
    }

    /** @return array<string,mixed> */
    protected function getViewData(): array
    {
        [$row, $product, $translations] = $this->current();
        $reasons = $canApproveSimilar = [];
        foreach ($translations as $locale => $entry) {
            $canApproveSimilar[$locale] = $product && $entry->title === ($this->initial[$locale] ?? null)
                && app(CatalogTitleApprovals::class)->draftKey($product, $entry) !== null;
            $reasons[$locale] = array_map(static fn (string $code): string => match (true) {
                str_starts_with($code, 'possible_model:') => 'Возможное название модели · '.substr($code, 15),
                str_starts_with($code, 'term:') => 'Проверьте термин · '.substr($code, 5),
                default => self::REASONS[$code] ?? $code,
            }, json_decode($entry->reasons, true, flags: JSON_THROW_ON_ERROR));
        }

        return [
            'feeds' => DB::table('catalog_title_memories')->whereNotNull('current_key')->where('status', 'review')
                ->whereIn('locale', $this->locales())->distinct()->orderBy('feed')->pluck('feed'),
            'row' => $row, 'product' => $product,
            'remaining' => DB::query()->fromSub($this->queue()->select('feed', 'sku')->distinct(), 'products')->count(),
            'reasons' => $reasons, 'translations' => $translations, 'locales' => $this->locales(),
            'canApproveSimilar' => $canApproveSimilar,
        ];
    }
}
