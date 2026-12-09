const SPARKS = [
    ['4px', '0px', '-22px', '#f43f5e'],
    ['3.5px', '16px', '-16px', '#fb923c'],
    ['4px', '22px', '0px', '#facc15'],
    ['3.5px', '15px', '16px', '#ec4899'],
    ['4px', '0px', '22px', '#fb7185'],
    ['3.5px', '-16px', '15px', '#38bdf8'],
    ['4px', '-22px', '0px', '#fb923c'],
    ['3.5px', '-15px', '-16px', '#facc15'],
];

document.addEventListener('alpine:init', () => {
    window.Alpine.data('favBtn', (pk, feed = '', sku = '', price = 0, listenSize = false) => ({
        pk,
        feed,
        sku,
        price,
        selectedSize: null,
        listenSize,
        bursting: false,
        burstTimer: null,
        get active() {
            return Boolean(this.$store.fav && this.$store.fav.has(this.pk));
        },
        onSize(detail) {
            if (!this.listenSize || !detail) return;
            this.selectedSize = detail.size || null;
            if (detail.priceEur) this.price = detail.priceEur;
        },
        onTap(el) {
            if (!this.$store.fav) return;
            const willActivate = !this.active;
            this.$store.fav.toggleFavorite(this.pk, this.feed, this.sku, this.price, this.selectedSize);
            if (!willActivate) return;

            this.bursting = false;
            clearTimeout(this.burstTimer);
            el?.querySelectorAll('.ex-fav-fx').forEach((n) => n.remove());

            this.$nextTick(() => {
                this.bursting = true;
                if (el) {
                    const fx = document.createElement('span');
                    fx.className = 'ex-fav-fx pointer-events-none absolute inset-0 overflow-visible';
                    fx.setAttribute('aria-hidden', 'true');

                    const ring = document.createElement('span');
                    ring.className = 'pointer-events-none absolute inset-0 rounded-full border-2 border-rose-400/70 ex-heart-ring';
                    fx.appendChild(ring);

                    for (const [sz, tx, ty, bg] of SPARKS) {
                        const sp = document.createElement('span');
                        sp.className = 'ex-spark';
                        sp.style.width = sz;
                        sp.style.height = sz;
                        sp.style.setProperty('--tx', tx);
                        sp.style.setProperty('--ty', ty);
                        sp.style.background = bg;
                        fx.appendChild(sp);
                    }
                    el.appendChild(fx);
                    this.burstTimer = setTimeout(() => {
                        this.bursting = false;
                        fx.remove();
                    }, 560);
                } else {
                    this.burstTimer = setTimeout(() => {
                        this.bursting = false;
                    }, 560);
                }
            });
        },
    }));
});
