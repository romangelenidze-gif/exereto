@php
    $waPhone = preg_replace('/\D+/', '', (string) config('services.whatsapp.phone', '306900000000'));
    $tgUser = ltrim((string) config('services.telegram.username', 'buyer_greece_bot'), '@');
    $fbPage = trim((string) config('services.messenger.page', 'buyer.greece'));
    $waGreeting = __('Здравствуйте! Нужна помощь с поиском товара:');
@endphp

<div class="ex-messengers print:hidden"
     x-cloak
     x-data="{
        collapsed: window.innerWidth < 1024,
        waUrl: 'https://wa.me/{{ $waPhone }}?text=' + encodeURIComponent(@js($waGreeting) + ' ' + window.location.href),
        init() {
            try {
                const saved = localStorage.getItem('ex_messenger_dock');
                if (saved !== null) this.collapsed = saved === '1';
            } catch {}
        },
        toggle() {
            this.collapsed = !this.collapsed;
            try {
                localStorage.setItem('ex_messenger_dock', this.collapsed ? '1' : '0');
            } catch {}
        }
     }"
     :class="{ 'is-open': !collapsed }"
     @keydown.escape="if (!collapsed) { toggle(); $refs.trigger.focus() }">
    <button type="button" class="ex-messengers__toggle" x-ref="trigger"
            @click="toggle()"
            aria-controls="ex-messenger-links"
            :aria-expanded="!collapsed"
            :aria-label="collapsed ? @js(__('Связаться с нами')) : @js(__('Свернуть'))">
        <svg class="ex-messengers__chat" viewBox="0 0 24 24" fill="none" stroke="currentColor"
             stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M21 11.5a8.8 8.8 0 0 1-9 8.5 9.5 9.5 0 0 1-4.1-.94L3 21l1.48-4.78A8.1 8.1 0 0 1 3 11.5a9.02 9.02 0 0 1 18 0Z"/>
            <path d="M8.5 11.5h.01m3.49 0h.01m3.49 0h.01" stroke-width="2.25"/>
        </svg>
        <svg class="ex-messengers__close" viewBox="0 0 24 24" fill="none" stroke="currentColor"
             stroke-width="2" stroke-linecap="round" aria-hidden="true">
            <path d="m6 6 12 12M6 18 18 6"/>
        </svg>
    </button>

    <div id="ex-messenger-links" :inert="collapsed">
        <a href="https://wa.me/{{ $waPhone }}" :href="waUrl" target="_blank" rel="noopener noreferrer"
           aria-label="WhatsApp" style="--brand: #25d366; --delay: 100ms">
            <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                <path d="M.057 24l1.687-6.163c-1.041-1.804-1.588-3.849-1.587-5.946.003-6.556 5.338-11.891 11.893-11.891 3.181.001 6.167 1.24 8.413 3.488 2.245 2.248 3.481 5.236 3.48 8.414-.003 6.557-5.338 11.892-11.893 11.892-1.99-.001-3.951-.5-5.688-1.448l-6.305 1.654zm6.597-3.807c1.676.995 3.276 1.591 5.392 1.592 5.448 0 9.886-4.434 9.889-9.885.002-5.462-4.415-9.89-9.881-9.892-5.452 0-9.887 4.434-9.889 9.884-.001 2.225.651 3.891 1.746 5.634l-.999 3.648 3.742-.981zm11.387-5.464c-.074-.124-.272-.198-.57-.347-.297-.149-1.758-.868-2.031-.967-.272-.099-.47-.149-.669.149-.198.297-.768.967-.941 1.165-.173.198-.347.223-.644.074-.297-.149-1.255-.462-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.297-.347.446-.521.151-.172.2-.296.3-.495.099-.198.05-.372-.025-.521-.075-.148-.669-1.611-.916-2.206-.242-.579-.487-.501-.669-.51l-.57-.01c-.198 0-.52.074-.792.372s-1.04 1.016-1.04 2.479 1.065 2.876 1.213 3.074c.149.198 2.095 3.2 5.076 4.487.709.306 1.263.489 1.694.626.712.226 1.36.194 1.872.118.571-.085 1.758-.719 2.006-1.413.248-.695.248-1.29.173-1.414z"/>
            </svg>
        </a>
        <a href="https://t.me/{{ $tgUser }}" target="_blank" rel="noopener noreferrer"
           aria-label="Telegram" style="--brand: #229ed9; --delay: 55ms">
            <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                <path d="M12 0c-6.627 0-12 5.373-12 12s5.373 12 12 12 12-5.373 12-12-5.373-12-12-12zm5.894 8.221l-1.97 9.28c-.145.658-.537.818-1.084.508l-3-2.21-1.446 1.394c-.14.14-.26.26-.534.26l.213-3.05 5.56-5.022c.24-.213-.054-.334-.373-.121l-6.869 4.326-2.96-.924c-.64-.203-.658-.64.135-.954l11.566-4.458c.538-.196 1.006.128.832.941z"/>
            </svg>
        </a>
        <a href="https://m.me/{{ $fbPage }}" target="_blank" rel="noopener noreferrer"
           aria-label="Messenger" style="--brand: linear-gradient(45deg, #1478ff, #963aff 60%, #ff5975); --delay: 10ms">
            <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                <path d="M12 0C5.373 0 0 4.974 0 11.111c0 3.497 1.745 6.616 4.472 8.652V24l4.085-2.242c1.05.291 2.164.448 3.443.448 6.627 0 12-4.974 12-11.111C24 4.974 18.627 0 12 0zm1.191 14.963l-3.055-3.262-5.963 3.262 6.559-6.963 3.13 3.262 5.888-3.262-6.559 6.963z"/>
            </svg>
        </a>
    </div>
