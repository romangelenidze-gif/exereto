export function categoryAlertModal(cfg) {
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
        cfg,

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
}
