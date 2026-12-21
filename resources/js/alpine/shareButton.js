export function shareButton({ url, title, text }) {
    return {
        open: false,
        copied: false,
        messengerCopied: false,
        url,
        title,
        text,
        async trigger() {
            const isTouch = window.matchMedia && window.matchMedia('(pointer: coarse)').matches;
            if (isTouch && navigator.share) {
                try {
                    await navigator.share({ title: this.title, text: this.text, url: this.url });
                    return;
                } catch (e) {
                    if (e && e.name === 'AbortError') return;
                }
            }
            this.open = !this.open;
        },
        async writeClipboard(value) {
            if (navigator.clipboard && window.isSecureContext) {
                await navigator.clipboard.writeText(value);
                return;
            }
            const ta = document.createElement('textarea');
            ta.value = value;
            ta.style.position = 'fixed';
            ta.style.opacity = '0';
            document.body.appendChild(ta);
            try {
                ta.select();
                if (!document.execCommand('copy')) throw new Error('Copy failed');
            } finally {
                document.body.removeChild(ta);
            }
        },
        async copyLink() {
            try {
                await this.writeClipboard(this.url);
                this.copied = true;
                setTimeout(() => {
                    this.copied = false;
                    this.open = false;
                }, 1600);
            } catch (e) {}
        },
        async openMessengerFallback() {
            try {
                await this.writeClipboard(this.url);
                this.messengerCopied = true;
                setTimeout(() => {
                    this.messengerCopied = false;
                    this.open = false;
                }, 2200);
            } catch (e) {}
            window.open('https://www.messenger.com/', '_blank', 'noopener,noreferrer');
        }
    };
}
