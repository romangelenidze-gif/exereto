export function alertChannelsCard(cfg) {
    return {
        emailEnabled: Boolean(cfg.emailEnabled),
        tgConnected: Boolean(cfg.tgConnected),
        tgEnabled: Boolean(cfg.tgEnabled),
        tgConfigured: Boolean(cfg.tgConfigured),
        pushEnabled: Boolean(cfg.pushEnabled),
        minDropPercent: Number(cfg.minDropPercent || 5),
        categorySubs: Array.isArray(cfg.categorySubs) ? cfg.categorySubs : [],
        vapidKey: cfg.vapidKey || '',
        urls: cfg.urls || {},
        labels: cfg.labels || {},
        pushSupported: ('serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window),
        isIosNonPwa: /iPhone|iPad|iPod/i.test(navigator.userAgent) && !window.matchMedia('(display-mode: standalone)').matches,
        statusMsg: '',
        busy: false,

        // Pop-up modal state for individual favorite bell button
        modalOpen: false,
        modalItem: null,
        modalSize: '',
        modalPct: Number(cfg.minDropPercent || 5),
        modalBusy: false,

        csrf() {
            const m = document.querySelector('meta[name=csrf-token]');
            return m ? m.getAttribute('content') : '';
        },

        openItemModal(detail) {
            if (!detail || !detail.item) return;
            this.modalItem = detail.item;
            this.modalSize = detail.item.selected_size || '';
            this.modalPct = this.minDropPercent;
            this.statusMsg = '';
            this.modalOpen = true;
        },

        closeItemModal() {
            this.modalOpen = false;
        },

        modalActiveOffer() {
            const item = this.modalItem;
            if (!item) return null;
            if (this.modalSize && item.size_pricing && item.size_pricing[this.modalSize]) {
                return item.size_pricing[this.modalSize];
            }
            return item.any_pricing || {
                price_eur: item.current_price_eur || 0,
                price_formatted: item.current_price_formatted || '',
                old_price_formatted: item.old_price_formatted || null,
                show_from: (item.offers_count || 1) > 1,
            };
        },

        modalDisplayPrice() {
            const offer = this.modalActiveOffer();
            if (!offer) return '';
            if (!offer.show_from) return offer.price_formatted || '';
            const prefix = this.labels.fromPrefix || '';
            const suffix = this.labels.fromSuffix || '';
            return prefix + (offer.price_formatted || '') + suffix;
        },

        isModalAlertActive() {
            return Boolean(
                this.modalItem
                && this.$store.fav
                && this.$store.fav.hasAlert(this.modalItem.price_key)
            );
        },

        async saveItemModal() {
            if (!this.modalItem || this.modalBusy) return;
            this.modalBusy = true;
            try {
                const item = this.modalItem;
                const offer = this.modalActiveOffer();
                const nextPct = Number(this.modalPct || 5);
                if (nextPct !== this.minDropPercent) {
                    await this.setMinDropPercent(nextPct);
                }

                const nextSize = this.modalSize || null;
                if (item.available_sizes && item.available_sizes.length >= 2 && nextSize !== (item.selected_size || null)) {
                    item.selected_size = nextSize;
                    if (this.$store.fav) {
                        await this.$store.fav.updateSize(item.price_key, nextSize, offer ? offer.price_eur : null);
                    }
                }

                if (this.$store.fav && !this.$store.fav.hasAlert(item.price_key)) {
                    await this.$store.fav.toggleAlert(
                        item.price_key,
                        item.feed,
                        item.sku,
                        offer ? offer.price_eur : item.current_price_eur,
                        item.selected_size
                    );
                }

                this.modalOpen = false;
            } finally {
                this.modalBusy = false;
            }
        },

        async disableItemModal() {
            if (!this.modalItem || this.modalBusy) return;
            this.modalBusy = true;
            try {
                const item = this.modalItem;
                const offer = this.modalActiveOffer();
                if (this.$store.fav && this.$store.fav.hasAlert(item.price_key)) {
                    await this.$store.fav.toggleAlert(
                        item.price_key,
                        item.feed,
                        item.sku,
                        offer ? offer.price_eur : item.current_price_eur,
                        item.selected_size
                    );
                }
                this.modalOpen = false;
            } finally {
                this.modalBusy = false;
            }
        },

        async toggleEmail() {
            const next = !this.emailEnabled;
            this.emailEnabled = next;
            await fetch(this.urls.preferences, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': this.csrf(),
                },
                body: JSON.stringify({ email_enabled: next }),
            });
        },

        async setMinDropPercent(pct) {
            const next = Number(pct);
            if (this.minDropPercent === next) return;
            this.minDropPercent = next;
            this.statusMsg = '';
            const res = await fetch(this.urls.preferences, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': this.csrf(),
                },
                body: JSON.stringify({ min_drop_percent: next }),
            });
            if (res.ok && this.labels.thresholdSaved) {
                this.statusMsg = this.labels.thresholdSaved.replace(':pct', String(next));
            }
        },

        async removeCategorySub(sub) {
            if (!sub || !sub.delete_url) return;
            this.categorySubs = this.categorySubs.filter(item => item.slug !== sub.slug);
            await fetch(sub.delete_url, {
                method: 'DELETE',
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
            });
        },

        async connectTelegram() {
            if (this.busy) return;
            this.busy = true;
            try {
                const res = await fetch(this.urls.telegramLink, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                });
                if (res.ok) {
                    const data = await res.json();
                    if (data.url) {
                        window.open(data.url, '_blank', 'noopener,noreferrer');
                        this.statusMsg = this.labels.tgStartMsg || '';
                    }
                }
            } finally {
                this.busy = false;
            }
        },

        async disconnectTelegram() {
            this.tgConnected = false;
            this.tgEnabled = false;
            await fetch(this.urls.telegramDisconnect, {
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
                    await fetch(this.urls.pushUnsubscribe, {
                        method: 'DELETE',
                        credentials: 'same-origin',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': this.csrf(),
                        },
                        body: JSON.stringify({ endpoint }),
                    });
                    this.pushEnabled = false;
                    return;
                }

                const perm = await Notification.requestPermission();
                if (perm !== 'granted') {
                    this.statusMsg = this.labels.pushPermMsg || '';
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
                const res = await fetch(this.urls.pushSubscribe, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': this.csrf(),
                    },
                    body: JSON.stringify({
                        endpoint: json.endpoint,
                        keys: json.keys,
                        content_encoding: (PushManager.supportedContentEncodings && PushManager.supportedContentEncodings[0]) || 'aes128gcm',
                    }),
                });
                if (res.ok) {
                    this.pushEnabled = true;
                }
            } catch {
                this.statusMsg = this.labels.pushErrMsg || '';
            } finally {
                this.busy = false;
            }
        },
    };
}