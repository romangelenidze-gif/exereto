@auth
@if(!empty($alertPref))
@php
    $cardCfg = [
        'emailEnabled' => (bool) $alertPref->email_enabled,
        'tgConnected' => !empty($alertPref->telegram_chat_id),
        'tgEnabled' => (bool) $alertPref->telegram_enabled,
        'tgConfigured' => (bool) ($alertTgConfigured ?? false),
        'pushEnabled' => (bool) $alertPref->push_enabled && ((int) ($alertPushCount ?? 0) > 0),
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
        ],
    ];
@endphp

<div class="mb-6 rounded-3xl bg-white border border-black/[0.07] p-4 sm:p-5"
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

    <p x-show="statusMsg" x-cloak x-text="statusMsg" class="mt-2.5 text-xs text-[#0071e3] font-medium"></p>
    <p x-show="isIosNonPwa && tgConfigured && !tgConnected" x-cloak class="mt-2 text-[11px] text-[#6e6e73]">
        {{ __('На iPhone для мгновенных уведомлений удобнее подключить Telegram.') }}
    </p>
</div>
@endif
@endauth
