const storageKey = 'pdp:colorway-position';

export function productColorways() {
    return {
        expanded: false,
        overflow: false,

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
                }
                this.measure();
                this.expanded = this.overflow && saved?.path === location.pathname && saved.expanded;
            });
        },

        measure() {
            if (this.expanded) return;
            const strip = this.$refs.strip;
            this.overflow = strip.scrollWidth > strip.clientWidth;
            const selected = strip.querySelector('[aria-current="true"]');
            if (!selected || !this.overflow) return;
            const bounds = strip.getBoundingClientRect();
            const item = selected.getBoundingClientRect();
            if (item.left < bounds.left) strip.scrollLeft += item.left - bounds.left;
            if (item.right > bounds.right) strip.scrollLeft += item.right - bounds.right;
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
                    path: link.pathname, left: this.$refs.strip.scrollLeft, expanded: this.expanded,
                }));
            } catch {
                // Navigation still works without storage.
            }
        },
    };
}
