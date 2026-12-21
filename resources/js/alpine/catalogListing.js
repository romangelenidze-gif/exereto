function preloadGridImages(container, maxCount, timeoutMs) {
    if (!container) return Promise.resolve();
    const imgs = Array.from(container.querySelectorAll('img[src]')).slice(0, maxCount || 10);
    if (!imgs.length) return Promise.resolve();

    const loaders = imgs.map(imgEl => new Promise(resolve => {
        const src = imgEl.getAttribute('src');
        if (!src) return resolve();
        const pre = new Image();
        let done = false;
        const finish = () => { if (!done) { done = true; resolve(); } };
        pre.onload = () => {
            if (typeof pre.decode === 'function') {
                pre.decode().then(finish).catch(finish);
            } else {
                finish();
            }
        };
        pre.onerror = finish;
        pre.src = src;
        if (pre.complete) finish();
    }));

    return Promise.race([
        Promise.all(loaders),
        new Promise(resolve => setTimeout(resolve, timeoutMs || 380)),
    ]);
}

async function swapCatalog(ctx, targetUrl, pushHistory) {
    ctx.filterAbortCtrl?.abort();
    ctx.pageAbortCtrl?.abort();
    ctx.pageAbortCtrl = null;
    ctx.loadingMore = false;
    const ctrl = new AbortController();
    ctx.filterAbortCtrl = ctrl;

    if (ctx.loadMoreObserver) {
        ctx.loadMoreObserver.disconnect();
        ctx.loadMoreObserver = null;
    }
    ctx.filtering = true;

    const savedScroll = {};
    document.querySelectorAll('#catalog-sidebar-slot [data-scroll-key], #catalog-sidebar-slot').forEach(el => {
        const key = el.getAttribute('data-scroll-key');
        if (key && el.scrollTop > 0) savedScroll[key] = el.scrollTop;
    });

    try {
        const resp = await fetch(targetUrl, {
            signal: ctrl.signal,
            headers: { 'Accept': 'text/html', 'X-Requested-With': 'XMLHttpRequest', 'X-Catalog-Partial': '1' },
            credentials: 'same-origin',
        });
        if (!resp.ok) throw new Error('HTTP ' + resp.status);
        const html = await resp.text();
        if (ctrl.signal.aborted) return;

        const doc = new DOMParser().parseFromString(html, 'text/html');
        const newGrid = doc.getElementById('catalog-grid-slot');
        const curGrid = document.getElementById('catalog-grid-slot');
        if (!newGrid || !curGrid) {
            window.location.href = targetUrl;
            return;
        }

        // Preload first screen images while current grid stays calmly dimmed
        await preloadGridImages(newGrid, 10, 380);
        if (ctrl.signal.aborted) return;

        await new Promise(resolve => requestAnimationFrame(resolve));
        if (ctrl.signal.aborted) return;

        const finalUrl = resp.url || targetUrl;
        if (pushHistory) {
            window.history.pushState({ catalogSwap: true }, '', finalUrl);
        }
        if (doc.title) document.title = doc.title;

        const swapIfFound = (id, sigAttr) => {
            const nextEl = doc.getElementById(id);
            const curEl = document.getElementById(id);
            if (!nextEl || !curEl) return;
            if (sigAttr && nextEl.getAttribute(sigAttr) === curEl.getAttribute(sigAttr)) return;
            if (sigAttr) curEl.setAttribute(sigAttr, nextEl.getAttribute(sigAttr) || '');
            curEl.innerHTML = nextEl.innerHTML;
        };

        const brand = document.getElementById('brand-showcase-slot');
        const nextBrand = doc.getElementById('brand-showcase-slot');
        if (brand && nextBrand && brand.dataset.department !== nextBrand.dataset.department) {
            brand.dataset.department = nextBrand.dataset.department;
            ctx.desktopFiltersOpen = Boolean(brand.dataset.department);
        }
        swapIfFound('brand-showcase-slot', 'data-links');
        swapIfFound('catalog-count-slot', null);
        swapIfFound('catalog-subcategories-slot', 'data-sub-sig');
        swapIfFound('catalog-toolbar-slot', null);
        swapIfFound('catalog-sidebar-reset-slot', null);
        swapIfFound('catalog-hidden-inputs', null);
        swapIfFound('catalog-price-slot', 'data-price-sig');
        swapIfFound('catalog-facets-slot', null);

        Object.assign(curGrid.dataset, newGrid.dataset);
        curGrid.innerHTML = newGrid.innerHTML;
        ctx.currentPage = Number(newGrid.dataset.currentPage || 1);
        ctx.lastPage = Number(newGrid.dataset.lastPage || 1);
        ctx.totalItems = Number(newGrid.dataset.totalItems || 0);
        ctx.shownCount = Number(newGrid.dataset.shownCount || 0);
        ctx.autoLoadsLeft = 3;
        ctx.loadingMore = false;
        ctx.filtering = false;

        requestAnimationFrame(() => {
            if (ctrl.signal.aborted) return;
            document.querySelectorAll('#catalog-sidebar-slot [data-scroll-key], #catalog-sidebar-slot').forEach(el => {
                const key = el.getAttribute('data-scroll-key');
                if (key && savedScroll[key]) el.scrollTop = savedScroll[key];
            });
            ctx.setupAutoLoad();
            const topAnchor = curGrid.getBoundingClientRect().top;
            if (topAnchor < -220) {
                window.scrollTo({ top: Math.max(0, window.scrollY + topAnchor - 120), behavior: 'smooth' });
            }
        });
    } catch (e) {
        if (ctrl.signal.aborted) return;
        ctx.filtering = false;
        window.location.href = targetUrl;
    }
}

