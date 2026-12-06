export function priceHistoryModal(cfg) {
    const esc = (s) => String(s ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');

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
        padR: 24,
        padT: 32,
        padB: 30,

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

        get axesSvg() {
            const yPart = this.yTicks.map((t) => (
                `<line x1="${this.padL}" y1="${t.y}" x2="${this.W - this.padR}" y2="${t.y}" stroke="#e5e7eb" stroke-width="1" />` +
                `<text x="${this.padL - 8}" y="${t.y + 4}" text-anchor="end" fill="#6e6e73" font-size="11">${esc(t.label)}</text>`
            )).join('');

            const xs = this.xTicks;
            const xPart = xs.map((xt, idx) => {
                const anchor = idx === 0 ? 'start' : (idx === xs.length - 1 ? 'end' : 'middle');
                return `<text x="${xt.x}" y="${this.H - 8}" text-anchor="${anchor}" fill="#6e6e73" font-size="11">${esc(xt.label)}</text>`;
            }).join('');

            return yPart + xPart;
        },

        get activePoint() {
            const pts = this.coords;
            if (!pts.length) return null;
            if (this.hoveredIdx !== null && pts[this.hoveredIdx]) return pts[this.hoveredIdx];
            return pts[pts.length - 1];
        },

        get tooltipTransform() {
            const ap = this.activePoint;
            if (!ap) return 'translate(0,0)';
            const boxW = 92;
            const tx = Math.min(Math.max(ap.x - boxW / 2, this.padL), this.W - this.padR - boxW);
            const ty = Math.max(4, ap.y - 30);
            return `translate(${tx.toFixed(1)},${ty.toFixed(1)})`;
        },

        onChartPointer(e) {
            const pts = this.coords;
            if (!pts.length) return;
            const svg = e.currentTarget;
            const rect = svg.getBoundingClientRect();
            if (!rect.width) return;
            const svgX = ((e.clientX - rect.left) / rect.width) * this.W;
            let bestIdx = 0;
            let bestDist = Infinity;
            for (let i = 0; i < pts.length; i++) {
                const d = Math.abs(pts[i].x - svgX);
                if (d < bestDist) {
                    bestDist = d;
                    bestIdx = i;
                }
            }
            this.hoveredIdx = bestIdx;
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
