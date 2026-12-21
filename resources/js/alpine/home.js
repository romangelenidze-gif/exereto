export function homeCarousel(kind) {
    const brands = kind === 'brands';
    let lastDragAt = -Infinity;

    return {
        dragging: false,
        dragged: false,
        startX: 0,
        startScroll: 0,
        canLeft: false,
        canRight: false,
        init() {
            this.$nextTick(() => this.updateArrows());
        },
        updateArrows() {
            const track = this.$refs.track;
            if (!track) return;
            this.canLeft = track.scrollLeft > 4;
            this.canRight = track.scrollLeft + track.clientWidth < track.scrollWidth - 4;
        },
        scrollCards(direction) {
            const track = this.$refs.track;
            if (!track) return;
            let distance = Math.max(320, track.clientWidth * 0.75);
            if (brands) {
                const [first, second] = track.children;
                if (!second) return;
                distance = (second.offsetLeft - first.offsetLeft) * 2;
            }
            track.scrollBy({ left: direction * distance, behavior: 'smooth' });
        },
        startDrag(event) {
            if (event.button !== 0) return;
            if (!brands && event.target.closest('button, input, select, textarea')) return;
            const track = this.$refs.track;
            if (!track) return;
            if (!brands) event.preventDefault();
            this.dragging = true;
            this.dragged = false;
            this.startX = event.clientX;
            this.startScroll = track.scrollLeft;
        },
        moveDrag(event) {
            if (!this.dragging) return;
            if (!(event.buttons & 1)) return this.endDrag();
            const track = this.$refs.track;
            if (!track) return;
            const dx = event.clientX - this.startX;
            if (Math.abs(dx) > (brands ? 5 : 6)) this.dragged = true;
            if (this.dragged) track.scrollLeft = this.startScroll - dx;
        },
        endDrag() {
            if (!this.dragging) return;
            if (this.dragged) lastDragAt = performance.now();
            this.dragging = false;
            this.dragged = false;
        },
        guardClick(event) {
            if (event.detail === 0) return;
            if (this.dragged || performance.now() - lastDragAt < 180) {
                event.preventDefault();
                event.stopPropagation();
            }
        },
    };
}

export function homeSections(url) {
    let observer;
    const controller = new AbortController();

    return {
        html: '',
        loaded: false,
        loadingBlocks: false,
        init() {
            if (!window.IntersectionObserver) return this.load();
            observer = new IntersectionObserver(entries => {
                if (!entries.some(entry => entry.isIntersecting)) return;
                observer.disconnect();
                this.load();
            }, { rootMargin: '500px 0px' });
            observer.observe(this.$el);
        },
        async load() {
            if (this.loaded || this.loadingBlocks || controller.signal.aborted) return;
            this.loadingBlocks = true;
            try {
                const response = await fetch(url, {
                    headers: { Accept: 'text/html' },
                    credentials: 'same-origin',
                    signal: controller.signal,
                });
                const html = response.ok ? await response.text() : '';
                if (!controller.signal.aborted) this.html = html;
            } catch {
                this.html = '';
            } finally {
                this.loaded = true;
                this.loadingBlocks = false;
            }
        },
        destroy() {
            observer?.disconnect();
            controller.abort();
        },
    };
}
