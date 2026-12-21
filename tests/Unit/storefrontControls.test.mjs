import assert from 'node:assert/strict';
import test from 'node:test';
import { cardCarousel } from '../../resources/js/alpine/cardCarousel.js';
import { favoritesPage } from '../../resources/js/alpine/favoritesPage.js';
import { registerFavoritesStore } from '../../resources/js/alpine/favoritesStore.js';
import { priceRangeFilter } from '../../resources/js/alpine/priceRangeFilter.js';
import { shareButton } from '../../resources/js/alpine/shareButton.js';

test('a rejected removal preserves the favorite and its alert until a successful retry', async t => {
    const config = { isAuth: true, initialFavorites: ['key'], initialAlerts: ['key'], toggleUrl: '/toggle' };
    globalThis.document = {
        getElementById: () => ({ textContent: JSON.stringify(config) }),
        querySelector: () => null,
    };
    globalThis.window = new EventTarget();
    const stores = {};
    registerFavoritesStore({ store(name, value) { return value ? stores[name] = value : stores[name]; } });
    const item = { price_key: 'key', selected_size: '42', size_pricing: { 42: { price_eur: 61 } } };
    const view = favoritesPage({ isAuth: true, items: [item] });
    view.$store = stores;
    const request = t.mock.method(globalThis, 'fetch', async () => ({ ok: false, status: 500 }));
    await view.removeItem(item);
    assert.deepEqual(view.items, [item]);
    assert.equal(stores.fav.has('key'), true);
    assert.equal(stores.fav.hasAlert('key'), true);
    assert.equal(JSON.parse(request.mock.calls[0].arguments[1].body).price, 61);
    request.mock.mockImplementation(async () => ({ ok: true, json: async () => ({ state: { favorites: [], alerts: [] } }) }));
    await Promise.all([view.removeItem(item), view.removeItem(item)]);
    assert.equal(request.mock.callCount(), 2);
    assert.deepEqual(view.items, []);
    assert.equal(stores.fav.hasAlert('key'), false);
});

test('guest favorites resolve once and keep size zero separate from the cheapest offer', async t => {
    globalThis.document = { querySelector: () => null };
    const item = { selected_size: 0, size_pricing: { 0: { price_eur: 42 } }, any_pricing: { price_eur: 30 } };
    const request = t.mock.method(globalThis, 'fetch', async () => ({ ok: true, json: async () => ({ items: [item] }) }));
    const view = favoritesPage({ isAuth: false, resolveUrl: '/ru/resolve' });
    view.$store = { fav: { getGuestItems: () => [{ k: 'key' }] } };
    await view.init();
    assert.equal(request.mock.callCount(), 1);
    assert.equal(request.mock.calls[0].arguments[0], '/ru/resolve');
    assert.equal(view.activeOffer(view.items[0]).price_eur, 42);
    assert.equal(view.loading, false);
});

test('price fields submit ordered bounds through AJAX, skip unchanged values and reset', () => {
    const view = priceRangeFilter({ boundMin: 0, boundCap: 100, inputMin: '', inputMax: '' });
    const form = Object.assign(new EventTarget(), { dataset: { ajaxFilters: '1' } });
    view.$el = { closest: () => form };
    view.$refs = { minPriceInput: {}, maxPriceInput: {} };
    const submitted = [];
    form.addEventListener('submit', () => submitted.push([view.$refs.minPriceInput.value, view.$refs.maxPriceInput.value]));
    view.applyManualInput();
    view.inputMin = '80';
    view.inputMax = '20';
    view.applyManualInput();
    view.selectPreset({ min: 50, max: '' });
    view.resetPrice();
    assert.deepEqual(submitted, [['20', '80'], ['50', ''], ['', '']]);
    assert.deepEqual([view.minPct, view.maxPct], [0, 100]);
});

test('subcategory strip keeps its own step and prevents navigation after dragging tiles', () => {
    const view = cardCarousel('categories');
    const track = { clientWidth: 500, scrollLeft: 0, scrollBy({ left }) { this.scrollLeft += left; } };
    view.$refs = { track };
    view.scrollCards(1);
    assert.equal(track.scrollLeft, 360);
    view.startDrag({ button: 0, clientX: 100 });
    view.moveDrag({ buttons: 1, clientX: 80, preventDefault() {} });
    view.endDrag();
    assert.equal(track.scrollLeft, 385);
    const click = Object.assign(new Event('click', { cancelable: true }), { detail: 1 });
    view.guardClick(click);
    assert.equal(click.defaultPrevented, true);
});

test('canceling native sharing leaves the fallback closed, other failures open it', async t => {
    globalThis.window = { matchMedia: () => ({ matches: true }) };
    Object.defineProperty(navigator, 'share', { configurable: true, value: async () => { throw new DOMException('', 'AbortError'); } });
    t.after(() => delete navigator.share);
    const view = shareButton({ url: '/product' });
    await view.trigger();
    assert.equal(view.open, false);
    Object.defineProperty(navigator, 'share', { value: async () => { throw new Error('Unavailable'); } });
    await view.trigger();
    assert.equal(view.open, true);
});

test('failed clipboard fallback removes the temporary field and does not report success', async () => {
    globalThis.window = { isSecureContext: false };
    let field;
    globalThis.document = {
        createElement: () => ({ style: {}, select() {} }),
        body: { appendChild(el) { field = el; }, removeChild() { field = null; } },
        execCommand: () => false,
    };
    const view = shareButton({ url: '/product' });
    await view.copyLink();
    assert.equal(field, null);
    assert.equal(view.copied, false);
});
