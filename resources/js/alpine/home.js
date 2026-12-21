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