</div>

<style>
    .ex-messengers {
        --spring: cubic-bezier(.22, 1.16, .36, 1);
        --size: 44px;
        --gap: 6px;
        --step: calc(var(--size) + var(--gap));
        --diameter: calc(var(--step) + var(--gap) + 2px);
        position: fixed;
        z-index: 40;
        right: calc(18px + env(safe-area-inset-right, 0px));
        bottom: calc(18px + env(safe-area-inset-bottom, 0px));
        width: var(--diameter);
        height: var(--diameter);
        border: 1px solid rgba(255, 255, 255, .6);
        border-radius: 999px;
        background: rgba(255, 255, 255, .78);
        -webkit-backdrop-filter: blur(14px);
        backdrop-filter: blur(14px);
        box-shadow: 0 12px 32px -6px rgba(15, 23, 42, .16), 0 2px 6px rgba(15, 23, 42, .06);
        transition: height 240ms cubic-bezier(.4, 0, .2, 1);
    }
    .ex-messengers.is-open {
        height: calc(var(--diameter) + 3 * var(--step));
        transition: height 420ms var(--spring);
    }
    .ex-messengers :is(a, button) {
        display: grid;
        place-items: center;
        width: var(--size);
        height: var(--size);
        border-radius: 50%;
        cursor: pointer;
    }
    .ex-messengers :is(a, button):focus-visible {
        outline: 2px solid #0066cc;
        outline-offset: 2px;
    }
    .ex-messengers__toggle {
        position: absolute;
        bottom: var(--gap);
        left: var(--gap);
        color: white;
        background: linear-gradient(145deg, #334155, #0f172a);
        box-shadow: 0 3px 8px rgba(15, 23, 42, .18);
        transition: scale 200ms var(--spring);
    }
    .ex-messengers__toggle:active { scale: .94; }
    .ex-messengers__toggle::after {
        content: "";
        position: absolute;
        top: 0;
        right: 0;
        width: 12px;
        height: 12px;
        border: 2px solid white;
        border-radius: 50%;
        background: #22c55e;
    }
    .ex-messengers__toggle svg {
        position: absolute;
        width: 23px;
        height: 23px;
    }
    .ex-messengers__toggle svg, .ex-messengers__toggle::after {
        transition: opacity 160ms ease, transform 300ms var(--spring);
    }
    .ex-messengers:not(.is-open) .ex-messengers__close,
    .ex-messengers.is-open .ex-messengers__chat,
    .ex-messengers.is-open .ex-messengers__toggle::after {
        opacity: 0;
        transform: rotate(-45deg) scale(.5);
    }
    #ex-messenger-links {
        position: absolute;
        bottom: calc(var(--gap) + var(--step));
        left: var(--gap);
        display: grid;
        gap: var(--gap);
    }
    .ex-messengers a {
        position: relative;
        background: #f1f5f9;
        color: #1e293b;
        opacity: 0;
        transform: translateY(14px) scale(.82);
        transition: opacity 130ms ease, transform 160ms ease, scale 200ms var(--spring), color 160ms;
    }
    .ex-messengers.is-open a {
        opacity: 1;
        transform: none;
        transition: opacity 180ms ease var(--delay), transform 360ms var(--spring) var(--delay),
                    scale 200ms var(--spring), color 160ms;
    }
    .ex-messengers a svg {
        position: relative;
        width: 20px;
        height: 20px;
    }
    .ex-messengers a::before {
        content: "";
        position: absolute;
        inset: 0;
        background: var(--brand);
        border-radius: inherit;
        opacity: 0;
        transition: opacity 180ms;
    }
    .ex-messengers a::after {
        content: attr(aria-label);
        position: absolute;
        right: calc(100% + 15px);
        padding: 8px 13px;
        border-radius: 999px;
        color: white;
        background: #111827;
        box-shadow: 0 4px 14px rgba(15, 23, 42, .14);
        font-size: 12px;
        font-weight: 600;
        line-height: 1.3;
        pointer-events: none;
        opacity: 0;
        transform: translateX(5px);
        transition: opacity 150ms, transform 200ms var(--spring);
    }
    .ex-messengers a:is(:hover, :focus-visible) {
        color: white;
        scale: 1.08;
    }
    .ex-messengers a:is(:hover, :focus-visible)::before,
    .ex-messengers a:is(:hover, :focus-visible)::after {
        opacity: 1;
        transform: none;
    }
    @media (prefers-reduced-motion: reduce) {
        .ex-messengers, .ex-messengers *, .ex-messengers ::before, .ex-messengers ::after {
            transition: none !important;
        }
    }
</style>
