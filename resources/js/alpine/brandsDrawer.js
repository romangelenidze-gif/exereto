import { trackDrawer } from './drawerHistory.js';

export function brandsDrawer({ brands, totalCount, brandUrls, searchBaseUrl, brandsApiUrl }) {
    return {
        open: false,
        stopTracking: null,
        q: '',
        activeLetter: 'TOP',
        brands,
        totalCount,
        loaded: brands.length > 0,
        loading: false,
        loadError: false,
        brandUrls,
        searchBaseUrl,
        brandsApiUrl,
        letters: [],
        alphaDragging: false,
        alphaDragged: false,
        alphaStartX: 0,
        alphaScrollLeft: 0,
        init() {
            this.stopTracking = trackDrawer('brands', callback => this.$watch('open', callback), value => {
                if (value) this.openDrawer();
                else this.closeDrawer();
            });
            if (this.brands.length > 0) {
                this.buildLetters();
            }
        },
        destroy() {
            this.stopTracking?.();
        },
        buildLetters() {
            const set = new Set();
            for (const b of this.brands) {
                const ch = (b.n || '').trim().charAt(0).toUpperCase();
                if (/^[A-Z]$/.test(ch)) set.add(ch);
                else if (ch) set.add('#');
            }
            this.letters = ['TOP', ...Array.from(set).filter(l => l !== '#').sort(), ...(set.has('#') ? ['#'] : [])];
        },
        async ensureLoaded() {
            if (this.loaded || this.loading) return;
            this.loading = true;
            this.loadError = false;
            try {
                const res = await fetch(this.brandsApiUrl, {
                    headers: { 'Accept': 'application/json' },
                });
                if (!res.ok) throw new Error('HTTP ' + res.status);
                const data = await res.json();
                this.brands = Array.isArray(data) ? data : [];
                this.totalCount = this.brands.length;
                this.buildLetters();
                this.loaded = true;
            } catch {
                this.loadError = true;
            } finally {
                this.loading = false;
            }
        },
        openDrawer() {
            this.open = true;
            this.q = '';
            this.activeLetter = 'TOP';
            this.ensureLoaded();
            this.$nextTick(() => {
                if (this.$refs.listContainer) this.$refs.listContainer.scrollTop = 0;
            });
        },
        closeDrawer() {
            this.open = false;
        },
        startAlphaDrag(e) {
            if (e.button !== 0) return;
            const el = this.$refs.alphaBar;
            if (!el) return;
            this.alphaDragging = true;
            this.alphaDragged = false;
            this.alphaStartX = e.clientX;
            this.alphaScrollLeft = el.scrollLeft;
        },
        moveAlphaDrag(e) {
            if (!this.alphaDragging) return;
            const el = this.$refs.alphaBar;
            if (!el) return;
            const dx = e.clientX - this.alphaStartX;
            if (Math.abs(dx) > 4) this.alphaDragged = true;
            el.scrollLeft = this.alphaScrollLeft - dx;
        },
        endAlphaDrag() {
            if (!this.alphaDragging) return;
            this.alphaDragging = false;
            if (this.alphaDragged) {
                setTimeout(() => { this.alphaDragged = false; }, 0);
            }
        },
        wheelAlphaBar(e) {
            const el = this.$refs.alphaBar;
            if (!el) return;
            const delta = Math.abs(e.deltaX) > Math.abs(e.deltaY) ? e.deltaX : e.deltaY;
            if (delta !== 0) el.scrollLeft += delta;
        },
        selectLetter(letter) {
            this.q = '';
            this.activeLetter = letter;
            this.$nextTick(() => {
                if (this.$refs.listContainer) this.$refs.listContainer.scrollTo({ top: 0, behavior: 'smooth' });
            });
        },
        brandUrl(name) {
            const key = name.trim().toLowerCase();
            if (Object.hasOwn(this.brandUrls, key)) return this.brandUrls[key];
            return this.searchBaseUrl + '?q=' + encodeURIComponent(name);
        },
        get visibleBrands() {
            if (!this.open || !this.loaded) return [];
            const term = this.q.trim().toLowerCase();
            if (term.length > 0) {
                const starts = [];
                const contains = [];
                for (const b of this.brands) {
                    const lower = b.n.toLowerCase();
                    if (lower.startsWith(term)) starts.push(b);
                    else if (lower.includes(term)) contains.push(b);
                    if (starts.length + contains.length >= 80) break;
                }
                return [...starts, ...contains];
            }
            if (this.activeLetter === 'TOP') {
                return this.brands.slice(0, 40);
            }
            return this.brands
                .filter(b => {
                    const ch = (b.n || '').trim().charAt(0).toUpperCase();
                    return this.activeLetter === '#' ? !/^[A-Z]$/.test(ch) : ch === this.activeLetter;
                })
                .slice()
                .sort((a, b) => a.n.localeCompare(b.n));
        }
    };
}
