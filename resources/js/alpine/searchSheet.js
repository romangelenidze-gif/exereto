export function searchSheet({ query, autocompleteUrl, searchUrl, locale }) {
    return {
        query,
        suggestions: [],
        activeIndex: -1,
        recentItems: [],
        loadingSuggestions: false,
        loading: false,
        abortCtrl: null,
        animTimer: null,
        focusTimer: null,
        init() {
            this.loadRecent();
        },
        loadRecent() {
            this.recentItems = window.ExeretoRecent ? window.ExeretoRecent.get() : [];
        },
        clearRecent() {
            if (window.ExeretoRecent) window.ExeretoRecent.clear();
            this.recentItems = [];
        },
        findTriggerRect(explicitRect) {
            if (explicitRect && explicitRect.width > 0 && explicitRect.height > 0) {
                return explicitRect;
            }
            const triggers = document.querySelectorAll('[data-search-trigger]');
            for (const el of triggers) {
                const r = el.getBoundingClientRect();
                if (r.width > 0 && r.height > 0 && r.bottom > 0 && r.top < window.innerHeight) {
                    return r;
                }
            }
            return null;
        },
        resetFormInlineStyles() {
            const box = this.$refs.formBox;
            if (!box) return;
            box.style.transition = '';
            box.style.transform = '';
            box.style.width = '';
            box.style.height = '';
        },
        focusInputNow() {
            const input = this.$refs.searchInput;
            if (!input || !this.searchOpen) return;
            input.tabIndex = 0;
            if (document.activeElement !== input) {
                input.focus({ preventScroll: true });
                const len = input.value.length;
                try { input.setSelectionRange(len, len); } catch {}
            }
        },
        openSearch(detail) {
            if (this.animTimer) {
                clearTimeout(this.animTimer);
                this.animTimer = null;
            }
            if (this.focusTimer) {
                clearTimeout(this.focusTimer);
                this.focusTimer = null;
            }

            this.loadRecent();
            this.activeIndex = -1;
            this.searchOpen = true;

            const root = this.$refs.sheetRoot;
            const box = this.$refs.formBox;

            // 1. Синхронно включаем класс .is-open (visibility: visible с 0s delay)
            if (root) {
                root.classList.add('is-open');
                void root.offsetWidth;
            }

            this.resetFormInlineStyles();

            const reducedMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            const srcRect = !reducedMotion ? this.findTriggerRect(detail?.rect) : null;
            const dstRect = box ? box.getBoundingClientRect() : null;

            // 2. FLIP-старт из геометрии шапки
            if (box && srcRect && dstRect && dstRect.width > 0) {
                const dx = srcRect.left - dstRect.left;
                const dy = srcRect.top - dstRect.top;

                box.style.transition = 'none';
                box.style.width = `${srcRect.width}px`;
                box.style.height = `${srcRect.height}px`;
                box.style.transform = `translate3d(${dx}px, ${dy}px, 0)`;

                void box.offsetWidth;
            }

            // 3. Синхронный фокус (срабатывает мгновенно и на ПК, и на iOS/Android)
            this.focusInputNow();

            // 4. Плавный полёт строки поиска в центр + страховочный фокус
            requestAnimationFrame(() => {
                if (!this.searchOpen) return;

                if (box && srcRect && dstRect && dstRect.width > 0) {
                    box.style.transition = 'transform 300ms cubic-bezier(0.22, 1, 0.36, 1), width 300ms cubic-bezier(0.22, 1, 0.36, 1), height 300ms cubic-bezier(0.22, 1, 0.36, 1)';
                    box.style.width = `${dstRect.width}px`;
                    box.style.height = `${dstRect.height}px`;
                    box.style.transform = 'translate3d(0, 0, 0)';

                    this.animTimer = setTimeout(() => {
                        this.resetFormInlineStyles();
                        this.focusInputNow();
                    }, 320);
                }

                this.focusInputNow();
            });

            this.focusTimer = setTimeout(() => this.focusInputNow(), 60);

            if (this.query.trim().length >= 2 && this.suggestions.length === 0) {
                this.fetchSuggestions();
            }
        },
        closeSearch() {
            this.resetSuggestions();
            if (this.animTimer) {
                clearTimeout(this.animTimer);
                this.animTimer = null;
            }
            if (this.focusTimer) {
                clearTimeout(this.focusTimer);
                this.focusTimer = null;
            }

            const root = this.$refs.sheetRoot;
            const box = this.$refs.formBox;
            const input = this.$refs.searchInput;

            if (input) {
                input.blur();
                input.tabIndex = -1;
            }

            const reducedMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            const srcRect = !reducedMotion ? this.findTriggerRect(null) : null;
            const dstRect = box ? box.getBoundingClientRect() : null;

            if (box && srcRect && dstRect && dstRect.width > 0) {
                const dx = srcRect.left - dstRect.left;
                const dy = srcRect.top - dstRect.top;

                box.style.width = `${dstRect.width}px`;
                box.style.height = `${dstRect.height}px`;
                void box.offsetWidth;

                box.style.transition = 'transform 220ms cubic-bezier(0.4, 0, 0.2, 1), width 220ms cubic-bezier(0.4, 0, 0.2, 1), height 220ms cubic-bezier(0.4, 0, 0.2, 1)';
                box.style.width = `${srcRect.width}px`;
                box.style.height = `${srcRect.height}px`;
                box.style.transform = `translate3d(${dx}px, ${dy}px, 0)`;

                this.animTimer = setTimeout(() => {
                    this.resetFormInlineStyles();
                }, 240);
            } else {
                this.resetFormInlineStyles();
            }

            if (root) {
                root.classList.remove('is-open');
            }

            this.activeIndex = -1;
            this.searchOpen = false;
        },
        resetSuggestions() {
            if (this.abortCtrl) this.abortCtrl.abort();
            this.abortCtrl = null;
            this.loadingSuggestions = false;
            this.suggestions = [];
            this.activeIndex = -1;
        },
        clearQuery() {
            this.query = '';
            this.resetSuggestions();
            this.focusInputNow();
        },
        moveSelection(step) {
            if (!this.suggestions.length) return;
            if (this.activeIndex < 0) {
                this.activeIndex = step > 0 ? 0 : this.suggestions.length - 1;
            } else {
                this.activeIndex = (this.activeIndex + step + this.suggestions.length) % this.suggestions.length;
            }
        },
        fetchSuggestions() {
            const q = this.query.trim();
            this.resetSuggestions();
            if (!this.searchOpen || q.length < 2) return;
            const controller = new AbortController();
            this.abortCtrl = controller;
            this.loadingSuggestions = true;

            return fetch(`${autocompleteUrl}?q=${encodeURIComponent(q)}`, {
                signal: controller.signal,
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept-Language': locale
                },
                credentials: 'same-origin'
            })
            .then(res => res.json())
            .then(data => {
                if (controller.signal.aborted || this.query.trim() !== q) return;
                this.suggestions = data.suggestions || [];
                this.activeIndex = -1;
                this.loadingSuggestions = false;
            })
            .catch(err => {
                if (!controller.signal.aborted) {
                    this.suggestions = [];
                    this.activeIndex = -1;
                    this.loadingSuggestions = false;
                }
            });
        },
        submitSearch() {
            if (this.activeIndex >= 0 && this.suggestions[this.activeIndex]) {
                this.selectSuggestion(this.suggestions[this.activeIndex]);
                return;
            }
            const q = this.query.trim();
            if (!q) return;
            this.loading = true;
            window.location.href = `${searchUrl}?q=${encodeURIComponent(q)}`;
        },
        selectSuggestion(item) {
            this.query = item.label || item.value || '';
            this.loading = true;
            window.location.href = item.url || `${searchUrl}?q=${encodeURIComponent(item.value || this.query)}`;
        }
    };
}
