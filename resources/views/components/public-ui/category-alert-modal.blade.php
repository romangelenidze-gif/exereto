@props([
    'categorySlug',
    'categoryTitle',
    'activeAlert' => null,
])

@php
    $locale = app()->getLocale();
    $currency = app(\App\Services\CurrencyService::class);
    $symbol = $currency->symbol();
    $isAuth = auth()->check();

    $initialPct = $activeAlert ? (int) $activeAlert->min_drop_percent : 20;
    $initialMaxPrice = ($activeAlert && $activeAlert->max_price_eur !== null)
        ? (string) ((int) round($currency->convert((float)$activeAlert->max_price_eur)))
        : '';
    $initialInStock = $activeAlert ? (bool) $activeAlert->in_stock_only : true;

    $ui = match ($locale) {
        'ka' => [
            'trigger' => 'შეტყობინება ფასდაკლებებზე',
            'trigger_active' => 'ფასდაკლება -:pct%-დან',
            'heading' => 'ფასდაკლებები: :cat',
            'subtitle' => 'აირჩიეთ კრიტერიუმები და მიიღეთ შეტყობინება ახალი შეთავაზებების შესახებ ამ კატეგორიაში.',
            'min_drop' => 'ფასის მინიმალური კლება',
            'set_max' => 'მაქსიმალური ფასის მითითება',
            'max_placeholder' => 'მაქს. ფასი, ' . $symbol,
            'in_stock' => 'მხოლოდ მარაგში არსებული პროდუქტები',
            'submit' => $isAuth ? 'შენახვა' : 'შესვლა და ჩართვა',
            'saving' => 'ინახება...',
            'saved' => 'შეტყობინება შენახულია',
            'remove' => 'შეტყობინების გათიშვა',
            'removed' => 'შეტყობინება გათიშულია',
            'channels_off' => 'ჩართეთ Email, Telegram ან Push შეტყობინებები რჩეულების გვერდზე.',
            'channels_link' => 'არხების მართვა',
            'error' => 'ვერ შეინახა, სცადეთ თავიდან.',
            'close' => 'დახურვა',
        ],
        'en' => [
            'trigger' => 'Deal alerts',
            'trigger_active' => 'Deals -:pct%+',
            'heading' => 'Deals in :cat',
            'subtitle' => 'Choose your criteria to get notified about new price drops in this category without spam.',
            'min_drop' => 'Minimum price drop',
            'set_max' => 'Set maximum price',
            'max_placeholder' => 'Max price, ' . $symbol,
            'in_stock' => 'In-stock items only',
            'submit' => $isAuth ? 'Save alert' : 'Continue',
            'saving' => 'Saving...',
            'saved' => 'Deal alert saved',
            'remove' => 'Turn off alert',
            'removed' => 'Alert turned off',
            'channels_off' => 'All notification channels are currently off. Enable Email, Telegram or Push in Favorites.',
            'channels_link' => 'Manage channels',
            'error' => 'Could not save alert, please try again.',
            'close' => 'Close',
        ],
        'el' => [
            'trigger' => 'Ειδοποίηση για προσφορές',
            'trigger_active' => 'Προσφορές -:pct%+',
            'heading' => 'Προσφορές σε :cat',
            'subtitle' => 'Επίλεξε τα κριτήρια που επιθυμείς και θα λάβεις ειδοποιήσεις για νέες προσφορές σε αυτή την κατηγορία.',
            'min_drop' => 'Ελάχιστο ποσοστό πτώσης τιμής',
            'set_max' => 'Ορισμός μέγιστου κόστους',
            'max_placeholder' => 'Μέγ. τιμή, ' . $symbol,
            'in_stock' => 'Μόνο σε άμεσα διαθέσιμα προϊόντα',
            'submit' => $isAuth ? 'Αποθήκευση' : 'Συνέχεια',
            'saving' => 'Αποθήκευση...',
            'saved' => 'Η ειδοποίηση αποθηκεύτηκε',
            'remove' => 'Απενεργοποίηση ειδοποίησης',
            'removed' => 'Η ειδοποίηση απενεργοποιήθηκε',
            'channels_off' => 'Ενεργοποίησε Email, Telegram ή Push στα Αγαπημένα για να λαμβάνεις ειδοποιήσεις.',
            'channels_link' => 'Ρυθμίσεις καναλιών',
            'error' => 'Αποτυχία αποθήκευσης.',
            'close' => 'Κλείσιμο',
        ],
        default => [
            'trigger' => 'Уведомления о скидках',
            'trigger_active' => 'Скидки от -:pct%',
            'heading' => 'Скидки в «:cat»',
            'subtitle' => 'Выберите порог падения цены, чтобы получать только реально выгодные предложения в этой категории — без спама.',
            'min_drop' => 'Минимальный процент падения цены',
            'set_max' => 'Задать максимальную стоимость',
            'max_placeholder' => 'Макс. цена, ' . $symbol,
            'in_stock' => 'Только товары в наличии',
            'submit' => $isAuth ? 'Сохранить уведомление' : 'Продолжить',
            'saving' => 'Сохраняем...',
            'saved' => 'Уведомление настроено',
            'remove' => 'Отключить уведомление',
            'removed' => 'Уведомление отключено',
            'channels_off' => 'Все каналы доставки сейчас выключены — включите Email, Telegram или Push в Избранном.',
            'channels_link' => 'Настроить каналы',
            'error' => 'Не удалось сохранить, попробуйте ещё раз.',
            'close' => 'Закрыть',
        ],
    };

    $cfg = [
        'isAuth' => $isAuth,
        'slug' => (string) $categorySlug,
        'name' => (string) $categoryTitle,
        'active' => $activeAlert !== null,
        'pct' => $initialPct,
        'maxPrice' => $initialMaxPrice,
        'showMax' => $initialMaxPrice !== '',
        'inStockOnly' => $initialInStock,
        'saveUrl' => $isAuth ? route('api.alerts.category.save') : '',
        'deleteUrl' => $isAuth ? route('api.alerts.category.delete', ['slug' => $categorySlug]) : '',
        'loginUrl' => route('login', ['next' => url()->full()]),
        'favoritesUrl' => route('favorites.index'),
        'labels' => $ui,
    ];
