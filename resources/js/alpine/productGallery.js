export function productGallery({ images, mobileCover, photoPrice, showFrom }) {
    let animation = null;

    return {
        images,
        mobileCover,
        photoPrice,
        showFrom,
        activeIndex: 0,
        coverAvailable: Boolean(mobileCover),
        loadNeighbors: false,
        darkPhoto: false,
        mobile: matchMedia('(max-width: 639px)').matches,
        settling: false,
        swipeStart: null,

        get adjacentSteps() {
            return this.mobile && this.loadNeighbors && this.images.length > 1 ? [-1, 1] : [];
        },
        photoFailed() {
            if (this.mobile && this.activeIndex === 0 && this.coverAvailable) {
                this.coverAvailable = false;
                return;
            }
            this.loadNeighbors = true;
        },
        destroy() { this.stopAnimation(); },
        stopAnimation() {
            if (animation) {
                animation.onfinish = null;
                animation.cancel();
                animation = null;
            }
        },
        resizeGallery() {
            const mobile = matchMedia('(max-width: 639px)').matches;
            if (this.mobile === mobile) return;
            this.mobile = mobile;
            this.swipeStart = null;
            this.stopAnimation();
            this.settling = false;
            if (this.$refs.track) this.$refs.track.style.transform = '';
        },
        slideIndex(step) {
            return (this.activeIndex + step + this.images.length) % this.images.length;
        },
        slideUrl(step) {
            const index = this.slideIndex(step);
            return index === 0 && this.coverAvailable ? this.mobileCover : this.images[index];
        },
        startSwipe(event) {
            if (!this.mobile || this.settling || this.images.length < 2) return;
            if (event.touches.length !== 1) return this.cancelSwipe();
            const touch = event.touches[0];
            this.swipeStart = { x: touch.clientX, y: touch.clientY, dragging: false };
        },
        moveSwipe(event) {
            const start = this.swipeStart;
            if (!start || !this.mobile) return;
            if (event.touches.length !== 1) return this.cancelSwipe();
            const dx = event.touches[0].clientX - start.x;
            const dy = event.touches[0].clientY - start.y;
            if (!start.dragging) {
                if (Math.max(Math.abs(dx), Math.abs(dy)) < 6) return;
                if (Math.abs(dx) < Math.abs(dy) * 1.4) return this.cancelSwipe();
                this.loadNeighbors = true;
                start.dragging = true;
            }
            const track = this.$refs.track;
            const width = track.clientWidth;
            track.style.transform = 'translateX(' + Math.max(-width, Math.min(width, dx)) + 'px)';
        },
        cancelSwipe() {
            if (this.swipeStart?.dragging) this.slide(0);
            this.swipeStart = null;
        },
        finishSwipe(event) {
            const start = this.swipeStart;
            this.swipeStart = null;
            if (!start || !this.mobile || event.touches.length) return;
            const touch = event.changedTouches[0];
            const dx = touch.clientX - start.x;
            const dy = touch.clientY - start.y;
            if (!start.dragging && (Math.abs(dx) < 36 || Math.abs(dx) < Math.abs(dy) * 1.4)) return;
            if (event.cancelable) event.preventDefault();
            this.slide(Math.abs(dx) < 36 ? 0 : -Math.sign(dx));
        },
        sizePhoto(img) {
            img.classList.toggle('is-portrait', img.naturalHeight > img.naturalWidth);
            img.classList.toggle('is-square', img.naturalWidth === img.naturalHeight);
        },
        fitPhoto(img) {
            this.loadNeighbors = true;
            this.sizePhoto(img);
            this.darkPhoto = false;
            if (!img.naturalWidth || !matchMedia('(max-width: 639px)').matches) return;
            const canvas = document.createElement('canvas');
            canvas.width = canvas.height = 32;
            const context = canvas.getContext('2d');
            if (!context) return;
            const scale = 32 / Math.max(img.naturalWidth, img.naturalHeight);
            const w = img.naturalWidth * scale;
            const h = img.naturalHeight * scale;
            context.fillStyle = '#f5f5f7';
            context.fillRect(0, 0, 32, 32);
            context.drawImage(img, (32-w)/2, (32-h)/2, w, h);
            try {
                const pixels = context.getImageData(22, 27, 8, 3).data;
                let light = 0;
                for (let i = 0; i < pixels.length; i += 4) {
                    light += pixels[i] * .2126 + pixels[i+1] * .7152 + pixels[i+2] * .0722;
                }
                this.darkPhoto = light / (pixels.length / 4) < 130;
            } catch (error) {
                if (error.name !== 'SecurityError') throw error;
            }
        },
        slide(step) {
            if (this.settling || this.images.length < 2) return;
            this.loadNeighbors = true;
            const track = this.$refs.track;
            const index = this.slideIndex(step);
            if (!this.mobile || matchMedia('(prefers-reduced-motion: reduce)').matches) {
                track.style.transform = '';
                this.activeIndex = index;
                return;
            }
            this.settling = true;
            animation = track.animate([
                { transform: track.style.transform || 'translateX(0)' },
                { transform: 'translateX(' + (-step * 100) + '%)' }
            ], { duration: 220, easing: 'cubic-bezier(.22,.7,.25,1)', fill: 'forwards' });
            animation.onfinish = () => {
                this.activeIndex = index;
                track.style.transform = '';
                animation.cancel();
                animation = null;
                this.settling = false;
            };
        },
        prev() { this.slide(-1) },
        next() { this.slide(1) }
    };
}
