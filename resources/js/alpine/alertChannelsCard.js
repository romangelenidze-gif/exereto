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

        csrf() {
            const m = document.querySelector('meta[name=csrf-token]');
            return m ? m.getAttribute('content') : '';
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