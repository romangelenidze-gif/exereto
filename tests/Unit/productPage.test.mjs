import assert from 'node:assert/strict';
import test from 'node:test';
import { productGallery } from '../../resources/js/alpine/productGallery.js';
import { productColorways, visibleDotCount } from '../../resources/js/alpine/productColorways.js';
import { storeOffers } from '../../resources/js/alpine/storeOffers.js';

test('one row of color dots reserves space for the actual remaining count', () => {
    assert.equal(visibleDotCount(118, 7, 7), 7);
    assert.equal(visibleDotCount(117, 7, 7), 5);
    assert.equal(visibleDotCount(150, 22, 22), 6);
    assert.equal(visibleDotCount(150, 22, 4), 4);
    assert.equal(visibleDotCount(150, 3, 0), 0);
    assert.equal(visibleDotCount(220, 22, 22), 10);
});

test('desktop colorways fit whole columns and keep the selected preview in the same row', t => {
    const view = productColorways();
    const children = Array.from({ length: 7 }, () => ({}));
    let selected = children[4];
    const style = { display: 'grid', gridTemplateColumns: Array(6).fill('91px').join(' ') };
    const original = globalThis.getComputedStyle;
    globalThis.getComputedStyle = () => style;
    t.after(() => {
        if (original) globalThis.getComputedStyle = original;
        else delete globalThis.getComputedStyle;
    });
    view.$refs = { strip: { children, querySelector: () => selected } };
    const visible = () => children.filter((_, i) => view.inRow(i));
    view.measure();
    assert.equal(view.overflow, true);
    assert.deepEqual(visible(), children.slice(0, 6));
    selected = children[6];
    view.measure();
    assert.equal(view.first, 1);
    assert.equal(view.inRow(6), true);
    selected = children[3];
    view.measure();
    assert.equal(view.first, 1);
    style.gridTemplateColumns += ' 91px';
    view.measure();
    assert.equal(view.overflow, false);
    assert.equal(view.first, 0);
});

function gallery(mobile = true, reduced = true) {
    globalThis.matchMedia = query => ({ matches: query.includes('max-width') ? mobile : reduced });
    const view = productGallery({ images: ['first', 'second', 'third'], mobileCover: 'cover' });
    view.$refs = { track: { style: {}, clientWidth: 320 } };
    return view;
}

function swipe(view, dx, dy = 0) {
    const start = { clientX: 100, clientY: 100 };
    const end = { clientX: 100 + dx, clientY: 100 + dy };
    view.startSwipe({ touches: [start] });
    view.moveSwipe({ touches: [end] });
    view.finishSwipe({ touches: [], changedTouches: [end] });
}

test('mobile neighbors load after the main image even when canvas is unavailable', t => {
    const view = gallery();
    const previousDocument = globalThis.document;
    globalThis.document = { createElement: () => ({ getContext: () => null }) };
    t.after(() => {
        if (previousDocument === undefined) delete globalThis.document;
        else globalThis.document = previousDocument;
    });

    view.fitPhoto({ naturalWidth: 480, naturalHeight: 480, classList: { toggle() {} } });

    assert.deepEqual(view.adjacentSteps.map(step => view.slideUrl(step)), ['third', 'second']);
});

test('mobile neighbors wait for the cover and its fallback but remain accessible on failure', () => {
    const view = gallery();
    assert.deepEqual(view.adjacentSteps, []);
    view.photoFailed();
    assert.equal(view.slideUrl(0), 'first');
    assert.deepEqual(view.adjacentSteps, []);
    view.photoFailed();
    assert.deepEqual(view.adjacentSteps, [-1, 1]);
});

test('mobile swipes wrap around and use the original if the cover failed', () => {
    const view = gallery();
    swipe(view, 60);
    assert.deepEqual(view.adjacentSteps, [-1, 1]);
    assert.equal(view.activeIndex, 2);
    assert.equal(view.slideUrl(1), 'cover');
    view.coverAvailable = false;
    assert.equal(view.slideUrl(1), 'first');
    swipe(view, -65);
    assert.equal(view.activeIndex, 0);
});

test('vertical scrolling, short drags and desktop touch do not switch images', () => {
    const view = gallery();
    swipe(view, -50, 90);
    assert.deepEqual(view.adjacentSteps, []);
    swipe(view, -20);
    assert.equal(view.activeIndex, 0);
    assert.equal(view.$refs.track.style.transform, '');
    const desktop = gallery(false);
    swipe(desktop, -60);
    assert.equal(desktop.activeIndex, 0);
    desktop.next();
    assert.equal(desktop.activeIndex, 1);
    assert.deepEqual(desktop.adjacentSteps, []);
});

test('leaving mobile layout cancels the animation and restores navigation', () => {
    const view = gallery(true, false);
    const animation = { cancel() { this.cancelled = true; } };
    view.$refs.track.animate = () => animation;
    swipe(view, -90);
    assert.equal(view.settling, true);
    globalThis.matchMedia = () => ({ matches: false });
    view.resizeGallery();
    assert.equal(animation.cancelled, true);
    assert.equal(animation.onfinish, null);
    assert.equal(view.$refs.track.style.transform, '');
    view.next();
    assert.equal(view.activeIndex, 1);
});

function offers(hash) {
    globalThis.location = new URL('https://example.test/ru/product/a/item?currency=GEL' + hash);
    globalThis.history = { replaceState(_, __, url) { location.href = new URL(url, location).href; } };
    const events = [];
    globalThis.window = { dispatchEvent(event) { events.push(event.detail); } };
    const offer = (feed, size, price) => ({
        feed, sizes: [size], in_stock: true, price_eur: price,
        price_formatted: price * 3 + ' ₾', outbound_url: feed + '/' + size,
    });
    const view = storeOffers({
        offers: [
            { ...offer('a', '41', 50), alternatives: [offer('a', '42', 80)] },
            offer('b', '42', 60),
        ],
        allSizes: ['41', '42'], hasSizes: true, allSamePrice: false,
    });
    view.$nextTick = fn => fn();
    view.init();
    return { view, events };
}

test('preferred store, actual size link, gallery price and base price agree', () => {
    const { view, events } = offers('#size=42&store=a');
    assert.equal(view.activeOffer.outbound_url, 'a/42');
    assert.equal(view.priceSortedOffers[0].feed, 'b');
    assert.deepEqual(events[0], { size: '42', priceEur: 80, formattedPrice: '240 ₾', showFrom: false });
    view.toggleSize('42');
    assert.equal(location.hash, '');
    assert.equal(location.search, '?currency=GEL');
    assert.equal(view.activeOffer.outbound_url, 'a/41');
    assert.deepEqual(events[1], { size: null, priceEur: 50, formattedPrice: '150 ₾', showFrom: true });
    view.toggleSize('42');
    assert.equal(view.activeOffer.outbound_url, 'b/42');
    assert.equal(events[2].priceEur, 60);
});

test('a preferred store without the requested size cannot displace a matching offer', () => {
    const { view } = offers('#size=41&store=b');
    assert.equal(view.activeOffer.outbound_url, 'a/41');
    assert.equal(view.offerStatus(view.offers[1]), 'missing');
    assert.equal(offers('#size=99').view.selectedSize, null);
});
