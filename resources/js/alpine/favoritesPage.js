export function favoritesPage({ isAuth, items, fromTemplate, resolveUrl }) {
    return {
        isAuth,
        items,
        loading: false,
        fromTemplate,

        async init() {
            if (this.isAuth) {
                if (this.$store.fav && Array.isArray(this.$store.fav.lastSyncedItems)) {
                    this.items = this.$store.fav.lastSyncedItems;
                    this.loading = false;
                    return;
                }
                if (this.$store.fav && (this.$store.fav.syncing || this.$store.fav.getGuestItems().length > 0)) {
                    this.loading = true;
                }
                return;
            }

            const raw = (this.$store.fav && this.$store.fav.getGuestItems()) || [];
            if (!raw.length) {
                this.items = [];
                this.loading = false;
                return;
            }

            this.loading = true;
            try {
                const meta = document.querySelector('meta[name=csrf-token]');
                const res = await fetch(resolveUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': meta ? meta.getAttribute('content') : '',
                    },
                    body: JSON.stringify({ items: raw }),
                });
                if (res.ok) {
                    const data = await res.json();
                    this.items = Array.isArray(data.items) ? data.items : [];
                }
            } catch (e) {}
            this.loading = false;
        },

        activeOffer(item) {
            if (item.selected_size != null && item.selected_size !== '') {
                return item.size_pricing?.[item.selected_size] || {
                    price_eur: null,
                    price_formatted: item.current_price_formatted,
                    offers_count: 0,
                    discount_percent: 0,
                };
            }
            return item.any_pricing || {
                price_eur: item.current_price_eur || 0,
                price_formatted: item.current_price_formatted || '',
                old_price_formatted: item.old_price_formatted || null,
                discount_percent: item.discount_percent || 0,
                offers_count: item.offers_count || 1,
                show_from: (item.offers_count || 1) > 1,
                multi_store_label: '',
                merchant_name: item.merchant_name || '',
                detail_url: item.detail_url || '#',
            };
        },

        formatDisplayPrice(offer) {
            if (!offer) return '';
            return offer.show_from
                ? this.fromTemplate.replace(':price', offer.price_formatted || '')
                : (offer.price_formatted || '');
        },

        async removeItem(item) {
            const store = this.$store.fav;
            if (!store || !store.has(item.price_key) || store.busy[item.price_key]) return;
            const offer = this.activeOffer(item);
            await store.toggleFavorite(item.price_key, item.feed, item.sku, offer.price_eur, item.selected_size);
            if (!store.has(item.price_key)) {
                this.items = this.items.filter(x => x.price_key !== item.price_key);
            }
        },

        openAlertModal(item) {
            const offer = this.activeOffer(item);
            if (!this.isAuth) {
                if (this.$store.fav) {
                    this.$store.fav.toggleAlert(
                        item.price_key,
                        item.feed,
                        item.sku,
                        offer ? offer.price_eur : item.current_price_eur,
                        item.selected_size
                    );
                }
                return;
            }
            window.dispatchEvent(new CustomEvent('ex-open-fav-alert', { detail: { item } }));
        }
    };
}
