export function priceHistoryModal(cfg) {
    return {
        open: false,
        period: 'all',
        hoveredIdx: null,
        points: cfg.points || [],
        symbol: cfg.symbol || '€',
        jsLocale: cfg.jsLocale || 'en-GB',
        pk: cfg.pk || '',
        feed: cfg.feed || '',
        sku: cfg.sku || '',
        currEur: Number(cfg.currEur) || 0,
        periodTabs: cfg.periodTabs || [],
        labels: cfg.labels || {},
        W: 640,
        H: 230,
        padL: 58,
        padR: 18,
        padT: 22,
        padB: 32,

        get filtered() {
            if (!this.points.length) return [];
            if (this.period === 'all') return this.points;
            const days = this.period === '1m' ? 30 : (this.period === '3m' ? 90 : 180);
            const cutoff = new Date();
            cutoff.setDate(cutoff.getDate() - days);
            const cutStr = cutoff.toISOString().slice(0, 10);
            const sub = this.points.filter((p) => p.date >= cutStr);
            if (sub.length >= 2) return sub;
            return this.points.slice(-Math.min(this.points.length, 2));
        },

        get hasChart() {
            return this.filtered.length >= 2;
        },

        get minVal() {
            if (!this.filtered.length) return 0;
            return Math.min(...this.filtered.map((p) => p.val));
        },

        get maxVal() {
            if (!this.filtered.length) return 0;
            return Math.max(...this.filtered.map((p) => p.val));
        },

        get bounds() {
            const mn = this.minVal;
            const mx = this.maxVal;
            const span = mx - mn;
            const pad = span > 0 ? span * 0.22 : Math.max(2, mn * 0.12);
            const yMin = Math.max(0, Math.floor((mn - pad) * 10) / 10);
            const yMax = Math.ceil((mx + pad) * 10) / 10;
            return { yMin, yMax: yMax <= yMin ? yMin + 10 : yMax };
        },

        get coords() {
            const list = this.filtered;
            const n = list.length;
            if (n < 2) return [];
            const { yMin, yMax } = this.bounds;
            const plotW = this.W - this.padL - this.padR;
            const plotH = this.H - this.padT - this.padB;

            const times = list.map((p) => new Date(p.date + 'T00:00:00Z').getTime());
            const tMin = times[0];
            const tMax = times[n - 1];
            const tSpan = Math.max(1, tMax - tMin);

            return list.map((p, idx) => {
                const ratioX = tMax > tMin ? (times[idx] - tMin) / tSpan : idx / (n - 1);
                const ratioY = (p.val - yMin) / (yMax - yMin);
                return {
                    ...p,
                    x: +(this.padL + ratioX * plotW).toFixed(1),
                    y: +(this.padT + (1 - ratioY) * plotH).toFixed(1),
                };
            });
        },

        get linePath() {
            const pts = this.coords;
            if (pts.length < 2) return '';
            return pts.map((p, i) => (i === 0 ? 'M' : 'L') + p.x + ' ' + p.y).join(' ');
        },

        get areaPath() {
            const pts = this.coords;
            if (pts.length < 2) return '';
            const baseY = this.H - this.padB;
            return this.linePath + ' L' + pts[pts.length - 1].x + ' ' + baseY + ' L' + pts[0].x + ' ' + baseY + ' Z';
        },

        get yTicks() {
            const { yMin, yMax } = this.bounds;
            const plotH = this.H - this.padT - this.padB;
            const steps = 4;
            const out = [];
            for (let i = 0; i <= steps; i++) {
                const ratio = i / steps;
                const val = yMin + (yMax - yMin) * (1 - ratio);
                out.push({
                    y: +(this.padT + ratio * plotH).toFixed(1),
                    label: this.fmt(val, true),
                });
            }
            return out;
        },

        get xTicks() {
            const pts = this.coords;
            if (pts.length < 2) return [];
            const maxLabels = 5;
            if (pts.length <= maxLabels) {
                return pts.map((p) => ({ x: p.x, label: this.fmtDate(p.date) }));
            }
            const out = [];
            for (let i = 0; i < maxLabels; i++) {
                const idx = Math.round((i / (maxLabels - 1)) * (pts.length - 1));
                out.push({ x: pts[idx].x, label: this.fmtDate(pts[idx].date) });
            }
            return out;
        },

        get activePoint() {
            const pts = this.coords;
            if (!pts.length) return null;
            if (this.hoveredIdx !== null && pts[this.hoveredIdx]) return pts[this.hoveredIdx];
            return pts[pts.length - 1];
        },

        fmt(val, compact = false) {
            const num = Number(val || 0);
            const str = compact ? Math.round(num).toString() : num.toFixed(2);
            return this.symbol === '€' ? (str + ' €') : (str + ' ₾');
        },

        fmtDate(dateStr) {
            try {
                const d = new Date(dateStr + 'T00:00:00');
                return d.toLocaleDateString(this.jsLocale, { day: 'numeric', month: 'short' });
            } catch {
                return dateStr;
            }
        },
    };
}
