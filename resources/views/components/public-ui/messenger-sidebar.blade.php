@php
    $waPhone = preg_replace('/\D+/', '', (string) config('services.whatsapp.phone', '306900000000'));
    $tgUser = ltrim((string) config('services.telegram.username', 'buyer_greece_bot'), '@');
    $fbPage = trim((string) config('services.messenger.page', 'buyer.greece'));
    $waGreeting = __('Здравствуйте! Нужна помощь с поиском товара:');
@endphp

<div x-data="{
        collapsed: false,
        waUrl: 'https://wa.me/{{ $waPhone }}',
        init() {
            const saved = localStorage.getItem('ex_messenger_dock');
            this.collapsed = saved !== null ? saved === '1' : window.innerWidth < 1024;
            this.waUrl = 'https://wa.me/{{ $waPhone }}?text=' + encodeURIComponent(@js($waGreeting) + ' ' + window.location.href);
        },
        toggle() {
            this.collapsed = !this.collapsed;
            localStorage.setItem('ex_messenger_dock', this.collapsed ? '1' : '0');
        }
    }"
    class="print:hidden select-none"
    x-cloak>

    {{-- Развёрнутый сайдбар-док (10px от нижнего края) --}}
    <div x-show="!collapsed"
         x-transition:enter="transition ease-out duration-200 delay-75"
         x-transition:enter-start="translate-x-full opacity-0"
         x-transition:enter-end="translate-x-0 opacity-100"
         x-transition:leave="transition ease-in duration-150"
         x-transition:leave-start="translate-x-0 opacity-100"
         x-transition:leave-end="translate-x-full opacity-0"
         style="bottom: 10px;"
         class="fixed right-0 z-40 flex flex-col items-center gap-2 py-2.5 px-2 bg-white/95 backdrop-blur-md border border-r-0 border-black/[0.08] rounded-l-2xl shadow-[0_8px_30px_rgba(0,0,0,0.12)]">

        {{-- WhatsApp --}}
        <a :href="waUrl"
           href="https://wa.me/{{ $waPhone }}"
           target="_blank"
           rel="noopener noreferrer"
           aria-label="WhatsApp"
           class="group relative w-10 h-10 rounded-full bg-[#25D366] hover:bg-[#1ebe5d] text-white flex items-center justify-center shadow-sm transition-transform hover:scale-105">
            <svg class="w-5 h-5 fill-current" viewBox="0 0 24 24" aria-hidden="true">
                <path d="M.057 24l1.687-6.163c-1.041-1.804-1.588-3.849-1.587-5.946.003-6.556 5.338-11.891 11.893-11.891 3.181.001 6.167 1.24 8.413 3.488 2.245 2.248 3.481 5.236 3.48 8.414-.003 6.557-5.338 11.892-11.893 11.892-1.99-.001-3.951-.5-5.688-1.448l-6.305 1.654zm6.597-3.807c1.676.995 3.276 1.591 5.392 1.592 5.448 0 9.886-4.434 9.889-9.885.002-5.462-4.415-9.89-9.881-9.892-5.452 0-9.887 4.434-9.889 9.884-.001 2.225.651 3.891 1.746 5.634l-.999 3.648 3.742-.981zm11.387-5.464c-.074-.124-.272-.198-.57-.347-.297-.149-1.758-.868-2.031-.967-.272-.099-.47-.149-.669.149-.198.297-.768.967-.941 1.165-.173.198-.347.223-.644.074-.297-.149-1.255-.462-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.297-.347.446-.521.151-.172.2-.296.3-.495.099-.198.05-.372-.025-.521-.075-.148-.669-1.611-.916-2.206-.242-.579-.487-.501-.669-.51l-.57-.01c-.198 0-.52.074-.792.372s-1.04 1.016-1.04 2.479 1.065 2.876 1.213 3.074c.149.198 2.095 3.2 5.076 4.487.709.306 1.263.489 1.694.626.712.226 1.36.194 1.872.118.571-.085 1.758-.719 2.006-1.413.248-.695.248-1.29.173-1.414z"/>
            </svg>
            <span class="pointer-events-none hidden lg:block absolute right-full mr-3 px-2.5 py-1 rounded-lg bg-[#1d1d1f] text-white text-xs font-medium whitespace-nowrap opacity-0 translate-x-1 group-hover:opacity-100 group-hover:translate-x-0 transition-all shadow-md">
                WhatsApp
            </span>
        </a>

        {{-- Telegram --}}
        <a href="https://t.me/{{ $tgUser }}"
           target="_blank"
           rel="noopener noreferrer"
           aria-label="Telegram"
           class="group relative w-10 h-10 rounded-full bg-[#229ED9] hover:bg-[#1c8cc2] text-white flex items-center justify-center shadow-sm transition-transform hover:scale-105">
            <svg class="w-5 h-5 fill-current" viewBox="0 0 24 24" aria-hidden="true">
                <path d="M12 0c-6.627 0-12 5.373-12 12s5.373 12 12 12 12-5.373 12-12-5.373-12-12-12zm5.894 8.221l-1.97 9.28c-.145.658-.537.818-1.084.508l-3-2.21-1.446 1.394c-.14.14-.26.26-.534.26l.213-3.05 5.56-5.022c.24-.213-.054-.334-.373-.121l-6.869 4.326-2.96-.924c-.64-.203-.658-.64.135-.954l11.566-4.458c.538-.196 1.006.128.832.941z"/>
            </svg>
            <span class="pointer-events-none hidden lg:block absolute right-full mr-3 px-2.5 py-1 rounded-lg bg-[#1d1d1f] text-white text-xs font-medium whitespace-nowrap opacity-0 translate-x-1 group-hover:opacity-100 group-hover:translate-x-0 transition-all shadow-md">
                Telegram
            </span>
        </a>

        {{-- Facebook Messenger --}}
        <a href="https://m.me/{{ $fbPage }}"
           target="_blank"
           rel="noopener noreferrer"
           aria-label="Messenger"
           style="background: linear-gradient(65deg, #1b75ff 0%, #a238ff 55%, #ff5263 100%);"
           class="group relative w-10 h-10 rounded-full text-white flex items-center justify-center shadow-sm transition-transform hover:scale-105">
            <svg class="w-5 h-5 fill-current" viewBox="0 0 24 24" aria-hidden="true">
                <path d="M12 0C5.373 0 0 4.974 0 11.111c0 3.497 1.745 6.616 4.472 8.652V24l4.085-2.242c1.05.291 2.164.448 3.443.448 6.627 0 12-4.974 12-11.111C24 4.974 18.627 0 12 0zm1.191 14.963l-3.055-3.262-5.963 3.262 6.559-6.963 3.13 3.262 5.888-3.262-6.559 6.963z"/>
            </svg>
            <span class="pointer-events-none hidden lg:block absolute right-full mr-3 px-2.5 py-1 rounded-lg bg-[#1d1d1f] text-white text-xs font-medium whitespace-nowrap opacity-0 translate-x-1 group-hover:opacity-100 group-hover:translate-x-0 transition-all shadow-md">
                Messenger
            </span>
        </a>

        <div class="w-6 h-px bg-black/[0.08] my-0.5"></div>

        {{-- Кнопка свернуть --}}
        <button type="button"
                @click="toggle()"
                title="{{ __('Свернуть') }}"
                aria-label="{{ __('Свернуть') }}"
                class="w-8 h-7 rounded-lg text-[#6e6e73] hover:text-[#1d1d1f] hover:bg-black/[0.05] flex items-center justify-center transition-colors cursor-pointer">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2">
                <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/>
            </svg>
        </button>
    </div>

    {{-- Свёрнутый компактный язычок (жёстко в том же bottom: 10px) --}}
    <button type="button"
            x-show="collapsed"
            x-transition:enter="transition ease-out duration-200 delay-100"
            x-transition:enter-start="translate-x-full opacity-0"
            x-transition:enter-end="translate-x-0 opacity-100"
            x-transition:leave="transition ease-in duration-100"
            x-transition:leave-start="translate-x-0 opacity-100"
            x-transition:leave-end="translate-x-full opacity-0"
            @click="toggle()"
            title="{{ __('Связаться с нами') }}"
            aria-label="{{ __('Связаться с нами') }}"
            style="bottom: 10px;"
            class="fixed right-0 z-40 flex flex-col items-center justify-center gap-1.5 py-3 px-1.5 bg-[#1d1d1f]/90 hover:bg-[#1d1d1f] text-white backdrop-blur-md rounded-l-xl shadow-[0_6px_20px_rgba(0,0,0,0.18)] transition-colors cursor-pointer">
        <span class="w-2 h-2 rounded-full bg-[#25D366]"></span>
        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4">
            <path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7"/>
        </svg>
    </button>
</div>
