@props([
    'url',
    'title',
    'text' => '',
])

@php
    $shareUrl = (string) $url;
    $shareTitle = trim((string) $title);
    $shareText = trim((string) ($text !== '' ? $text : $shareTitle));
    $whatsappHref = 'https://wa.me/?text=' . rawurlencode($shareText . ' ' . $shareUrl);
    $telegramHref = 'https://t.me/share/url?url=' . rawurlencode($shareUrl) . '&text=' . rawurlencode($shareText);
    $viberHref = 'viber://forward?text=' . rawurlencode($shareText . ' ' . $shareUrl);
    $fbAppId = trim((string) config('services.facebook.app_id', ''));
    $messengerHref = $fbAppId !== ''
        ? 'https://www.facebook.com/dialog/send?' . http_build_query([
            'app_id' => $fbAppId,
            'link' => $shareUrl,
            'redirect_uri' => $shareUrl,
        ])
        : null;
@endphp

<div class="relative"
     x-data="{
         open: false,
         copied: false,
         messengerCopied: false,
         url: @js($shareUrl),
         title: @js($shareTitle),
         text: @js($shareText),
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
             ta.select();
             document.execCommand('copy');
             document.body.removeChild(ta);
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
     }"
     @click.outside="open = false"
     @keydown.escape.window="open = false">

    <button type="button"
            @click.stop="trigger()"
            :aria-expanded="open.toString()"
            aria-label="{{ __('Поделиться') }}"
            title="{{ __('Поделиться') }}"
            class="w-9 h-9 sm:w-10 sm:h-10 rounded-full bg-white text-zinc-700 hover:text-zinc-950 border border-black/[0.09] shadow-[0_2px_8px_rgba(0,0,0,0.07)] hover:shadow-[0_4px_12px_rgba(0,0,0,0.11)] flex items-center justify-center transition-all cursor-pointer">
        <svg class="w-[18px] h-[18px]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.9" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M7.217 10.907a2.25 2.25 0 1 0 0 2.186m0-2.186c.18.324.283.696.283 1.093s-.103.77-.283 1.093m0-2.186 9.566-5.314m-9.566 7.5 9.566 5.314m0 0a2.25 2.25 0 1 0 3.935 2.186 2.25 2.25 0 0 0-3.935-2.186Zm0-12.814a2.25 2.25 0 1 0 3.933-2.185 2.25 2.25 0 0 0-3.933 2.185Z" />
        </svg>
    </button>

    <div x-show="open"
         x-cloak
         x-transition:enter="transition ease-out duration-150"
         x-transition:enter-start="opacity-0 scale-95"
         x-transition:enter-end="opacity-100 scale-100"
         x-transition:leave="transition ease-in duration-100"
         x-transition:leave-start="opacity-100 scale-100"
         x-transition:leave-end="opacity-0 scale-95"
         @click.stop
         class="absolute right-0 mt-2 w-56 rounded-2xl bg-white border border-black/[0.08] shadow-[0_12px_32px_rgba(0,0,0,0.12)] p-1.5 z-40 text-left">

        <button type="button"
                @click="copyLink()"
                class="w-full flex items-center gap-2.5 px-3 py-2 rounded-xl text-[13px] font-medium text-zinc-800 hover:bg-[#f5f5f7] transition-colors cursor-pointer">
            <template x-if="!copied">
                <svg class="w-4 h-4 text-zinc-500 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M13.19 8.688a4.5 4.5 0 0 1 1.242 7.244l-4.5 4.5a4.5 4.5 0 0 1-6.364-6.364l1.757-1.757m13.35-.622 1.757-1.757a4.5 4.5 0 0 0-6.364-6.364l-4.5 4.5a4.5 4.5 0 0 0 1.242 7.244" />
                </svg>
            </template>
            <template x-if="copied">
                <svg class="w-4 h-4 text-emerald-600 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />
                </svg>
            </template>
            <span x-text="copied ? @js(__('Ссылка скопирована')) : @js(__('Скопировать ссылку'))"
                  :class="copied ? 'text-emerald-700' : ''"></span>
        </button>

        <div class="my-1 border-t border-black/[0.06]"></div>

        <a href="{{ $whatsappHref }}"
           target="_blank"
           rel="noopener noreferrer"
           @click="open = false"
           class="w-full flex items-center gap-2.5 px-3 py-2 rounded-xl text-[13px] font-medium text-zinc-800 hover:bg-[#f5f5f7] transition-colors">
            <span class="w-4 h-4 rounded-full bg-[#25D366] text-white text-[10px] font-bold flex items-center justify-center shrink-0">W</span>
            <span>WhatsApp</span>
        </a>

        @if($messengerHref)
            <a href="{{ $messengerHref }}"
               target="_blank"
               rel="noopener noreferrer"
               @click="open = false"
               class="w-full flex items-center gap-2.5 px-3 py-2 rounded-xl text-[13px] font-medium text-zinc-800 hover:bg-[#f5f5f7] transition-colors">
                <span class="w-4 h-4 rounded-full bg-[#0084FF] text-white text-[10px] font-bold flex items-center justify-center shrink-0">M</span>
                <span>Messenger</span>
            </a>
        @else
            <button type="button"
                    @click="openMessengerFallback()"
                    class="w-full flex items-center gap-2.5 px-3 py-2 rounded-xl text-[13px] font-medium text-zinc-800 hover:bg-[#f5f5f7] transition-colors cursor-pointer text-left">
                <span class="w-4 h-4 rounded-full bg-[#0084FF] text-white text-[10px] font-bold flex items-center justify-center shrink-0">M</span>
                <span x-text="messengerCopied ? @js(__('Вставьте ссылку в Messenger')) : 'Messenger'"
                      :class="messengerCopied ? 'text-emerald-700 text-[12px]' : ''"></span>
            </button>
        @endif

        <a href="{{ $telegramHref }}"
           target="_blank"
           rel="noopener noreferrer"
           @click="open = false"
           class="w-full flex items-center gap-2.5 px-3 py-2 rounded-xl text-[13px] font-medium text-zinc-800 hover:bg-[#f5f5f7] transition-colors">
            <span class="w-4 h-4 rounded-full bg-[#229ED9] text-white text-[10px] font-bold flex items-center justify-center shrink-0">T</span>
            <span>Telegram</span>
        </a>

        <a href="{{ $viberHref }}"
           target="_blank"
           rel="noopener noreferrer"
           @click="open = false"
           class="w-full flex items-center gap-2.5 px-3 py-2 rounded-xl text-[13px] font-medium text-zinc-800 hover:bg-[#f5f5f7] transition-colors">
            <span class="w-4 h-4 rounded-full bg-[#7360F2] text-white text-[10px] font-bold flex items-center justify-center shrink-0">V</span>
            <span>Viber</span>
        </a>
    </div>
</div>
