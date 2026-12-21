import assert from 'node:assert/strict';
import test from 'node:test';
import { recentProducts, rememberCurrentProduct } from '../../resources/js/recentProducts.js';
import { categoryAlertModal } from '../../resources/js/alpine/categoryAlertModal.js';

test('product data refreshes the eight most recent items and localizes links at read time', () => {
    const storage = new Map();
    globalThis.window = { sessionStorage: {
        getItem: key => storage.get(key),
        setItem: (key, value) => storage.set(key, value),
        removeItem: key => storage.delete(key),
    } };
    globalThis.document = {
        documentElement: { lang: 'ru' },
        getElementById: id => id === 'exereto-recent-product'
            ? { textContent: JSON.stringify({ feed: 'shop', sku: 'A/3', title: 'Updated' }) }
            : null,
    };
    for (let i = 1; i <= 9; i++) recentProducts.push({ feed: 'shop', sku: 'A/' + i });
    rememberCurrentProduct();
    const items = recentProducts.get();
    assert.equal(items.length, 8);
    assert.equal(items[0].title, 'Updated');
    assert.equal(items[0].url, '/ru/product/shop/A%2F3');
    assert.equal(new Set(items.map(item => item.sku)).size, 8);
    assert.equal(items.at(-1).sku, 'A/2');
    document.documentElement.lang = 'ka';
    assert.equal(recentProducts.get()[0].url, '/ka/product/shop/A%2F3');
    recentProducts.clear();
    assert.equal(storage.has('exereto_recent_v1'), false);
});

test('blocked session storage does not break product or search initialization', () => {
    globalThis.window = { get sessionStorage() { throw new Error('Blocked'); } };
    globalThis.document = { documentElement: { lang: 'en' } };
    recentProducts.push({ feed: 'shop', sku: 'A' });
    assert.deepEqual(recentProducts.get(), []);
    recentProducts.clear();
});

test('category alert posts filters once and keeps disabled channels visible', async t => {
    globalThis.document = { querySelector: () => ({ getAttribute: () => 'token' }) };
    const request = t.mock.method(globalThis, 'fetch', async () => ({
        ok: true, json: async () => ({ channels_disabled: true }),
    }));
    const view = categoryAlertModal({
        isAuth: true, slug: 'shoes', name: 'Shoes', saveUrl: '/alerts',
        maxPrice: '50', pct: 15, labels: { saved: 'Saved' },
    });
    view.open = true;
    await Promise.all([view.save(), view.save()]);
    assert.equal(request.mock.callCount(), 1);
    const [url, options] = request.mock.calls[0].arguments;
    assert.equal(url, '/alerts');
    assert.equal(options.headers['X-CSRF-TOKEN'], 'token');
    assert.deepEqual(JSON.parse(options.body), {
        category_slug: 'shoes', category_name: 'Shoes', min_drop_percent: 15,
        max_price: 50, in_stock_only: true,
    });
    assert.equal(view.active && view.open && view.channelsDisabled, true);
});

test('failed deletion leaves the active alert editable', async t => {
    globalThis.document = { querySelector: () => null };
    t.mock.method(globalThis, 'fetch', async () => ({ ok: false, status: 500 }));
    const view = categoryAlertModal({ isAuth: true, active: true, maxPrice: 40, labels: { error: 'Retry' } });
    await view.remove();
    assert.equal(view.active, true);
    assert.equal(view.maxPrice, '40');
    assert.equal(view.busy, false);
    assert.equal(view.errorMsg, 'Retry');
});
