import assert from 'node:assert/strict';
import test from 'node:test';
import { homeSections } from '../../resources/js/alpine/home.js';
import { cardCarousel } from '../../resources/js/alpine/cardCarousel.js';

function carousel(kind) {
    const view = cardCarousel(kind);
    view.$refs = { track: {
        clientWidth: 800, scrollWidth: 1600, scrollLeft: 0,
        children: [{ offsetLeft: 10 }, { offsetLeft: 220 }],
        scrollBy({ left }) { this.scrollLeft += left; },
    } };
    return view;
}

test('arrows follow track edges and scroll by two brands or three quarters of the product viewport', () => {
    const brands = carousel('brands');
    const products = carousel('products');
    brands.updateArrows();
    assert.deepEqual([brands.canLeft, brands.canRight], [false, true]);
    brands.scrollCards(1);
    assert.equal(brands.$refs.track.scrollLeft, 420);
    products.scrollCards(1);
    assert.equal(products.$refs.track.scrollLeft, 600);
    products.$refs.track.scrollLeft = 798;
    products.updateArrows();
    assert.deepEqual([products.canLeft, products.canRight], [true, false]);
});

test('a released mouse ends the drag and suppresses accidental navigation but allows keyboard activation', () => {
    const view = carousel('brands');
    view.startDrag({ button: 0, clientX: 100 });
    view.moveDrag({ buttons: 1, clientX: 96 });
    assert.equal(view.$refs.track.scrollLeft, 0);
    view.moveDrag({ buttons: 1, clientX: 60 });
    view.moveDrag({ buttons: 0, clientX: 10 });
    assert.equal(view.dragging, false);
    assert.equal(view.$refs.track.scrollLeft, 40);
    const click = new Event('click', { cancelable: true });
    view.guardClick(Object.assign(click, { detail: 1 }));
    assert.equal(click.defaultPrevented, true);
    view.guardClick({ detail: 0 });
});

test('product controls do not start a drag', () => {
    const view = carousel('products');
    view.startDrag({ button: 0, target: { closest: () => true } });
    assert.equal(view.dragging, false);
});

test('thematic HTML is requested once on intersection and ignored after removal', async t => {
    let notify, resolve, signal;
    globalThis.window = globalThis;
    globalThis.IntersectionObserver = class {
        constructor(callback) { notify = callback; }
        observe() {}
        disconnect() {}
    };
    const fetchMock = t.mock.method(globalThis, 'fetch', (url, options) => {
        signal = options.signal;
        return new Promise(done => { resolve = done; });
    });
    const view = homeSections('/ru/home/thematic-blocks');
    view.init();
    notify([{ isIntersecting: false }]);
    assert.equal(fetchMock.mock.callCount(), 0);
    notify([{ isIntersecting: true }]);
    await view.load();
    assert.equal(fetchMock.mock.callCount(), 1);
    view.destroy();
    assert.equal(signal.aborted, true);
    resolve({ ok: true, text: async () => 'stale' });
    await new Promise(done => setImmediate(done));
    assert.equal(view.html, '');
});

test('without an observer the localized sections load immediately and failures clear the skeleton', async t => {
    globalThis.window = {};
    t.mock.method(globalThis, 'fetch', async url => ({ ok: url.startsWith('/ru/'), text: async () => 'cards' }));
    const view = homeSections('/ru/home/thematic-blocks');
    await view.init();
    assert.equal(view.html, 'cards');
    const failed = homeSections('/unavailable');
    await failed.init();
    assert.equal(failed.html, '');
    assert.equal(failed.loaded, true);
    assert.equal(failed.loadingBlocks, false);
});