@endphp

@once
<style>
    .ex-cat-alert-backdrop {
        position: fixed;
        inset: 0;
        z-index: 9995;
        background: rgba(15, 23, 42, 0.45);
        display: flex;
        align-items: center;
        justify-content: center;
        padding: 16px;
    }
    .ex-cat-alert-card {
        width: 100%;
        max-width: 520px;
        background: #ffffff;
        border-radius: 24px;
        padding: 28px;
        box-shadow: 0 24px 60px rgba(0, 0, 0, 0.18);
        position: relative;
    }
    .ex-cat-pct-grid {
        display: grid;
        grid-template-columns: repeat(5, minmax(0, 1fr));
        gap: 8px;
    }
    .ex-cat-pct-btn {
        height: 44px;
        border-radius: 10px;
        border: 1px solid rgba(0, 0, 0, 0.12);
        background: #ffffff;
        color: #1d1d1f;
        font-size: 14px;
        font-weight: 600;
        cursor: pointer;
        transition: all 0.14s ease;
    }
    .ex-cat-pct-btn:hover {
        border-color: rgba(0, 0, 0, 0.32);
    }
    .ex-cat-pct-btn--active {
        background: #c81e32;
        border-color: #c81e32;
        color: #ffffff;
    }
</style>
<script>
window.exeretoCategoryAlertModal = function (cfg) {
    return {
        open: false,
        busy: false,
        active: Boolean(cfg.active),
        pct: Number(cfg.pct || 20),
        maxPrice: String(cfg.maxPrice || ''),
        showMax: Boolean(cfg.showMax),
        inStockOnly: cfg.inStockOnly !== false,
        statusMsg: '',
        errorMsg: '',
        channelsDisabled: false,
        cfg: cfg,

        csrf() {
            const m = document.querySelector('meta[name=csrf-token]');
            return m ? m.getAttribute('content') : '';
        },
        triggerText() {
            if (this.active) {
                return (this.cfg.labels.trigger_active || '').replace(':pct', String(this.pct));
            }
            return this.cfg.labels.trigger || '';
        },
        async save() {
            if (!this.cfg.isAuth) {
                window.location.href = this.cfg.loginUrl;
                return;
            }
            if (this.busy) return;
            this.busy = true;
            this.statusMsg = '';
            this.errorMsg = '';
            this.channelsDisabled = false;
            try {
                const payload = {
                    category_slug: this.cfg.slug,
                    category_name: this.cfg.name,
                    min_drop_percent: this.pct,
                    max_price: this.maxPrice !== '' ? Number(this.maxPrice) : null,
                    in_stock_only: this.inStockOnly,
                };
                const res = await fetch(this.cfg.saveUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': this.csrf(),
                    },
                    body: JSON.stringify(payload),
                });
                if (!res.ok) throw new Error('HTTP ' + res.status);
                const data = await res.json();
                this.active = true;
                this.channelsDisabled = Boolean(data.channels_disabled);
                this.statusMsg = this.cfg.labels.saved || '';
                if (!this.channelsDisabled) {
                    setTimeout(() => { this.open = false; this.statusMsg = ''; }, 700);
                }
            } catch {
                this.errorMsg = this.cfg.labels.error || '';
            } finally {
                this.busy = false;
            }
        },
        async remove() {
            if (!this.cfg.isAuth || this.busy) return;
            this.busy = true;
            this.statusMsg = '';
            this.errorMsg = '';
            try {
                const res = await fetch(this.cfg.deleteUrl, {
                    method: 'DELETE',
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': this.csrf(),
                    },
                });
                if (!res.ok) throw new Error('HTTP ' + res.status);
                this.active = false;
                this.maxPrice = '';
                this.showMax = false;
                this.channelsDisabled = false;
                this.statusMsg = this.cfg.labels.removed || '';
                setTimeout(() => { this.open = false; this.statusMsg = ''; }, 650);
            } catch {
                this.errorMsg = this.cfg.labels.error || '';
            } finally {
                this.busy = false;
            }
        },
    };
};
</script>
@endonce

