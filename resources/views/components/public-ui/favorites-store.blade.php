<style>
@keyframes ex-heart-pop {
    0% { transform: scale(1) translateY(0.5px); }
    25% { transform: scale(0.74) translateY(0.5px); }
    58% { transform: scale(1.34) translateY(0.5px); }
    82% { transform: scale(0.94) translateY(0.5px); }
    100% { transform: scale(1) translateY(0.5px); }
}
@keyframes ex-heart-ring {
    0% { transform: scale(0.75); opacity: 0.7; }
    100% { transform: scale(1.65); opacity: 0; }
}
@keyframes ex-spark-burst {
    0% { transform: translate(-50%, -50%) translate(0, 0) scale(0.4); opacity: 1; }
    65% { opacity: 1; }
    100% { transform: translate(-50%, -50%) translate(var(--tx), var(--ty)) scale(0); opacity: 0; }
}
@keyframes ex-bell-ring {
    0% { transform: rotate(0deg); }
    18% { transform: rotate(18deg); }
    36% { transform: rotate(-16deg); }
    54% { transform: rotate(12deg); }
    72% { transform: rotate(-8deg); }
    100% { transform: rotate(0deg); }
}
.ex-heart-pop { animation: ex-heart-pop 440ms cubic-bezier(0.22, 1, 0.36, 1); }
.ex-heart-ring { animation: ex-heart-ring 480ms ease-out forwards; }
.ex-spark {
    position: absolute;
    top: 50%;
    left: 50%;
    border-radius: 9999px;
    pointer-events: none;
    animation: ex-spark-burst 540ms cubic-bezier(0.16, 1, 0.3, 1) forwards;
}
.ex-bell-ring {
    transform-origin: 50% 18%;
    animation: ex-bell-ring 520ms ease-in-out;
}
@media (prefers-reduced-motion: reduce) {
    .ex-heart-pop, .ex-heart-ring, .ex-spark, .ex-bell-ring { animation: none !important; }
}
</style>
@php
    $isAuth = auth()->check();
    $initialFavorites = [];
    $initialAlerts = [];

    if ($isAuth) {
        try {
            $rows = \App\Models\UserFavorite::query()
                ->where('user_id', auth()->id())
                ->get(['price_key', 'notify_price_drop']);
            foreach ($rows as $row) {
                $k = (string) $row->price_key;
                $initialFavorites[] = $k;
                if ($row->notify_price_drop) {
                    $initialAlerts[] = $k;
                }
            }
        } catch (\Throwable) {
            // Safe fallback before migration
        }
    }

    $currentUrl = url()->current();
    $loginNextUrl = route('login', ['next' => $currentUrl]);
    $registerNextUrl = route('register', ['next' => $currentUrl]);
@endphp

