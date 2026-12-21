import { trackDrawer } from './drawerHistory.js';

export function siteNavigation() {
    return {
        mobileNavOpen: false,
        searchOpen: false,
        categoriesDrawerOpen: false,
        localeSheetOpen: false,
        stopTracking: null,
        init() {
            this.stopTracking = trackDrawer('categories', callback => this.$watch('categoriesDrawerOpen', callback), value => {
                this.categoriesDrawerOpen = value;
            });
        },
        destroy() {
            this.stopTracking?.();
        },
    };
}

export function siteHeader() {
    return {
        hidden: false,
        scrolled: false,
        lastY: 0,
        onScroll() {
            if (window.innerWidth >= 1024) {
                this.hidden = false;
                this.scrolled = false;
                return;
            }

            const y = Math.max(0, window.scrollY || window.pageYOffset);
            this.scrolled = y > 8;

            const inputFocused = document.activeElement
                && document.activeElement.tagName === 'INPUT'
                && this.$el.contains(document.activeElement);

            if (y <= 112 || this.categoriesDrawerOpen || this.searchOpen || this.localeSheetOpen || inputFocused) {
                this.hidden = false;
                this.lastY = y;
                return;
            }

            const delta = y - this.lastY;
            if (Math.abs(delta) < 10) return;

            this.hidden = delta > 0;
            this.lastY = y;
        }
    };
}

export function categoriesDrawer(tree) {
    return {
        activeTab: 'all',
        openDept: null,
        tree,
        get departments() {
            return this.tree[this.activeTab] || [];
        },
        switchTab(key) {
            this.activeTab = key;
            this.openDept = null;
            this.$nextTick(() => {
                if (this.$refs.scrollContainer) {
                    this.$refs.scrollContainer.scrollTo({ top: 0, behavior: 'smooth' });
                }
            });
        },
        toggleDept(slug, cardEl) {
            const isOpening = this.openDept !== slug;
            this.openDept = isOpening ? slug : null;
            if (isOpening && cardEl) {
                setTimeout(() => {
                    if (this.openDept === slug) {
                        this.focusCard(cardEl);
                    }
                }, 220);
            }
        },
        focusCard(cardEl) {
            const container = this.$refs.scrollContainer;
            if (!container || !cardEl) return;

            const cRect = container.getBoundingClientRect();
            const elRect = cardEl.getBoundingClientRect();
            const elTop = elRect.top - cRect.top + container.scrollTop;
            const elBottom = elTop + elRect.height;
            const visibleBottom = container.scrollTop + container.clientHeight;

            if (elBottom > visibleBottom - 16) {
                const targetTop = elRect.height >= container.clientHeight - 24
                    ? elTop - 12
                    : Math.min(elTop - 12, elBottom - container.clientHeight + 24);
                container.scrollTo({ top: Math.max(0, targetTop), behavior: 'smooth' });
            } else if (elTop < container.scrollTop + 8) {
                container.scrollTo({ top: Math.max(0, elTop - 12), behavior: 'smooth' });
            }
        }
    };
}
