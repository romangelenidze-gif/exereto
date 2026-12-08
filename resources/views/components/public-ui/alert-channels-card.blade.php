@php
    $loc = app()->getLocale();
    $hasPref = auth()->check() && !empty($alertPref);

    $ui = match ($loc) {
        'ka' => [
            'channels_short' => 'შეტყობინებები:',
            'cats_title' => 'კატეგორიები:',
            'up_to' => ':val-მდე',
            'saved' => 'შეტყობინება გამოიგზავნება :pct%-დან კლებისას.',
            'modal_title' => 'ფასის კლების შეტყობინება',
            'min_drop' => 'ფასის მინიმალური კლება',
            'min_drop_hint' => 'გამოიყენება რჩეულ პროდუქტებზე (ანტისპამი)',
            'size_label' => 'ზომა',
            'any_size' => 'ნებისმიერი',
            'channels_modal' => 'სად გამოგიგზავნოთ',
            'enable_btn' => 'შეტყობინების ჩართვა',
            'save_btn' => 'შენახვა',
            'disable_btn' => 'შეტყობინების გათიშვა ამ პროდუქტზე',
            'close' => 'დახურვა',
            'from_prefix' => '',
            'from_suffix' => '-დან',
        ],
        'en' => [
            'channels_short' => 'Alerts via:',
            'cats_title' => 'Category alerts:',
            'up_to' => 'up to :val',
            'saved' => 'Alerts trigger on drops of :pct% or more.',
            'modal_title' => 'Price drop alert',
            'min_drop' => 'Minimum price drop',
            'min_drop_hint' => 'Applies to tracked favorites (anti-spam)',
            'size_label' => 'Size',
            'any_size' => 'Any size',
            'channels_modal' => 'Notify via',
            'enable_btn' => 'Enable price alert',
            'save_btn' => 'Save settings',
            'disable_btn' => 'Turn off alert for this item',
            'close' => 'Close',
            'from_prefix' => 'from ',
            'from_suffix' => '',
        ],
        default => [
            'channels_short' => 'Уведомления:',
            'cats_title' => 'Категории:',
            'up_to' => 'до :val',
            'saved' => 'Уведомления придут при снижении от :pct% и выше.',
            'modal_title' => 'Уведомление о снижении цены',
            'min_drop' => 'Минимальный порог снижения',
            'min_drop_hint' => 'Применяется ко всем отслеживаемым товарам (без спама)',
            'size_label' => 'Размер',
            'any_size' => 'Любой размер',
            'channels_modal' => 'Куда присылать',
            'enable_btn' => 'Включить уведомление',
            'save_btn' => 'Сохранить настройки',
            'disable_btn' => 'Отключить для этого товара',
            'close' => 'Закрыть',
            'from_prefix' => 'от ',
            'from_suffix' => '',
        ],
    };

    $cardCfg = $hasPref ? [
        'emailEnabled' => (bool) $alertPref->email_enabled,
        'tgConnected' => !empty($alertPref->telegram_chat_id),
        'tgEnabled' => (bool) $alertPref->telegram_enabled,
        'tgConfigured' => (bool) ($alertTgConfigured ?? false),
        'pushEnabled' => (bool) $alertPref->push_enabled && ((int) ($alertPushCount ?? 0) > 0),
        'minDropPercent' => (int) ($alertPref->min_drop_percent ?? 5),
        'categorySubs' => (array) ($alertCategorySubs ?? []),
        'vapidKey' => (string) ($alertVapidPublicKey ?? ''),
        'urls' => [
            'preferences' => route('api.alerts.preferences'),
            'telegramLink' => route('api.alerts.telegram.link'),
            'telegramDisconnect' => route('api.alerts.telegram.disconnect'),
            'pushSubscribe' => route('api.alerts.push.subscribe'),
            'pushUnsubscribe' => route('api.alerts.push.unsubscribe'),
        ],
        'labels' => [
            'tgStartMsg' => __('Нажмите «Старт» в открывшемся чате Telegram, затем обновите страницу.'),
            'pushPermMsg' => __('Разрешите уведомления в настройках браузера.'),
            'pushErrMsg' => __('Не удалось включить push-уведомления в этом браузере.'),
            'pushOn' => __('Push ✓'),
            'pushOff' => __('Push'),
            'thresholdSaved' => $ui['saved'],
            'upTo' => $ui['up_to'],
            'fromPrefix' => $ui['from_prefix'],
            'fromSuffix' => $ui['from_suffix'],
        ],
    ] : null;
