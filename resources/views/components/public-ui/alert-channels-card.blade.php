@auth
@php
    $pref = null;
    $pushCount = 0;
    try {
        if (\Illuminate\Support\Facades\Schema::hasTable('user_alert_preferences')) {
            $pref = \App\Models\UserAlertPreference::forUser(auth()->user());
        }
        if (\Illuminate\Support\Facades\Schema::hasTable('user_push_subscriptions')) {
            $pushCount = \App\Models\UserPushSubscription::where('user_id', auth()->id())->count();
        }
    } catch (\Throwable) {}

    $vapidPublicKey = trim((string) config('services.webpush.public_key', ''));
    $tgConfigured = trim((string) config('services.telegram.bot_username', '')) !== '';
@endphp

@if($pref)
<div class="mb-6 rounded-3xl bg-white border border-black/[0.07] p-4 sm:p-5"
     x-data="{
         emailEnabled: @js((bool) $pref->email_enabled),
         tgConnected: @js(!empty($pref->telegram_chat_id)),
         tgEnabled: @js((bool) $pref->telegram_enabled),
         tgConfigured: @js($tgConfigured),
         pushEnabled: @js((bool) $pref->push_enabled && $pushCount > 0),
         vapidKey: @js($vapidPublicKey),
         pushSupported: ('serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window),
         isIosNonPwa: /iPhone|iPad|iPod/i.test(navigator.userAgent) && !window.matchMedia('(display-mode: standalone)').matches,
         statusMsg: '',
         busy: false,

         csrf() {
             const m = document.querySelector('meta[name=csrf-token]');
             return m ? m.getAttribute('content') : '';
         },

         async toggleEmail() {
             const next = !this.emailEnabled;
             this.emailEnabled = next;
             await fetch(@js(route('api.alerts.preferences')), {
                 method: 'POST',
                 credentials: 'same-origin',
                 headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                 body: JSON.stringify({ email_enabled: next }),
             });
         },

         async connectTelegram() {
             if (this.busy) return;
             this.busy = true;
             try {
                 const res = await fetch(@js(route('api.alerts.telegram.link')), {
                     method: 'POST',
                     credentials: 'same-origin',
                     headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                 });
                 if (res.ok) {
                     const data = await res.json();
                     if (data.url) {
                         window.open(data.url, '_blank', 'noopener,noreferrer');
                         this.statusMsg = @js(__('Нажмите «Старт» в открывшемся чате Telegram, затем обновите страницу.'));
                     }
                 }
             } finally {
                 this.busy = false;
             }
         },

         async disconnectTelegram() {
             this.tgConnected = false;
             this.tgEnabled = false;
             await fetch(@js(route('api.alerts.telegram.disconnect')), {
                 method: 'DELETE',
                 credentials: 'same-origin',
                 headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
             });
         },

         urlBase64ToUint8Array(base64String) {
             const padding = '='.repeat((4 - (base64String.length % 4)) % 4);
             const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
             const rawData = window.atob(base64);
             const out = new Uint8Array(rawData.length);
             for (let i = 0; i < rawData.length; ++i) out[i] = rawData.charCodeAt(i);
             return out;
         },

         async togglePush() {
             if (!this.pushSupported || !this.vapidKey || this.busy) return;
             this.busy = true;
             this.statusMsg = '';
             try {
                 const reg = await navigator.serviceWorker.register('/sw.js');
                 await navigator.serviceWorker.ready;

                 if (this.pushEnabled) {
                     const existing = await reg.pushManager.getSubscription();
                     const endpoint = existing ? existing.endpoint : '';
                     if (existing) await existing.unsubscribe();
                     await fetch(@js(route('api.alerts.push.unsubscribe')), {
                         method: 'DELETE',
                         credentials: 'same-origin',
                         headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                         body: JSON.stringify({ endpoint }),
                     });
                     this.pushEnabled = false;
                     return;
                 }

                 const perm = await Notification.requestPermission();
                 if (perm !== 'granted') {
                     this.statusMsg = @js(__('Разрешите уведомления в настройках браузера.'));
                     return;
                 }

                 let sub = await reg.pushManager.getSubscription();
                 if (!sub) {
                     sub = await reg.pushManager.subscribe({
                         userVisibleOnly: true,
                         applicationServerKey: this.urlBase64ToUint8Array(this.vapidKey),
                     });
                 }
                 const json = sub.toJSON();
                 const res = await fetch(@js(route('api.alerts.push.subscribe')), {
                     method: 'POST',
                     credentials: 'same-origin',
                     headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                     body: JSON.stringify({
                         endpoint: json.endpoint,
                         keys: json.keys,
                         content_encoding: (PushManager.supportedContentEncodings && PushManager.supportedContentEncodings[0]) || 'aes128gcm',
                     }),
                 });
                 if (res.ok) {
                     this.pushEnabled = true;
                 }
             } catch (e) {
                 this.statusMsg = @js(__('Не удалось включить push-уведомления в этом браузере.'));
             } finally {
                 this.busy = false;
             }
         }
     }">

    <div class="flex flex-col md:flex-row md:items-center justify-between gap-3">
        <div class="text-sm font-semibold text-[#1d1d1f]">
            {{ __('Куда присылать уведомления о снижении цены') }}
        </div>

        <div class="flex flex-wrap items-center gap-2">
            {{-- 1. Email (Brevo) --}}
            <button type="button"
                    @click="toggleEmail()"
                    :class="emailEnabled
                        ? 'bg-[#0071e3]/10 text-[#0071e3] border-[#0071e3]/25'
                        : 'bg-[#f5f5f7] text-[#515154] border-transparent hover:bg-[#e8e8ed]'"
                    class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-full border text-xs font-semibold transition-colors cursor-pointer">
                <span class="w-2 h-2 rounded-full" :class="emailEnabled ? 'bg-emerald-500' : 'bg-zinc-400'"></span>
                <span>Email</span>
            </button>

            {{-- 2. Telegram --}}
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

            {{-- 3. Browser Web Push --}}
            <template x-if="vapidKey && pushSupported && !isIosNonPwa">
                <button type="button"
                        @click="togglePush()"
                        :class="pushEnabled
                            ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
                            : 'bg-[#f5f5f7] text-[#515154] border-transparent hover:bg-[#e8e8ed]'"
                        class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-full border text-xs font-semibold transition-colors cursor-pointer">
                    <span class="w-2 h-2 rounded-full" :class="pushEnabled ? 'bg-emerald-500' : 'bg-zinc-400'"></span>
                    <span x-text="pushEnabled ? @js(__('Push в браузере ✓')) : @js(__('Push в браузере'))"></span>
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
