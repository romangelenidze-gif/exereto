export function storeOffers(config) {
    return {
        ...config,
        selectedSize: null,
        preferredFeed: null,

        init() {
            const params = new URLSearchParams(location.hash.slice(1));
            const size = params.get('size');
            const store = params.get('store');
            if (size && !this.allSizes.includes(size)) return;
            if (size) {
                this.hasSizes = true;
                this.selectedSize = size;
            }
            if (store && this.offers.some(o => o.feed === store && o.in_stock)) this.preferredFeed = store;
            if (!this.selectedSize && !this.preferredFeed) return;
            this.$nextTick(() => this.notifySelection());
        },

        toggleSize(sz) {
            this.preferredFeed = null;
            this.selectedSize = (this.selectedSize === sz) ? null : sz;
            if (/^#(size|store)=/.test(location.hash)) {
                const hash = this.selectedSize ? '#size=' + encodeURIComponent(this.selectedSize) : '';
                history.replaceState(history.state, '', location.pathname + location.search + hash);
            }
            this.notifySelection();
        },

        notifySelection() {
            const active = this.activeOffer;
            window.dispatchEvent(new CustomEvent('pdp-size-changed', {
                detail: {
                    size: this.selectedSize,
                    priceEur: active ? active.price_eur : null,
                    formattedPrice: active?.price_formatted,
                    showFrom: this.showFromPrefix,
                }
            }));
        },

        offerStatus(o) {
            if (!o.in_stock) return 'out';
            if (!this.selectedSize) return 'ok';
            if (o.sizes.includes(this.selectedSize)) return 'match';
            if (o.sizes_unknown) return 'check';
            return 'missing';
        },

        offerRank(o) {
            const st = this.offerStatus(o);
            if (st === 'match' || st === 'ok') return 0;
            if (st === 'check') return 1;
            if (st === 'missing') return 2;
            return 3;
        },

        get priceSortedOffers() {
            return this.offers.map(offer => {
                if (!this.selectedSize) return offer;
                return offer.alternatives?.find(item => item.sizes.includes(this.selectedSize)) ?? offer;
            }).sort((a, b) => {
                const r = this.offerRank(a) - this.offerRank(b);
                if (r !== 0) return r;
                return a.price_eur - b.price_eur;
            });
        },

        get sortedOffers() {
            const offers = this.priceSortedOffers;
            if (!this.preferredFeed) return offers;
            const preferred = offers.find(o => o.feed === this.preferredFeed && this.offerRank(o) === 0);
            return preferred ? [preferred, ...offers.filter(o => o.feed !== preferred.feed)] : offers;
        },

        get activeOffer() {
            return this.sortedOffers[0] || this.offers[0];
        },

        get showFromPrefix() {
            return !this.selectedSize && !this.preferredFeed && !this.allSamePrice;
        },

        statusText(o) {
            const st = this.offerStatus(o);
            if (st === 'match') return this.t.size_in_stock.replace(':size', this.selectedSize);
            if (st === 'check') return this.t.size_check;
            if (st === 'missing') return this.t.size_missing.replace(':size', this.selectedSize);
            if (st === 'ok') return this.t.in_stock;
            return this.t.out_of_stock;
        }
    };
}
