export function priceRangeFilter({
    boundMin, boundCap, hasOverflow, symbol, bars, presets,
    sliderMin, sliderMax, inputMin, inputMax,
}) {
    return {
        boundMin,
        boundCap,
        hasOverflow,
        symbol,
        bars,
        presets,
        sliderMin,
        sliderMax,
        inputMin,
        inputMax,
        origMin: inputMin,
        origMax: inputMax,
        openPresets: false,

        get hasActivePrice() {
            return this.inputMin !== '' || this.inputMax !== '';
        },
        get minPct() {
            const span = Math.max(1, this.boundCap - this.boundMin);
            return Math.max(0, Math.min(100, ((this.sliderMin - this.boundMin) / span) * 100));
        },
        get maxPct() {
            const span = Math.max(1, this.boundCap - this.boundMin);
            return Math.max(0, Math.min(100, ((this.sliderMax - this.boundMin) / span) * 100));
        },
        get minPlaceholder() {
            return this.boundMin + ' ' + this.symbol;
        },
        get maxPlaceholder() {
            return this.boundCap + (this.hasOverflow ? '+ ' : ' ') + this.symbol;
        },
        isBarActive(bar) {
            if (bar.overflow) {
                return this.sliderMax >= this.boundCap;
            }
            const bMax = bar.max !== null ? bar.max : this.boundCap;
            return bMax >= this.sliderMin && bar.min <= this.sliderMax;
        },
        onSlideMin(e) {
            let v = Math.round(Number(e.target.value));
            if (v > this.sliderMax) {
                v = this.sliderMax;
                e.target.value = String(v);
            }
            this.sliderMin = v;
            this.inputMin = v <= this.boundMin ? '' : String(v);
        },
        onSlideMax(e) {
            let v = Math.round(Number(e.target.value));
            if (v < this.sliderMin) {
                v = this.sliderMin;
                e.target.value = String(v);
            }
            this.sliderMax = v;
            this.inputMax = v >= this.boundCap ? '' : String(v);
        },
        submitForm() {
            const form = this.$el.closest('form');
            if (!form) return;
            this.$refs.minPriceInput.value = this.inputMin;
            this.$refs.maxPriceInput.value = this.inputMax;
            if (form.dataset.ajaxFilters) {
                form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
            } else if (typeof form.requestSubmit === 'function') {
                form.requestSubmit();
            } else {
                form.submit();
            }
        },
        syncAndSubmit() {
            if (this.inputMin === this.origMin && this.inputMax === this.origMax) {
                return;
            }
            this.submitForm();
        },
        applyManualInput() {
            const minNum = this.inputMin !== '' ? Math.max(0, Math.round(Number(this.inputMin))) : null;
            const maxNum = this.inputMax !== '' ? Math.max(0, Math.round(Number(this.inputMax))) : null;
            if (minNum !== null && maxNum !== null && minNum > maxNum) {
                this.inputMin = String(maxNum);
                this.inputMax = String(minNum);
            } else {
                this.inputMin = minNum !== null ? String(minNum) : '';
                this.inputMax = maxNum !== null ? String(maxNum) : '';
            }
            this.syncAndSubmit();
        },
        selectPreset(p) {
            this.inputMin = p.min !== '' ? String(p.min) : '';
            this.inputMax = p.max !== '' ? String(p.max) : '';
            this.openPresets = false;
            this.submitForm();
        },
        resetPrice() {
            this.inputMin = '';
            this.inputMax = '';
            this.sliderMin = this.boundMin;
            this.sliderMax = this.boundCap;
            this.openPresets = false;
            this.submitForm();
        }
    };
}
