function autoScrollBrands(track) {
    const row = track.firstElementChild;
    const cards = [...row.children];
    if (!cards.length) return;

    const loadImage = image => {
        if (image.dataset.brandSrcset) {
            image.srcset = image.dataset.brandSrcset;
            delete image.dataset.brandSrcset;
        }
        image.src = image.dataset.brandSrc;
        delete image.dataset.brandSrc;
    };
    if (!window.IntersectionObserver || !window.ResizeObserver || !row.animate) {
        row.querySelectorAll('img[data-brand-src]').forEach(loadImage);
        return;
    }

    const images = new IntersectionObserver(entries => {
        for (const { target, isIntersecting } of entries) {
            if (!isIntersecting) continue;
            images.unobserve(target);
            loadImage(target);
        }
    }, { root: track, rootMargin: '0px 280px' });

    const band = track.parentElement;
    const reduced = matchMedia('(prefers-reduced-motion: reduce)');
    const events = new AbortController();
    const options = { signal: events.signal, passive: true };
    const speed = 20; // CSS pixels per second
    let animation, timer, copy;
    let visible = false, hovering = false, touching = false;

    function pause() {
        clearTimeout(timer);
        if (!animation) return;
        const offset = (animation.currentTime * speed / 1000) % copy.offsetLeft;
        animation.cancel();
        animation = null;
        track.scrollLeft = offset;
    }

    function play() {
        if (animation || !copy || reduced.matches || !visible || hovering || touching
            || document.hidden || band.matches(':focus-within') && band.querySelector(':focus-visible')) return;
        const distance = copy.offsetLeft;
        const start = track.scrollLeft % distance;
        track.scrollLeft = 0;
        animation = row.animate(
            [{ transform: 'translateX(0)' }, { transform: `translateX(-${distance}px)` }],
            { duration: distance * 1000 / speed, iterations: Infinity, easing: 'linear' }
        );
        animation.currentTime = start * 1000 / speed;
    }

    function resumeLater() {
        clearTimeout(timer);
        timer = setTimeout(play, 2200);
    }

    function layout() {
        pause();
        images.disconnect();
        const width = cards.at(-1).offsetLeft + cards.at(-1).offsetWidth;
        if (reduced.matches || width <= track.clientWidth) {
            while (row.children.length > cards.length) row.lastElementChild.remove();
            copy = null;
        } else if (!copy) {
            for (const card of cards) {
                const clone = card.cloneNode(true);
                clone.tabIndex = -1;
                clone.setAttribute('aria-hidden', 'true');
                row.append(clone);
                copy ??= clone;
            }
        }
        row.querySelectorAll('img[data-brand-src]').forEach(image => images.observe(image));
        play();
    }

    const visibility = new IntersectionObserver(([entry]) => {
        visible = entry.isIntersecting;
        if (visible) play();
        else pause();
    });
    const size = new ResizeObserver(layout);
    visibility.observe(track);
    size.observe(track);
    reduced.addEventListener('change', layout, options);
    document.addEventListener('visibilitychange', () => document.hidden ? pause() : play(), options);
    band.addEventListener('pointerenter', event => {
        if (event.pointerType === 'mouse') {
            hovering = true;
            pause();
        }
    }, options);
    band.addEventListener('pointerleave', () => { hovering = false; resumeLater(); }, options);
    band.addEventListener('touchstart', () => { touching = true; pause(); }, options);
    for (const type of ['touchend', 'touchcancel']) {
        band.addEventListener(type, () => { touching = false; resumeLater(); }, options);
    }
    band.addEventListener('focusin', pause, options);
    band.addEventListener('focusout', resumeLater, options);
    band.addEventListener('wheel', () => { pause(); resumeLater(); }, options);
    return () => {
        pause();
        events.abort();
        images.disconnect();
        visibility.disconnect();
        size.disconnect();
    };
}

export function cardCarousel(kind) {
    const categories = kind === 'categories';
    const brands = kind === 'brands';
    let lastDragAt = -Infinity;
    let stopScrolling;

    return {
        dragging: false,
        dragged: false,
        startX: 0,
        startScroll: 0,
        canLeft: false,
        canRight: false,
        init() {
            this.$nextTick(() => {
                if (brands) stopScrolling = autoScrollBrands(this.$refs.track);
                this.updateArrows();
            });
        },
        destroy() {
            stopScrolling?.();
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
                const [first, second] = track.firstElementChild?.children ?? track.children;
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
