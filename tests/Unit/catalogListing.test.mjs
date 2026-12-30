import assert from 'node:assert/strict';
import test from 'node:test';
import { catalogListing } from '../../resources/js/alpine/catalogListing.js';

function listing() {
    globalThis.window = { location: new URL('https://example.test/ru/brand/adidas?size=42') };
    return catalogListing({ desktopFiltersOpen: false, currentPage: 1, hasMore: true, totalItems: 3, shownCount: 1 });
}

test('removing an absent facet preserves other filters and drops pagination', () => {
    const catalog = listing();
    catalog.$refs = { filterForm: { elements: [] } };
    window.location.search = '?brands[0]=Nike&brands[]=Guess&stores[]=Nike&size=42&page=3';
    catalog.fetchAndSwap = url => {
        const next = new URL(url, window.location);
        assert.deepEqual([...next.searchParams], [['brands[]', 'Guess'], ['stores[]', 'Nike'], ['size', '42']]);
    };
    catalog.removeBrand('Nike');
});

test('numeric size can be deselected from a string input', () => {
    const catalog = listing();
    const size = { name: 'size', value: '42' };
    catalog.$refs = { filterForm: { elements: [size] } };
    catalog.submitFilters = () => {};
    catalog.toggleSize(42);
    assert.equal(size.value, '');
});

test('filter changes discard a late page even when fetch ignores cancellation', async () => {
    const catalog = listing();
    let finish;
    let writes = 0;
    const grid = { children: [], insertAdjacentHTML() { writes++; } };
    globalThis.document = { querySelectorAll: () => [], getElementById: () => grid };
    globalThis.fetch = () => new Promise(resolve => { finish = resolve; });
    const pending = catalog.loadMore(true);
    const finishPage = finish;
    const signal = catalog.pageAbortCtrl.signal;
    const swap = catalog.fetchAndSwap('/ru/brand/adidas?size=43');
    assert.equal(signal.aborted, true);
    finishPage({ ok: true, json: async () => ({ html: 'old', pagination: { current_page: 2 } }) });
    await pending;
    assert.equal(writes, 0);
    assert.equal(catalog.currentPage, 1);
    assert.equal(catalog.loadingMore, false);
    catalog.destroy();
    finish({ ok: true, text: async () => '' });
    await swap;
});

test('sort swaps reuse the current sidebar only while the displayed checkboxes are clean', async () => {
    const catalog = listing();
    const grid = { dataset: { sidebarSig: 'initial' }, getBoundingClientRect: () => ({ top: 0 }) };
    const checkbox = { checked: false, defaultChecked: false };
    const facets = { innerHTML: 'existing' };
    const elements = { 'catalog-grid-slot': grid, 'catalog-facets-slot': facets, 'catalog-price-slot': {} };
    globalThis.document = {
        getElementById: id => elements[id],
        querySelectorAll: selector => selector.includes('checkbox') ? [checkbox] : [],
    };
    globalThis.DOMParser = class {
        parseFromString(sig) {
            const parts = { 'catalog-grid-slot': { dataset: { sidebarSig: sig }, innerHTML: 'sorted' } };
            if (sig === 'updated') parts['catalog-facets-slot'] = { innerHTML: 'changed' };
            return { getElementById: id => parts[id] };
        }
    };
    globalThis.requestAnimationFrame = callback => callback();
    const sent = [];
    globalThis.fetch = async (url, options) => {
        sent.push(options.headers['X-Catalog-Sidebar']);
        return { ok: true, text: async () => sent.length === 1 ? 'initial' : 'updated' };
    };
    await catalog.fetchAndSwap('?sort=price_asc', false);
    assert.equal(facets.innerHTML, 'existing');
    assert.equal(grid.innerHTML, 'sorted');
    checkbox.checked = true;
    await catalog.fetchAndSwap('?brands[]=A', false);
    assert.equal(facets.innerHTML, 'changed');
    checkbox.defaultChecked = true;
    await catalog.fetchAndSwap('?brands[]=A&sort=price_desc', false);
    assert.deepEqual(sent, ['initial', undefined, 'updated']);
});

