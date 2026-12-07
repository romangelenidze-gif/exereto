@auth
@if(!empty($alertPref))
@php
    $loc = app()->getLocale();
    $thresholdUi = match ($loc) {
        'ka' => [
            'title' => 'ფასის კლების მინიმალური ზღვარი (ანტისპამი)',
            'saved' => 'შეტყობინება გამოიგზავნება მხოლოდ :pct%-ზე მეტი კლებისას.',
            'cats_title' => 'კატეგორიების ფასდაკლებებზე გამოწერები',
            'up_to' => ':val-მდე',
        ],
        'en' => [
            'title' => 'Minimum price drop threshold (anti-spam)',
            'saved' => 'Alerts will trigger only on drops of :pct% or more.',
            'cats_title' => 'Category deal alerts',
            'up_to' => 'up to :val',
        ],
        default => [
            'title' => 'Минимальный порог падения цены (без спама)',
            'saved' => 'Уведомления придут только при снижении от :pct% и выше.',
            'cats_title' => 'Подписки на скидки категорий',
            'up_to' => 'до :val',
        ],
    };

    $cardCfg = [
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
            'pushOn' => __('Push в браузере ✓'),
            'pushOff' => __('Push в браузере'),
            'thresholdSaved' => $thresholdUi['saved'],
            'upTo' => $thresholdUi['up_to'],
        ],
    ];
@endphp

<div class="mb-6 rounded-3xl bg-white border border-black/[0.07] p-4 sm:p-5 space-y-4"
     x-data="alertChannelsCard(@js($cardCfg))">
    <div class="flex flex-col md:flex-row md:items-center justify-between gap-3">
        <div class="text-sm font-semibold text-[#1d1d1f]">
            {{ __('Куда присылать уведомления о снижении цены') }}
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <button type="button"
                    @click="toggleEmail()"
                    :class="emailEnabled
                        ? 'bg-[#0071e3]/10 text-[#0071e3] border-[#0071e3]/25'
                        : 'bg-[#f5f5f7] text-[#515154] border-transparent hover:bg-[#e8e8ed]'"
                    class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-full border text-xs font-semibold transition-colors cursor-pointer">
                <span class="w-2 h-2 rounded-full" :class="emailEnabled ? 'bg-emerald-500' : 'bg-zinc-400'"></span>
                <span>Email</span>
            </button>

            <template x-if="tgConfigured && !tgConnected">
                <button type="button"
                        @click="connectTelegram()"
                        class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-full bg-[#229ED9]/10 hover:bg-[#229ED9]/18 text-[#1b86ba] border border-[#229ED9]/25 text-xs font-semibold transition-colors cursor-pointer">
                    <span class="w-4 h-4 rounded-full bg-[#229ED9] text-white text-[10px] font-bold flex items-center justify-center">T</span>
                    <span>{{ __('Подключить Telegram') }}</span>
                </button>
            </template>

            <template x-if="tgConnected">
                <button type="button"
                        @click="disconnectTelegram()"
                        title="{{ __('Отключить Telegram') }}"
                        class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-full bg-[#229ED9]/12 text-[#1b86ba] border border-[#229ED9]/30 text-xs font-semibold transition-colors cursor-pointer">
                    <span class="w-2 h-2 rounded-full bg-emerald-500"></span>
                    <span>Telegram ✓</span>
                </button>
            </template>

            <template x-if="vapidKey && pushSupported && !isIosNonPwa">
                <button type="button"
                        @click="togglePush()"
                        :class="pushEnabled
                            ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
                            : 'bg-[#f5f5f7] text-[#515154] border-transparent hover:bg-[#e8e8ed]'"
                        class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-full border text-xs font-semibold transition-colors cursor-pointer">
                    <span class="w-2 h-2 rounded-full" :class="pushEnabled ? 'bg-emerald-500' : 'bg-zinc-400'"></span>
                    <span x-text="pushEnabled ? labels.pushOn : labels.pushOff"></span>
                </button>
            </template>
        </div>
    </div>

    {{-- Выбор минимального порога падения цены для избранного --}}
    <div class="pt-3 border-t border-black/[0.05] flex flex-col sm:flex-row sm:items-center justify-between gap-2.5">
        <div class="text-xs font-medium text-[#515154]">
            {{ $thresholdUi['title'] }}
        </div>
        <div class="flex flex-wrap items-center gap-1.5">
            @foreach([5, 10, 15, 20, 30, 50] as $tPct)
                <button type="button"
                        @click="setMinDropPercent({{ $tPct }})"
                        :class="minDropPercent === {{ $tPct }}
                            ? 'bg-[#1d1d1f] text-white border-[#1d1d1f]'
                            : 'bg-[#f5f5f7] text-[#424245] border-transparent hover:bg-[#e8e8ed]'"
                        class="px-2.5 py-1 rounded-full border text-xs font-semibold transition-colors cursor-pointer tabular-nums">
                    -{{ $tPct }}%
                </button>
            @endforeach
        </div>
    </div>

    {{-- Активные подписки на скидки категорий --}}
    <template x-if="categorySubs.length > 0">
        <div class="pt-3 border-t border-black/[0.05] space-y-2">
            <div class="text-xs font-medium text-[#515154]">
                {{ $thresholdUi['cats_title'] }}
            </div>
            <div class="flex flex-wrap gap-2">
                <template x-for="sub in categorySubs" :key="sub.slug">
                    <span class="inline-flex items-center gap-1.5 pl-3 pr-1.5 py-1 rounded-full bg-[#f5f5f7] border border-black/[0.06] text-xs text-[#1d1d1f]">
                        <a :href="sub.url" class="font-medium hover:text-[#0066cc] transition-colors" x-text="sub.name"></a>
                        <span class="font-bold text-red-600 tabular-nums" x-text="'-' + sub.pct + '%+'"></span>
                        <template x-if="sub.max_label">
                            <span class="text-[#6e6e73]" x-text="'(' + labels.upTo.replace(':val', sub.max_label) + ')'"></span>
                        </template>
                        <button type="button"
                                @click="removeCategorySub(sub)"
                                class="w-5 h-5 rounded-full flex items-center justify-center text-[#6e6e73] hover:bg-black/10 hover:text-[#1d1d1f] cursor-pointer"
                                title="{{ __('Удалить') }}">&times;</button>
                    </span>
                </template>
            </div>
        </div>
    </template>

    <p x-show="statusMsg" x-cloak x-text="statusMsg" class="text-xs text-[#0071e3] font-medium"></p>
    <p x-show="isIosNonPwa && tgConfigured && !tgConnected" x-cloak class="text-[11px] text-[#6e6e73]">
        {{ __('На iPhone для мгновенных уведомлений удобнее подключить Telegram.') }}
    </p>
</div>
@endif
@endauth