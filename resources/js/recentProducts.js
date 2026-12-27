const KEY = 'exereto_recent_v1';
const MAX = 8;

const read = () => {
    try {
        const raw = window.sessionStorage.getItem(KEY);
        const parsed = raw ? JSON.parse(raw) : [];
        return Array.isArray(parsed) ? parsed.filter(i => i && i.feed && i.sku) : [];
    } catch {
        return [];
    }
};

const write = (items) => {
    try {
        window.sessionStorage.setItem(KEY, JSON.stringify(items.slice(0, MAX)));
    } catch {}
};

export const recentProducts = {
    get() {
        const lang = document.documentElement.lang || 'en';
        const prefix = ['ru', 'ka', 'el'].includes(lang) ? '/' + lang : '';
        return read().map(item => ({
            ...item,
            url: `${prefix}/product/${encodeURIComponent(item.feed)}/${encodeURIComponent(item.sku)}`,
        }));
    },
    push(product) {
        if (!product || !product.feed || !product.sku) return;
        const id = `${product.feed}:${product.sku}`;
        const filtered = read().filter(i => `${i.feed}:${i.sku}` !== id);
        filtered.unshift({
            feed: String(product.feed),
            sku: String(product.sku),
            brand: String(product.brand || ''),
            title: String(product.title || ''),
            price: String(product.price || ''),
            discount: Number(product.discount || 0),
            image: String(product.image || ''),
        });
        write(filtered);
    },
    clear() {
        try {
            window.sessionStorage.removeItem(KEY);
        } catch {}
    },
};

export function rememberCurrentProduct() {
    const data = document.getElementById('exereto-recent-product');
    if (!data) return;
    try {
        recentProducts.push(JSON.parse(data.textContent));
    } catch {}
}