test('only the latest brand department updates the grid, sidebar and browser history', async () => {
    const catalog = listing();
    const history = [];
    window.history = { pushState: (_, __, url) => history.push(url) };
    const page = department => {
        const grid = {
            dataset: { currentPage: '1', hasMore: '1', totalItems: '4', shownCount: '2' },
            innerHTML: department || 'all',
            querySelectorAll: () => [{ getAttribute: () => '/img-cache/product.webp' }],
            getBoundingClientRect: () => ({ top: 0 }),
        };
        const brand = { dataset: { department }, getAttribute: () => department, setAttribute() {} };
        return {
            querySelectorAll: () => [],
            getElementById: id => ({ 'catalog-grid-slot': grid, 'brand-showcase-slot': brand })[id],
        };
    };
    globalThis.document = page('');
    globalThis.DOMParser = class { parseFromString(text) { return page(text); } };
    globalThis.requestAnimationFrame = callback => callback();
    let finishFirst;
    globalThis.fetch = () => new Promise(resolve => { finishFirst = resolve; });
    const first = catalog.fetchAndSwap('shoes');
    const requests = [];
    globalThis.fetch = async (url, options) => {
        requests.push([url, options.headers['X-Catalog-Partial']]);
        return { ok: true, url, text: async () => url.split('?')[0] };
    };
    await catalog.fetchAndSwap('clothing');
    finishFirst({ ok: true, text: async () => 'shoes' });
    await first;
    assert.equal(document.getElementById('catalog-grid-slot').innerHTML, 'clothing');
    assert.equal(catalog.desktopFiltersOpen, true);
    assert.equal(catalog.totalItems, 4);
    await catalog.fetchAndSwap('', false);
    assert.equal(catalog.desktopFiltersOpen, false);
    assert.deepEqual(history, ['clothing']);
    assert.deepEqual(requests[0], ['clothing?_catalog=1', '1']);
    await catalog.fetchAndSwap('/ru/brand/adidas?sort=price_desc');
    assert.deepEqual(requests.at(-1), ['/ru/brand/adidas?sort=price_desc&_catalog=1', '1']);
    assert.equal(history.at(-1), '/ru/brand/adidas?sort=price_desc');
    globalThis.fetch = async () => ({
        ok: true, redirected: true, url: 'https://example.test/ru/category/shoes?sort=price_asc&_catalog=1',
        text: async () => 'shoes',
    });
    await catalog.fetchAndSwap('/ru/product-search?q=shoes');
    assert.equal(history.at(-1), '/ru/category/shoes?sort=price_asc');
});

test('page retry keeps size and inserts the requested page exactly once', async () => {
    const catalog = listing();
    const grid = { children: ['first'], insertAdjacentHTML(where, html) { this.children.push(html); } };
    globalThis.document = { getElementById: () => grid };
    globalThis.fetch = async () => ({ ok: false, status: 503 });
    await catalog.loadMore(true);
    assert.equal(catalog.currentPage, 1);
    assert.equal(catalog.autoLoadsLeft, 0);
    const requests = [];
    globalThis.fetch = async url => {
        requests.push(url);
        return { ok: true, json: async () => ({ html: 'second', pagination: { current_page: 2, last_page: 2, has_more: false, total: 2 } }) };
    };
    await Promise.all([catalog.loadMore(), catalog.loadMore()]);
    assert.deepEqual(requests, ['/ru/brand/adidas?size=42&page=2']);
    assert.deepEqual(grid.children, ['first', 'second']);
    assert.equal(catalog.shownCount, 2);
    assert.equal(catalog.currentPage, 2);
});

test('load more follows the extra hit without requiring a total or an empty final request', async () => {
    const catalog = listing();
    const grid = { children: ['one'], insertAdjacentHTML(where, html) { this.children.push(html); } };
    globalThis.document = { getElementById: () => grid };
    const pages = [];
    globalThis.fetch = async url => {
        const page = Number(new URL(url, window.location).searchParams.get('page'));
        pages.push(page);
        return { ok: true, json: async () => ({
            html: 'page' + page,
            pagination: { current_page: page, total: page === 2 ? null : 3, has_more: page === 2 },
        }) };
    };
    await catalog.loadMore();
    assert.equal(catalog.totalItems, null);
    assert.equal(catalog.hasMore, true);
    await catalog.loadMore();
    await catalog.loadMore();
    assert.deepEqual(pages, [2, 3]);
    assert.equal(catalog.hasMore, false);
    assert.equal(catalog.shownCount, 3);
});