@endphp

@if($hasPref)
<div class="mb-5 sm:mb-7 space-y-3"
     x-data="alertChannelsCard(@js($cardCfg))"
     @ex-open-fav-alert.window="openItemModal($event.detail)"
     @keydown.escape.window="closeItemModal()">

    {{-- Одна аккуратная строка: слева заголовок Favorites 12, справа компактные чипы каналов --}}
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
        <div class="min-w-0">
            {{ $slot }}
        </div>

        <div class="flex flex-wrap items-center gap-1.5 sm:gap-2">
            <span class="hidden md:inline text-xs font-medium text-[#86868b] mr-0.5">
                {{ $ui['channels_short'] }}
            </span>

            <button type="button"
                    @click="toggleEmail()"
                    :class="emailEnabled
                        ? 'bg-white text-[#1d1d1f] border-black/[0.08] shadow-[0_1px_3px_rgba(0,0,0,0.04)]'
                        : 'bg-black/[0.04] text-[#6e6e73] border-transparent hover:bg-black/[0.07]'"
                    class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full border text-xs font-semibold transition-colors cursor-pointer">
                <span class="w-1.5 h-1.5 rounded-full" :class="emailEnabled ? 'bg-emerald-500' : 'bg-zinc-400'"></span>
                <span>Email</span>
            </button>

            <template x-if="tgConfigured && !tgConnected">
                <button type="button"
                        @click="connectTelegram()"
                        class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full bg-white hover:bg-[#229ED9]/10 text-[#1b86ba] border border-black/[0.08] text-xs font-semibold transition-colors cursor-pointer shadow-[0_1px_3px_rgba(0,0,0,0.04)]">
                    <span class="w-3.5 h-3.5 rounded-full bg-[#229ED9] text-white text-[9px] font-bold flex items-center justify-center">T</span>
                    <span>Telegram</span>
                </button>
            </template>

            <template x-if="tgConnected">
                <button type="button"
                        @click="disconnectTelegram()"
                        title="{{ __('Отключить Telegram') }}"
                        class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full bg-white text-[#1d1d1f] border border-black/[0.08] shadow-[0_1px_3px_rgba(0,0,0,0.04)] text-xs font-semibold transition-colors cursor-pointer">
                    <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>
                    <span>Telegram</span>
                </button>
            </template>

            <template x-if="vapidKey && pushSupported && !isIosNonPwa">
                <button type="button"
                        @click="togglePush()"
                        :class="pushEnabled
                            ? 'bg-white text-[#1d1d1f] border-black/[0.08] shadow-[0_1px_3px_rgba(0,0,0,0.04)]'
                            : 'bg-black/[0.04] text-[#6e6e73] border-transparent hover:bg-black/[0.07]'"
                        class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full border text-xs font-semibold transition-colors cursor-pointer">
                    <span class="w-1.5 h-1.5 rounded-full" :class="pushEnabled ? 'bg-emerald-500' : 'bg-zinc-400'"></span>
                    <span x-text="pushEnabled ? labels.pushOn : labels.pushOff"></span>
                </button>
            </template>
        </div>
    </div>

    {{-- Компактная строка подписок на категории (видна только если подписки есть) --}}
    <template x-if="categorySubs.length > 0">
        <div class="flex flex-wrap items-center gap-1.5">
            <span class="text-xs font-medium text-[#86868b] mr-1">{{ $ui['cats_title'] }}</span>
            <template x-for="sub in categorySubs" :key="sub.slug">
                <span class="inline-flex items-center gap-1.5 pl-3 pr-1.5 py-1 rounded-full bg-white border border-black/[0.07] text-xs text-[#1d1d1f]">
                    <a :href="sub.url" class="font-medium hover:text-[#0066cc] transition-colors" x-text="sub.name"></a>
                    <span class="font-bold text-red-600 tabular-nums" x-text="'-' + sub.pct + '%+'"></span>
                    <template x-if="sub.max_label">
                        <span class="text-[#6e6e73]" x-text="'(' + labels.upTo.replace(':val', sub.max_label) + ')'"></span>
                    </template>
                    <button type="button"
                            @click="removeCategorySub(sub)"
                            class="w-4 h-4 rounded-full flex items-center justify-center text-[#86868b] hover:bg-black/10 hover:text-[#1d1d1f] cursor-pointer"
                            title="{{ __('Удалить') }}">&times;</button>
                </span>
            </template>
        </div>
    </template>

    <p x-show="statusMsg && !modalOpen" x-cloak x-text="statusMsg" class="text-xs text-[#0071e3] font-medium"></p>

    {{-- Pop-up окно настройки уведомления по клику на колокольчик --}}
    <template x-teleport="body">
        <div x-show="modalOpen"
             x-cloak
             x-transition.opacity.duration.150ms
             class="fixed inset-0 z-[9995] bg-black/45 flex items-center justify-center p-4"
             @click.self="closeItemModal()">
            <div class="relative w-full max-w-[440px] rounded-3xl bg-white p-6 shadow-[0_24px_60px_rgba(0,0,0,0.2)] space-y-5"
                 role="dialog"
                 aria-modal="true">

                <button type="button"
                        @click="closeItemModal()"
                        aria-label="{{ $ui['close'] }}"
                        class="absolute top-4 right-4 w-8 h-8 rounded-full flex items-center justify-center text-[#86868b] hover:bg-[#f5f5f7] hover:text-[#1d1d1f] transition-colors cursor-pointer">
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                    </svg>
                </button>

                <div class="pr-8">
                    <h3 class="text-lg font-bold tracking-tight text-[#1d1d1f]">
                        {{ $ui['modal_title'] }}
                    </h3>
                </div>

                {{-- Превью выбранного товара --}}
                <template x-if="modalItem">
                    <div class="flex items-center gap-3 p-2.5 rounded-2xl bg-[#f5f5f7]">
                        <div class="w-12 h-12 rounded-xl bg-white overflow-hidden shrink-0">
                            <img x-show="modalItem.image_url"
                                 :src="modalItem.image_url"
                                 :alt="modalItem.title"
                                 class="w-full h-full object-cover object-top">
                        </div>
                        <div class="min-w-0 flex-1">
                            <div x-show="modalItem.brand"
                                 x-text="modalItem.brand"
                                 class="text-[10px] font-semibold uppercase tracking-[0.04em] text-[#86868b] truncate"></div>
                            <div class="text-xs font-semibold text-[#1d1d1f] line-clamp-1" x-text="modalItem.title"></div>
                            <div class="mt-0.5 text-xs font-bold text-[#1d1d1f] tabular-nums" x-text="modalDisplayPrice()"></div>
                        </div>
                    </div>
                </template>

                {{-- Выбор размера (только если у товара >= 2 размеров) --}}
                <template x-if="modalItem && modalItem.available_sizes && modalItem.available_sizes.length >= 2">
                    <div class="space-y-2">
                        <label class="block text-xs font-semibold text-[#515154]">
                            {{ $ui['size_label'] }}
                        </label>
                        <select x-model="modalSize"
                                class="w-full h-10 rounded-xl bg-[#f5f5f7] border border-black/[0.08] px-3 text-sm font-medium text-[#1d1d1f] focus:border-[#0071e3] focus:bg-white focus:outline-none cursor-pointer">
                            <option value="">{{ $ui['any_size'] }}</option>
                            <template x-for="sz in modalItem.available_sizes" :key="sz">
                                <option :value="sz"
                                        x-text="sz + (modalItem.size_pricing && modalItem.size_pricing[sz] ? ' — ' + modalItem.size_pricing[sz].price_formatted : '')"></option>
                            </template>
                        </select>
                    </div>
                </template>

                {{-- Порог снижения цены (Apple segmented pills) --}}
                <div class="space-y-2">
                    <div class="flex items-baseline justify-between gap-2">
                        <span class="text-xs font-semibold text-[#515154]">{{ $ui['min_drop'] }}</span>
                    </div>
                    <div class="grid grid-cols-6 gap-1.5">
                        @foreach([5, 10, 15, 20, 30, 50] as $tPct)
                            <button type="button"
                                    @click="modalPct = {{ $tPct }}"
                                    :class="modalPct === {{ $tPct }}
                                        ? 'bg-[#1d1d1f] text-white border-[#1d1d1f]'
                                        : 'bg-[#f5f5f7] text-[#1d1d1f] border-transparent hover:bg-[#e8e8ed]'"
                                    class="h-10 rounded-xl border text-xs font-semibold transition-colors cursor-pointer tabular-nums">
                                -{{ $tPct }}%
                            </button>
                        @endforeach
                    </div>
                    <p class="text-[11px] text-[#86868b]">
                        {{ $ui['min_drop_hint'] }}
                    </p>
                </div>

                {{-- Каналы доставки прямо в модалке (контекстное подключение) --}}
                <div class="pt-3 border-t border-black/[0.06] flex flex-wrap items-center justify-between gap-2">
                    <span class="text-xs font-medium text-[#6e6e73]">{{ $ui['channels_modal'] }}</span>
                    <div class="flex flex-wrap items-center gap-1.5">
                        <button type="button"
                                @click="toggleEmail()"
                                :class="emailEnabled
                                    ? 'bg-[#0071e3]/10 text-[#0071e3] border-[#0071e3]/25'
                                    : 'bg-[#f5f5f7] text-[#6e6e73] border-transparent hover:bg-[#e8e8ed]'"
                                class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full border text-[11px] font-semibold transition-colors cursor-pointer">
                            <span class="w-1.5 h-1.5 rounded-full" :class="emailEnabled ? 'bg-emerald-500' : 'bg-zinc-400'"></span>
                            <span>Email</span>
                        </button>

                        <template x-if="tgConfigured && !tgConnected">
                            <button type="button"
                                    @click="connectTelegram()"
                                    class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full bg-[#229ED9]/10 hover:bg-[#229ED9]/20 text-[#1b86ba] border border-[#229ED9]/25 text-[11px] font-semibold transition-colors cursor-pointer">
                                <span>+ Telegram</span>
                            </button>
                        </template>

                        <template x-if="tgConnected">
                            <button type="button"
                                    @click="disconnectTelegram()"
                                    class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full bg-[#229ED9]/10 text-[#1b86ba] border border-[#229ED9]/25 text-[11px] font-semibold transition-colors cursor-pointer">
                                <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>
                                <span>Telegram</span>
                            </button>
                        </template>

                        <template x-if="vapidKey && pushSupported && !isIosNonPwa">
                            <button type="button"
                                    @click="togglePush()"
                                    :class="pushEnabled
                                        ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
                                        : 'bg-[#f5f5f7] text-[#6e6e73] border-transparent hover:bg-[#e8e8ed]'"
                                    class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full border text-[11px] font-semibold transition-colors cursor-pointer">
                                <span class="w-1.5 h-1.5 rounded-full" :class="pushEnabled ? 'bg-emerald-500' : 'bg-zinc-400'"></span>
                                <span>Push</span>
                            </button>
                        </template>
                    </div>
                </div>

                <p x-show="statusMsg" x-cloak x-text="statusMsg" class="text-xs text-[#0071e3] font-medium"></p>

                {{-- Кнопки действия --}}
                <div class="space-y-2 pt-1">
                    <button type="button"
                            @click="saveItemModal()"
                            :disabled="modalBusy"
                            class="w-full py-3 px-6 rounded-full bg-[#0071e3] hover:bg-[#0077ed] disabled:opacity-60 text-white text-sm font-semibold transition-colors cursor-pointer">
                        <span x-text="isModalAlertActive() ? @js($ui['save_btn']) : @js($ui['enable_btn'])"></span>
                    </button>

                    <button type="button"
                            x-show="isModalAlertActive()"
                            x-cloak
                            @click="disableItemModal()"
                            :disabled="modalBusy"
                            class="w-full py-1.5 text-xs font-medium text-red-600 hover:underline cursor-pointer">
                        {{ $ui['disable_btn'] }}
                    </button>
                </div>
            </div>
        </div>
    </template>
</div>
@elseif(isset($slot) && trim((string) $slot) !== '')
<div class="mb-5 sm:mb-7">
    {{ $slot }}
</div>
@endif