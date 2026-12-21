import assert from 'node:assert/strict';
import { registerHooks } from 'node:module';
import test from 'node:test';

test('storefront startup syncs guest favorites once after login', async t => {
    const config = { isAuth: true, syncUrl: '/favorites/sync' };
    const items = [{ k: 'shop:123' }];
    const storage = new Map([['exereto_favorites_v1', JSON.stringify(items)]]);
    globalThis.localStorage = storage;
    storage.getItem = key => storage.get(key);
    storage.removeItem = key => storage.delete(key);
    globalThis.window = new EventTarget();
    globalThis.history = { state: null };
    globalThis.Element = class {};
    window.Element = Element;
    globalThis.MutationObserver = class { observe() {} };
    globalThis.document = Object.assign(new EventTarget(), {
        body: {},
        createElement: () => ({}),
        querySelectorAll: () => [],
        querySelector: () => null,
        getElementById: id => id === 'exereto-fav-config' ? { textContent: JSON.stringify(config) } : null,
    });
    const request = t.mock.method(globalThis, 'fetch', async () => ({
        ok: true, json: async () => ({ state: { favorites: ['shop:123'] } }),
    }));

    // Match Vite's extensionless imports and Alpine's browser entry without a build step.
    const hooks = registerHooks({
        resolve(specifier, context, next) {
            if (specifier.endsWith('.css')) return { shortCircuit: true, url: 'data:text/javascript,' };
            if (specifier === 'alpinejs') return next('alpinejs/dist/module.esm.js', context);
            if (specifier.startsWith('./') && !specifier.endsWith('.js')) specifier += '.js';
            return next(specifier, context);
        },
    });
    t.after(() => hooks.deregister());
    await import('../../resources/js/app.js');
    await new Promise(done => setImmediate(done));

    assert.equal(request.mock.callCount(), 1);
    const [url, options] = request.mock.calls[0].arguments;
    assert.equal(url, config.syncUrl);
    assert.deepEqual(JSON.parse(options.body).items, items);
    assert.deepEqual(window.Alpine.store('fav').favorites, ['shop:123']);
    assert.equal(storage.has('exereto_favorites_v1'), false);
});