export function catalogListing(initial) {
    return {
        filtering: false,
        filterAbortCtrl: null,
        pageAbortCtrl: null,
        mobileFiltersOpen: false,
        desktopFiltersOpen: initial.desktopFiltersOpen,
        showAllBrands: false,
        showAllStores: false,
        expandedTagGroups: {},
        loadingMore: false,
        currentPage: initial.currentPage,
        lastPage: initial.lastPage,
        totalItems: initial.totalItems,
        shownCount: initial.shownCount,
        autoLoadsLeft: 3,
        loadMoreObserver: null,
        init() {
            this.$nextTick(() => this.setupAutoLoad());
        },
        destroy() {
            this.filterAbortCtrl?.abort();
            this.pageAbortCtrl?.abort();
            if (this.loadMoreObserver) {
                this.loadMoreObserver.disconnect();
                this.loadMoreObserver = null;
            }
        },
        setupAutoLoad() {
            if (typeof IntersectionObserver === 'undefined' || !this.$refs.loadMoreTrigger) return;
            if (this.loadMoreObserver) this.loadMoreObserver.disconnect();
            this.loadMoreObserver = new IntersectionObserver((entries) => {
                if (entries.some(e => e.isIntersecting) && this.autoLoadsLeft > 0 && !this.loadingMore && this.currentPage < this.lastPage) {
                    this.loadMore(true);
                }
            }, { rootMargin: '450px 0px' });
            this.loadMoreObserver.observe(this.$refs.loadMoreTrigger);
        },
        buildFilterUrl() {
            const form = this.$refs.filterForm;
            const base = new URL(form.getAttribute('action') || window.location.pathname, window.location.origin);
            const params = new URLSearchParams();
            const fd = new FormData(form);
            for (const [k, rawVal] of fd.entries()) {
                const v = String(rawVal).trim();
                if (v === '' || k === 'page') continue;
                if (k === 'sort' && v === 'relevance') continue;
                params.append(k, v);
            }
            const qs = params.toString();
            return base.pathname + (qs ? '?' + qs : '');
        },
        submitFilters() {
            if (!this.$refs.filterForm) return;
            if (window.innerWidth < 1024) this.mobileFiltersOpen = false;
            this.fetchAndSwap(this.buildFilterUrl(), true);
        },
        fetchAndSwap(targetUrl, pushHistory = true) {
            return swapCatalog(this, targetUrl, pushHistory);
        },
        interceptCatalogClick(e) {
            if (e.defaultPrevented || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0) return;
            const a = e.target.closest('a[href]');
            if (!a || a.target === '_blank' || a.getAttribute('rel') === 'next' || a.hasAttribute('data-no-swap')) return;
            const url = new URL(a.href, window.location.origin);
            if (url.origin !== window.location.origin || url.pathname !== window.location.pathname) return;
            e.preventDefault();
            if (window.innerWidth < 1024) this.mobileFiltersOpen = false;
            this.fetchAndSwap(url.pathname + url.search, true);
        },
        setFormField(fieldName, val) {
            const form = this.$refs.filterForm;
            if (!form) return;
            Array.from(form.elements).forEach(el => {
                if (el.name === fieldName) el.value = val ?? '';
            });
        },
        getFormField(fieldName) {
            const form = this.$refs.filterForm;
            if (!form) return '';
            const found = Array.from(form.elements).find(el => el.name === fieldName);
            return found ? String(found.value || '') : '';
        },
        setPresetPrice(min, max) {
            this.setFormField('min_price', min ?? '');
            this.setFormField('max_price', max ?? '');
            this.submitFilters();
        },
        removeArrayFilter(paramBase, val) {
            let matched = false;
            const form = this.$refs.filterForm;
            if (form) {
                Array.from(form.elements).filter(el => el.name === paramBase + '[]').forEach(el => {
                    if (el.value === String(val)) {
                        el.checked = false;
                        matched = true;
                    }
                });
            }
            if (matched) {
                this.submitFilters();
                return;
            }
            const url = new URL(window.location.href);
            const re = new RegExp(String.raw`^${paramBase}\[\d*\]$`);
            const kept = [];
            for (const [k, v] of url.searchParams.entries()) {
                if (k === 'page') continue;
                if (re.test(k) && v === String(val)) continue;
                kept.push([k, v]);
            }
            const nextParams = new URLSearchParams();
            kept.forEach(([k, v]) => nextParams.append(k, v));
            const qs = nextParams.toString();
            this.fetchAndSwap(url.pathname + (qs ? '?' + qs : ''), true);
        },
        removeBrand(brand) { this.removeArrayFilter('brands', brand); },
        removeStore(store) { this.removeArrayFilter('stores', store); },
        removeGender(code) { this.removeArrayFilter('genders', code); },
        removeTag(tag) { this.removeArrayFilter('tags', tag); },
        toggleSize(sz) {
            this.setFormField('size', this.getFormField('size') === String(sz) ? '' : sz);
            this.submitFilters();
        },
        toggleColor(col) {
            this.setFormField('color', this.getFormField('color') === col ? '' : col);
            this.submitFilters();
        },
        selectSub(idx) {
            const cur = this.getFormField('sub');
            this.setFormField('sub', cur === String(idx) ? '' : String(idx));
            this.submitFilters();
        },
        setSort(val) {
            this.setFormField('sort', val);
            this.submitFilters();
        },
        async loadMore(isAuto = false) {
            if (this.filtering || this.loadingMore || this.currentPage >= this.lastPage) return;

            const ctrl = new AbortController();
            this.pageAbortCtrl = ctrl;
            this.loadingMore = true;
            this.autoLoadsLeft = isAuto ? Math.max(0, this.autoLoadsLeft - 1) : 3;
            const nextPage = this.currentPage + 1;
            const params = new URLSearchParams(window.location.search);
            params.set('page', String(nextPage));

            try {
                const response = await fetch(window.location.pathname + '?' + params, {
                    signal: ctrl.signal,
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin',
                });
                if (!response.ok) throw new Error('HTTP ' + response.status);
                const data = await response.json();
                if (ctrl.signal.aborted) return;

                const grid = document.getElementById('apple-product-grid');
                if (!grid || Number(data.pagination?.current_page) !== nextPage || !data.html) {
                    throw new Error('Invalid catalog page');
                }
                grid.insertAdjacentHTML('beforeend', data.html);
                this.currentPage = nextPage;
                this.lastPage = Number(data.pagination.last_page);
                this.totalItems = Number(data.pagination.total);
                this.shownCount = grid.children.length;
                if (this.currentPage >= this.lastPage) {
                    this.loadMoreObserver?.disconnect();
                    this.loadMoreObserver = null;
                }
            } catch {
                if (!ctrl.signal.aborted) this.autoLoadsLeft = 0;
            } finally {
                if (!ctrl.signal.aborted) {
                    this.loadingMore = false;
                    this.pageAbortCtrl = null;
                }
            }
        },
    };
}