<script>
    (function () {
        const STORAGE_KEY = 'exereto_favorites_v1';
        const PENDING_ALERT_KEY = 'exereto_pending_alert_v1';

        const cfg = {
            isAuth: @js($isAuth),
            initialFavorites: @js($initialFavorites),
            initialAlerts: @js($initialAlerts),
            toggleUrl: @js($isAuth ? route('api.favorites.toggle') : ''),
            syncUrl: @js($isAuth ? route('api.favorites.sync') : ''),
            sizeUrl: @js($isAuth ? route('api.favorites.size') : ''),
            resolveUrl: @js(route('api.favorites.resolve')),
            loginUrl: @js($loginNextUrl),
            registerUrl: @js($registerNextUrl),
        };

        function readGuestItems() {
            try {
                const raw = localStorage.getItem(STORAGE_KEY);
                const parsed = raw ? JSON.parse(raw) : [];
                return Array.isArray(parsed) ? parsed : [];
            } catch (e) {
                return [];
            }
        }

        function writeGuestItems(items) {
            try {
                localStorage.setItem(STORAGE_KEY, JSON.stringify(items.slice(0, 100)));
            } catch (e) {}
        }

        function readPendingAlert() {
            try {
                const raw = localStorage.getItem(PENDING_ALERT_KEY);
                return raw ? JSON.parse(raw) : null;
            } catch (e) {
                return null;
            }
        }

        function csrfToken() {
            const meta = document.querySelector('meta[name="csrf-token"]');
            return meta ? meta.getAttribute('content') : '';
        }

        function registerStore() {
            if (!window.Alpine || window.Alpine.store('fav')) return;

            const guestItems = cfg.isAuth ? [] : readGuestItems();
            const startFavs = cfg.isAuth
                ? cfg.initialFavorites
                : guestItems.map((x) => x && x.k).filter(Boolean);

            const hasPendingSync = cfg.isAuth && (readGuestItems().length > 0 || !!readPendingAlert());

            window.Alpine.store('fav', {
                isAuth: cfg.isAuth,
                favorites: Array.from(new Set(startFavs)),
                alerts: Array.from(new Set(cfg.initialAlerts)),
                authModalOpen: false,
                syncing: hasPendingSync,
                lastSyncedItems: null,
                busy: {},

                get count() {
                    return this.favorites.length;
                },

                has(key) {
                    return !!key && this.favorites.includes(key);
                },

                hasAlert(key) {
                    return !!key && this.alerts.includes(key);
                },

                getGuestItems() {
                    return readGuestItems();
                },

                async init() {
                    if (!this.isAuth || !cfg.syncUrl) return;
                    const stored = readGuestItems();
                    const pending = readPendingAlert();
                    if (stored.length === 0 && !pending) {
                        this.syncing = false;
                        return;
                    }

                    this.syncing = true;
                    const onFavoritesPage = !!document.querySelector('[data-favorites-page]');

                    try {
                        const res = await fetch(cfg.syncUrl, {
                            method: 'POST',
                            credentials: 'same-origin',
                            headers: {
                                'Content-Type': 'application/json',
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': csrfToken(),
                            },
                            body: JSON.stringify({
                                items: stored,
                                pending_alert: pending,
                                include_items: onFavoritesPage,
                            }),
                        });
                        if (res.ok) {
                            const data = await res.json();
                            if (data && data.state) {
                                this.favorites = data.state.favorites || this.favorites;
                                this.alerts = data.state.alerts || this.alerts;
                            }
                            if (data && Array.isArray(data.items)) {
                                this.lastSyncedItems = data.items;
                            }
                            localStorage.removeItem(STORAGE_KEY);
                            localStorage.removeItem(PENDING_ALERT_KEY);
                            window.dispatchEvent(new CustomEvent('favorites-synced', {
                                detail: { items: this.lastSyncedItems }
                            }));
                            window.dispatchEvent(new CustomEvent('favorites-updated'));
                        }
                    } catch (e) {
                    } finally {
                        this.syncing = false;
                        window.dispatchEvent(new CustomEvent('favorites-sync-done'));
                    }
                },

                async toggleFavorite(priceKey, feed, sku, price, selectedSize = null) {
                    if (!priceKey) return;

                    if (!this.isAuth) {
                        const items = readGuestItems();
                        const idx = items.findIndex((x) => x && x.k === priceKey);
                        if (idx >= 0) {
                            items.splice(idx, 1);
                            this.favorites = this.favorites.filter((k) => k !== priceKey);
                        } else {
                            items.unshift({
                                k: priceKey,
                                f: feed || '',
                                s: sku || '',
                                sz: selectedSize || null,
                                p: Number(price) || 0,
                            });
                            this.favorites = [priceKey, ...this.favorites.filter((k) => k !== priceKey)];
                        }
                        writeGuestItems(items);
                        window.dispatchEvent(new CustomEvent('favorites-updated', { detail: { key: priceKey } }));
                        return;
                    }

                    if (this.busy[priceKey]) return;
                    this.busy[priceKey] = true;

                    const wasFav = this.has(priceKey);
                    if (wasFav) {
                        this.favorites = this.favorites.filter((k) => k !== priceKey);
                        this.alerts = this.alerts.filter((k) => k !== priceKey);
                    } else {
                        this.favorites = [priceKey, ...this.favorites];
                    }

                    try {
                        const res = await fetch(cfg.toggleUrl, {
                            method: 'POST',
                            credentials: 'same-origin',
                            headers: {
                                'Content-Type': 'application/json',
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': csrfToken(),
                            },
                            body: JSON.stringify({
                                price_key: priceKey,
                                feed: feed || '',
                                sku: sku || '',
                                selected_size: selectedSize || null,
                                price: Number(price) || null,
                                mode: 'favorite',
                            }),
                        });
                        if (res.ok) {
                            const data = await res.json();
                            if (data && data.state) {
                                this.favorites = data.state.favorites || [];
                                this.alerts = data.state.alerts || [];
                            }
                            window.dispatchEvent(new CustomEvent('favorites-updated', { detail: { key: priceKey } }));
                        }
                    } catch (e) {
                        if (wasFav) {
                            this.favorites = [priceKey, ...this.favorites];
                        } else {
                            this.favorites = this.favorites.filter((k) => k !== priceKey);
                        }
                    } finally {
                        delete this.busy[priceKey];
                    }
                },

                async toggleAlert(priceKey, feed, sku, price, selectedSize = null) {
                    if (!priceKey) return;

                    if (!this.isAuth) {
                        const items = readGuestItems();
                        const idx = items.findIndex((x) => x && x.k === priceKey);
                        if (idx < 0) {
                            items.unshift({
                                k: priceKey,
                                f: feed || '',
                                s: sku || '',
                                sz: selectedSize || null,
                                p: Number(price) || 0,
                            });
                            this.favorites = [priceKey, ...this.favorites.filter((k) => k !== priceKey)];
                        } else if (selectedSize) {
                            items[idx].sz = selectedSize;
                            if (Number(price) > 0) items[idx].p = Number(price);
                        }
                        writeGuestItems(items);
                        try {
                            localStorage.setItem(PENDING_ALERT_KEY, JSON.stringify({
                                k: priceKey,
                                f: feed || '',
                                s: sku || '',
                                sz: selectedSize || null,
                            }));
                        } catch (e) {}
                        this.authModalOpen = true;
                        return;
                    }

                    if (this.busy['a:' + priceKey]) return;
                    this.busy['a:' + priceKey] = true;

                    const wasAlert = this.hasAlert(priceKey);
                    if (wasAlert) {
                        this.alerts = this.alerts.filter((k) => k !== priceKey);
                    } else {
                        if (!this.has(priceKey)) {
                            this.favorites = [priceKey, ...this.favorites];
                        }
                        this.alerts = [priceKey, ...this.alerts];
                    }

                    try {
                        const res = await fetch(cfg.toggleUrl, {
                            method: 'POST',
                            credentials: 'same-origin',
                            headers: {
                                'Content-Type': 'application/json',
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': csrfToken(),
                            },
                            body: JSON.stringify({
                                price_key: priceKey,
                                feed: feed || '',
                                sku: sku || '',
                                selected_size: selectedSize || null,
                                price: Number(price) || null,
                                mode: 'alert',
                            }),
                        });
                        if (res.ok) {
                            const data = await res.json();
                            if (data && data.state) {
                                this.favorites = data.state.favorites || [];
                                this.alerts = data.state.alerts || [];
                            }
                            window.dispatchEvent(new CustomEvent('favorites-updated', { detail: { key: priceKey } }));
                        }
                    } catch (e) {
                        if (wasAlert) {
                            this.alerts = [priceKey, ...this.alerts];
                        } else {
                            this.alerts = this.alerts.filter((k) => k !== priceKey);
                        }
                    } finally {
                        delete this.busy['a:' + priceKey];
                    }
                },

                async updateSize(priceKey, size, priceEur = null) {
                    if (!priceKey) return;
                    const normalized = size || null;

                    if (!this.isAuth) {
                        const items = readGuestItems();
                        const idx = items.findIndex((x) => x && x.k === priceKey);
                        if (idx >= 0) {
                            items[idx].sz = normalized;
                            if (Number(priceEur) > 0) {
                                items[idx].p = Number(priceEur);
                            }
                            writeGuestItems(items);
                        }
                        return;
                    }

                    if (!cfg.sizeUrl) return;
                    try {
                        await fetch(cfg.sizeUrl, {
                            method: 'POST',
                            credentials: 'same-origin',
                            headers: {
                                'Content-Type': 'application/json',
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': csrfToken(),
                            },
                            body: JSON.stringify({
                                price_key: priceKey,
                                selected_size: normalized,
                            }),
                        });
                    } catch (e) {}
                },
            });

            window.Alpine.store('fav').init();
        }

        document.addEventListener('alpine:init', registerStore);
        if (window.Alpine) registerStore();
    })();
