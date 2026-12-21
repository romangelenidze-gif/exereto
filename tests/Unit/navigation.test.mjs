import assert from 'node:assert/strict';
import test from 'node:test';
import { brandsDrawer } from '../../resources/js/alpine/brandsDrawer.js';
import { registerDrawerHistory } from '../../resources/js/alpine/drawerHistory.js';
import { searchSheet } from '../../resources/js/alpine/searchSheet.js';
import { categoriesDrawer, siteHeader, siteNavigation } from '../../resources/js/alpine/siteNavigation.js';

test('Back and Forward change the drawer without refetching the catalog or pushing duplicate entries', () => {
    globalThis.window = new EventTarget();
    const entries = [{ page: 2 }];
    let position = 0;
    function move(step) {
        position += step;
        const event = Object.assign(new Event('popstate'), { state: entries[position] });
        window.dispatchEvent(event);
        return event.drawerNavigation;
    }
    globalThis.history = {
        get state() { return entries[position]; },
        pushState(state) { entries.splice(++position, Infinity, state); },
        back() { return move(-1); },
    };
    registerDrawerHistory();
    for (const [view, name, key] of [
        [siteNavigation(), 'categories', 'categoriesDrawerOpen'],
        [brandsDrawer({ brands: [{ n: 'Nike' }] }), 'brands', 'open'],
    ]) {
        view.$refs = {};
        view.$nextTick = fn => fn();
        view.$watch = (property, callback) => {
            assert.equal(property, key);
            let current = view[key];
            Object.defineProperty(view, key, {
                get() { return current; },
                set(value) { current = value; callback(value); },
            });
        };
        view.init();
        view[key] = true;
        assert.deepEqual(history.state, { page: 2, exeretoDrawer: name });
        assert.equal(history.back(), true);
        assert.equal(view[key], false);
        assert.equal(move(1), true);
        assert.equal(view[key], true);
        view[key] = false;
        assert.equal(position, 0);
        view.destroy();
    }
    history.pushState({ page: 3 });
    assert.equal(history.back(), undefined);
});

test('mobile header stays visible while navigating an open menu', () => {
    globalThis.window = { innerWidth: 390, scrollY: 200 };
    globalThis.document = { activeElement: null };
    const view = siteHeader();
    view.onScroll();
    assert.equal(view.hidden, true);
    view.categoriesDrawerOpen = true;
    window.scrollY += 80;
    view.onScroll();
    assert.equal(view.hidden, false);
});

test('switching category tabs clears the expanded department', () => {
    const view = categoriesDrawer({ kids: ['shoes'] });
    view.$nextTick = fn => fn();
    view.$refs = {};
    view.toggleDept('beauty');
    view.switchTab('kids');
    assert.equal(view.openDept, null);
    assert.deepEqual(view.departments, ['shoes']);
});

test('brand lookup prefers a localized brand page and encodes fallback searches', () => {
    const view = brandsDrawer({ brands: [], brandUrls: { nike: '/ru/brand/nike' }, searchBaseUrl: '/ru/product-search' });
    assert.equal(view.brandUrl('NIKE'), '/ru/brand/nike');
    assert.equal(view.brandUrl('A&B'), '/ru/product-search?q=A%26B');
});

test('late autocomplete responses cannot replace newer localized suggestions', async t => {
    const requests = [];
    t.mock.method(globalThis, 'fetch', (url, options) => new Promise(resolve => {
        requests.push({ url, options, reply: suggestions => resolve({ json: () => ({ suggestions }) }) });
    }));
    const view = searchSheet({ query: 'ab', autocompleteUrl: '/ru/api/autocomplete', locale: 'ru' });
    view.searchOpen = true;
    const old = view.fetchSuggestions();
    view.query = 'a&b';
    const latest = view.fetchSuggestions();
    assert.equal(requests[0].options.signal.aborted, true);
    assert.equal(requests[1].url, '/ru/api/autocomplete?q=a%26b');
    assert.equal(requests[1].options.headers['Accept-Language'], 'ru');
    requests[1].reply(['new']);
    await latest;
    requests[0].reply(['old']);
    await old;
    assert.deepEqual(view.suggestions, ['new']);
});
