const STORAGE_KEY = 'exereto_favorites_v1';
const PENDING_ALERT_KEY = 'exereto_pending_alert_v1';

function readGuestItems() {
    try {
        const raw = localStorage.getItem(STORAGE_KEY);
        const parsed = raw ? JSON.parse(raw) : [];
        return Array.isArray(parsed) ? parsed : [];
    } catch {
        return [];
    }
}

function writeGuestItems(items) {
    try {
        localStorage.setItem(STORAGE_KEY, JSON.stringify(items.slice(0, 100)));
    } catch {
        // Storage quota / private mode
    }
}

function readPendingAlert() {
    try {
        const raw = localStorage.getItem(PENDING_ALERT_KEY);
        return raw ? JSON.parse(raw) : null;
    } catch {
        return null;
    }
}

function csrfToken() {
    const meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.getAttribute('content') : '';
}

function readConfig() {
    const el = document.getElementById('exereto-fav-config');
    if (!el) return null;
    try {
        return JSON.parse(el.textContent || '{}');
    } catch {
        return null;
    }
}

export function registerFavoritesStore(Alpine) {
    const cfg = readConfig();
    if (!cfg || Alpine.store('fav')) return;

    const guestItems = cfg.isAuth ? [] : readGuestItems();
    const startFavs = cfg.isAuth
        ? (cfg.initialFavorites || [])
        : guestItems.map((x) => x && x.k).filter(Boolean);

    const hasPendingSync = Boolean(cfg.isAuth && cfg.syncUrl && (readGuestItems().length > 0 || readPendingAlert()));

    Alpine.store('fav', {
        isAuth: Boolean(cfg.isAuth),
        favorites: Array.from(new Set(startFavs)),
        alerts: Array.from(new Set(cfg.initialAlerts || [])),
        authModalOpen: false,
        syncing: hasPendingSync,
        lastSyncedItems: null,
        busy: {},

        get count() {
            return this.favorites.length;
        },

        has(key) {
            return Boolean(key) && this.favorites.includes(key);
        },

        hasAlert(key) {
            return Boolean(key) && this.alerts.includes(key);
        },

        getGuestItems() {
            return readGuestItems();
        },

        async init() {
            if (!this.isAuth || !cfg.syncUrl) {
                this.syncing = false;
                window.dispatchEvent(new CustomEvent('favorites-sync-done'));
                return;
            }
            const stored = readGuestItems();
            const pending = readPendingAlert();
            if (stored.length === 0 && !pending) {
                this.syncing = false;
                return;
            }

            this.syncing = true;
            const onFavoritesPage = Boolean(document.querySelector('[data-favorites-page]'));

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
                        detail: { items: this.lastSyncedItems },
                    }));
                    window.dispatchEvent(new CustomEvent('favorites-updated'));
                }
            } catch {
                // Network failure fallback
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
            const hadAlert = this.hasAlert(priceKey);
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
                if (!res.ok) throw new Error('HTTP ' + res.status);
                const data = await res.json();
                if (data && data.state) {
                    this.favorites = data.state.favorites || [];
                    this.alerts = data.state.alerts || [];
                }
                window.dispatchEvent(new CustomEvent('favorites-updated', { detail: { key: priceKey } }));
            } catch {
                if (wasFav && !this.has(priceKey)) {
                    this.favorites = [priceKey, ...this.favorites];
                } else if (!wasFav) {
                    this.favorites = this.favorites.filter((k) => k !== priceKey);
                }
                if (hadAlert && !this.hasAlert(priceKey)) this.alerts = [priceKey, ...this.alerts];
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
                } catch {
                    // Ignore storage error
                }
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
            } catch {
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
            } catch {
                // Ignore transient network error
            }
        },
    });
}