</script>

{{-- Модальное окно входа при клике на колокольчик (только для гостей) --}}
@guest
<div x-data
     x-show="$store.fav && $store.fav.authModalOpen"
     x-cloak
     @keydown.escape.window="if ($store.fav) $store.fav.authModalOpen = false"
     class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/45">
    <div @click.outside="$store.fav.authModalOpen = false"
         class="relative w-full max-w-md rounded-3xl bg-white p-6 sm:p-7 shadow-[0_24px_60px_rgba(0,0,0,0.22)] border border-black/[0.08]">
        <button type="button"
                @click="$store.fav.authModalOpen = false"
                aria-label="{{ __('Закрыть') }}"
                class="absolute top-4 right-4 w-8 h-8 rounded-full text-zinc-400 hover:text-zinc-800 hover:bg-zinc-100 flex items-center justify-center transition-colors cursor-pointer">
            <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                <path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" />
            </svg>
        </button>

        <div class="w-11 h-11 rounded-2xl bg-[#0071e3]/10 text-[#0071e3] flex items-center justify-center mb-4">
            <svg class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.9">
                <path stroke-linecap="round" stroke-linejoin="round" d="M14.857 17.082a23.848 23.848 0 0 0 5.454-1.31A8.967 8.967 0 0 1 18 9.75V9A6 6 0 0 0 6 9v.75a8.967 8.967 0 0 1-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 0 1-5.714 0m5.714 0a3 3 0 1 1-5.714 0" />
            </svg>
        </div>

        <h3 class="text-lg font-bold text-[#1d1d1f] tracking-tight">
            {{ __('Получайте уведомления о снижении цены') }}
        </h3>
        <p class="mt-2 text-sm text-[#515154] leading-relaxed">
            {{ __('Войдите или создайте бесплатный аккаунт — мы сообщим, когда этот товар подешевеет.') }}
        </p>

        <div class="mt-6 flex flex-col sm:flex-row gap-2.5">
            <a href="{{ $registerNextUrl }}"
               class="flex-1 inline-flex items-center justify-center px-5 py-2.5 rounded-full bg-[#0071e3] hover:bg-[#0077ed] text-white text-sm font-semibold transition-colors">
                {{ __('Зарегистрироваться') }}
            </a>
            <a href="{{ $loginNextUrl }}"
               class="flex-1 inline-flex items-center justify-center px-5 py-2.5 rounded-full bg-[#f5f5f7] hover:bg-[#e8e8ed] text-[#1d1d1f] text-sm font-semibold transition-colors">
                {{ __('Войти') }}
            </a>
        </div>
    </div>
</div>
@endguest