<div class="inline-flex items-center"
     x-data="exeretoCategoryAlertModal(@js($cfg))"
     @keydown.escape.window="open = false">
    <span class="hidden sm:inline-block w-px h-4 bg-black/15 mr-3"></span>

    <button type="button"
            @click="open = true; statusMsg = ''; errorMsg = ''"
            :class="active
                ? 'bg-emerald-50 text-emerald-700 border-emerald-200 hover:bg-emerald-100/70'
                : 'text-[#0066cc] border-transparent hover:bg-[#0066cc]/[0.07]'"
            class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full border text-xs sm:text-[13px] font-medium transition-colors cursor-pointer">
        <svg class="w-4 h-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.9" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9" />
        </svg>
        <span x-text="triggerText()">{{ $activeAlert ? str_replace(':pct', (string) $initialPct, $ui['trigger_active']) :$ui['trigger'] }}</span>
    </button>

    <template x-teleport="body">
        <div x-show="open"
             x-cloak
             x-transition.opacity.duration.150ms
             class="ex-cat-alert-backdrop"
             @click.self="open = false">
            <div class="ex-cat-alert-card space-y-5" role="dialog" aria-modal="true">
                <button type="button"
                        @click="open = false"
                        aria-label="{{ $ui['close'] }}"
                        class="absolute top-4 right-4 w-9 h-9 rounded-full flex items-center justify-center text-[#6e6e73] hover:bg-[#f5f5f7] hover:text-[#1d1d1f] transition-colors cursor-pointer">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                    </svg>
                </button>

                <div class="pr-8 space-y-2">
                    <h3 class="text-xl font-bold tracking-tight text-[#1d1d1f]">
                        {{ str_replace(':cat', $categoryTitle,$ui['heading']) }}
                    </h3>
                    <p class="text-sm text-[#515154] leading-relaxed">
                        {{ $ui['subtitle'] }}
                    </p>
                </div>

                <div class="space-y-2.5">
                    <div class="text-xs font-semibold text-[#515154]">
                        {{ $ui['min_drop'] }}
                    </div>
                    <div class="ex-cat-pct-grid">
                        @foreach([15, 20, 30, 40, 50] as $stepPct)
                            <button type="button"
                                    @click="pct = {{ $stepPct }}"
                                    :class="pct === {{ $stepPct }} ? 'ex-cat-pct-btn ex-cat-pct-btn--active' : 'ex-cat-pct-btn'">
                                {{ $stepPct }}%
                            </button>
                        @endforeach
                    </div>
                </div>

                <div class="space-y-2">
                    <button type="button"
                            x-show="!showMax"
                            @click="showMax = true"
                            class="text-sm text-[#515154] hover:text-[#1d1d1f] underline decoration-dotted underline-offset-4 cursor-pointer">
                        {{ $ui['set_max'] }}
                    </button>
                    <div x-show="showMax" x-cloak class="flex items-center gap-2">
                        <input type="number"
                               min="1"
                               inputmode="numeric"
                               x-model="maxPrice"
                               placeholder="{{ $ui['max_placeholder'] }}"
                               class="w-full h-10 px-3.5 rounded-xl bg-[#f5f5f7] border border-black/10 focus:border-[#0066cc] focus:bg-white text-sm text-[#1d1d1f] outline-none tabular-nums">
                        <button type="button"
                                @click="maxPrice = ''; showMax = false"
                                class="px-2.5 py-2 text-xs text-[#6e6e73] hover:text-[#1d1d1f] cursor-pointer">
                            &times;
                        </button>
                    </div>
                </div>

                <label class="flex items-center gap-2.5 text-sm text-[#1d1d1f] cursor-pointer select-none">
                    <input type="checkbox"
                           x-model="inStockOnly"
                           class="w-4 h-4 rounded border-zinc-300 text-[#0066cc] focus:ring-[#0066cc]">
                    <span>{{ $ui['in_stock'] }}</span>
                </label>

                <p x-show="statusMsg" x-cloak x-text="statusMsg" class="text-xs font-semibold text-emerald-700"></p>
                <p x-show="errorMsg" x-cloak x-text="errorMsg" class="text-xs font-semibold text-red-600"></p>

                <div x-show="channelsDisabled" x-cloak class="rounded-xl bg-amber-50 border border-amber-200 px-3.5 py-2.5 text-xs text-amber-900 flex flex-wrap items-center justify-between gap-2">
                    <span>{{ $ui['channels_off'] }}</span>
                    <a href="{{ route('favorites.index') }}" data-no-swap class="font-semibold text-[#0066cc] hover:underline">
                        {{ $ui['channels_link'] }} &rarr;
                    </a>
                </div>

                <div class="space-y-2 pt-1">
                    <button type="button"
                            @click="save()"
                            :disabled="busy"
                            class="w-full py-3 px-6 rounded-full bg-[#2f55c8] hover:bg-[#2343a8] disabled:opacity-60 text-white text-sm font-semibold transition-colors cursor-pointer">
                        <span x-text="busy ? @js($ui['saving']) : @js($ui['submit'])">{{ $ui['submit'] }}</span>
                    </button>

                    <button type="button"
                            x-show="active"
                            x-cloak
                            @click="remove()"
                            :disabled="busy"
                            class="w-full py-2 text-xs font-medium text-red-600 hover:underline cursor-pointer">
                        {{ $ui['remove'] }}
                    </button>
                </div>
            </div>
        </div>
    </template>
</div>