export function cardCarousel(kind) {
    const categories = kind === 'categories';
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
            let distance = categories
                ? Math.max(260, track.clientWidth * 0.72)
                : Math.max(320, track.clientWidth * 0.75);
            if (brands) {
                const [first, second] = track.children;
                if (!second) return;
                distance = (second.offsetLeft - first.offsetLeft) * 2;
            }
            track.scrollBy({ left: direction * distance, behavior: 'smooth' });
        },
        startDrag(event) {
            if (event.button !== 0) return;
            if (kind === 'products' && event.target.closest('button, input, select, textarea')) return;
            const track = this.$refs.track;
            if (!track) return;
            if (kind === 'products') event.preventDefault();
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
            const dx = (event.clientX - this.startX) * (categories ? 1.25 : 1);
            if (Math.abs(dx) > (brands ? 5 : 6)) this.dragged = true;
            if (categories && this.dragged) event.preventDefault();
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
