const storageKey = 'pdp:colorway-position';

export function visibleDotCount(width, total, distinct) {
    // Each 10px dot adds an 8px gap. Reserve room for the badge only when needed.
    if (total === distinct && total * 18 - 8 <= width) return total;
    let visible = Math.min(distinct, Math.floor(width / 18));
    while (visible > 0 && visible * 18 + 17 + 8 * String(total - visible).length > width) {
        visible--;
    }
    return visible;
}

export function cardColorways(total) {
    let observer;
    return {
        init() {
            const row = this.$el;
            const dots = [...row.querySelectorAll('[data-colorway]')];
            const current = dots.findIndex(dot => dot.hasAttribute('aria-current'));
            const badge = row.lastElementChild;
            observer = new ResizeObserver(([entry]) => {
                const visible = visibleDotCount(entry.contentRect.width, total, dots.length);
                const limit = current >= visible ? visible - 1 : visible;
                dots.forEach((dot, i) => {
                    dot.hidden = !visible || (i >= limit && i !== current);
                });
                badge.hidden = visible === total;
                badge.textContent = '+' + (total - visible);
            });
            observer.observe(row);
        },

        destroy() {
            observer?.disconnect();
        },
    };
}

export function productColorways() {
    let previews;
    return {
        expanded: false,
        overflow: false,
        first: 0,
        capacity: Infinity,

        init() {
            this.$nextTick(() => {
                let saved;
                try {
                    saved = JSON.parse(sessionStorage.getItem(storageKey));
                    sessionStorage.removeItem(storageKey);
                } catch {
                    // Storage may be disabled in private browsing.
                }
                if (saved?.path === location.pathname) {
                    this.$refs.strip.scrollLeft = saved.left;
                    this.first = saved.first ?? 0;
                }
                this.measure();
                this.expanded = this.overflow && (location.hash === '#colorways'
                    || (saved?.path === location.pathname && saved.expanded));
                this.$nextTick(() => this.observePreviews());
            });
        },

        observePreviews() {
            const images = this.$refs.strip.querySelectorAll('img[data-preview-src]');
            if (!images.length) return;
            const load = image => {
                image.src = image.dataset.previewSrc;
                delete image.dataset.previewSrc;
            };
            if (!window.IntersectionObserver) {
                images.forEach(load);
                return;
            }
            previews = new IntersectionObserver(entries => {
                for (const { target, isIntersecting } of entries) {
                    if (!isIntersecting) continue;
                    previews.unobserve(target);
                    load(target);
                }
            }, { root: this.$refs.strip, rootMargin: '0px 96px' });
            images.forEach(image => previews.observe(image));
        },

        destroy() {
            previews?.disconnect();
        },

        measure() {
            const strip = this.$refs.strip;
            const selected = strip.querySelector('[aria-current="true"]');
            const style = getComputedStyle(strip);
            if (style.display === 'grid') {
                const count = strip.children.length;
                const index = Array.from(strip.children).indexOf(selected);
                this.capacity = style.gridTemplateColumns.split(' ').length;
                this.overflow = count > this.capacity;
                const lastStart = Math.min(index, count - this.capacity);
                this.first = Math.max(0, index - this.capacity + 1, Math.min(this.first, lastStart));
                if (!this.overflow) this.expanded = false;
                return;
            }

            this.first = 0;
            this.capacity = Infinity;
            if (this.expanded) return;
            this.overflow = strip.scrollWidth > strip.clientWidth;
            if (!selected || !this.overflow) return;
            const bounds = strip.getBoundingClientRect();
            const item = selected.getBoundingClientRect();
            if (item.left < bounds.left) strip.scrollLeft += item.left - bounds.left;
            if (item.right > bounds.right) strip.scrollLeft += item.right - bounds.right;
        },

        inRow(index) {
            return index >= this.first && index < this.first + this.capacity;
        },

        toggle() {
            this.expanded = !this.expanded;
            this.$nextTick(() => this.measure());
        },

        remember(event) {
            const link = event.target.closest('a[data-colorway]');
            if (!link || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            try {
                sessionStorage.setItem(storageKey, JSON.stringify({
                    path: link.pathname, left: this.$refs.strip.scrollLeft, expanded: this.expanded, first: this.first,
                }));
            } catch {
                // Navigation still works without storage.
            }
        },
    };
}
