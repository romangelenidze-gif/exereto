@foreach(($blocks ?? []) as $blockIndex => $block)
    @if(!empty($block['products']))
        @php
            $layout = $block['layout'] ?? 'grid';
            $isStripDesktop = $layout === 'strip';
            $isMobileStrip = in_array($layout, ['strip', 'grid_mobile_strip'], true);
            $isTop = (bool) ($isTopSlice ?? false);
            $ctaText = (string) ($block['cta'] ?? '');
            if (($block['key'] ?? '') === 'trending') {
                $ctaText = trim((string) preg_replace('/\s*\([^)]*\)/u', '', $ctaText));
            }
        @endphp

        <section class="max-w-[1680px] mx-auto px-4 sm:px-6 lg:px-8 space-y-3.5 lg:space-y-5">
            <div class="flex items-end justify-between gap-4">
                <div>
                    <h2 class="text-[20px] sm:text-[24px] lg:text-[26px] font-bold tracking-tight text-[#1d1d1f]">
                        {{ $block['title'] }}
                    </h2>
                    <p class="hidden sm:block apple-section-subtitle mt-0.5">{{ $block['subtitle'] }}</p>
                </div>
                <a href="{{ $block['url'] }}"
                   @click="loading = true"
                   class="home-section-link shrink-0">
                    <span>{{ $ctaText }}</span>
                    <span aria-hidden="true">&rarr;</span>
                </a>
            </div>

            @if($isStripDesktop)
                @php
                    $bannerPath = 'images/home-banners/sections/'.($block['key'] ?? '');
                    $banner = $bannerPath.'.webp';
                    $mobileBanner = $bannerPath.'-mobile.webp';
                    $hasBanner = \Illuminate\Support\Facades\File::isFile(public_path($banner));
                    $hasMobileBanner = $hasBanner && \Illuminate\Support\Facades\File::isFile(public_path($mobileBanner));
                @endphp
                <div class="relative -mx-4 sm:-mx-6 lg:mx-0"
                     x-data="{
                        dragging: false, dragged: false, lastDragAt: 0, startX: 0, startScroll: 0, canLeft: false, canRight: false,
                        init() { this.$nextTick(() => this.updateArrows()); },
                        updateArrows() { const el = this.$refs.track; if (!el) return; this.canLeft = el.scrollLeft > 4; this.canRight = el.scrollLeft + el.clientWidth < el.scrollWidth - 4; },
                        scrollCards(dir) { const el = this.$refs.track; if (!el) return; el.scrollBy({ left: dir * Math.max(320, el.clientWidth * 0.75), behavior: 'smooth' }); },
                        startDrag(e) { if (e.button !== 0) return; if (e.target && e.target.closest('button, input, select, textarea')) return; const el = this.$refs.track; if (!el) return; e.preventDefault(); this.dragging = true; this.dragged = false; this.startX = e.clientX; this.startScroll = el.scrollLeft; },
                        moveDrag(e) { if (!this.dragging) return; if (e.buttons === 0) { this.endDrag(); return; } const el = this.$refs.track; if (!el) return; const dx = e.clientX - this.startX; if (Math.abs(dx) > 6) this.dragged = true; if (this.dragged) el.scrollLeft = this.startScroll - dx; },
                        endDrag() { if (!this.dragging) return; this.dragging = false; if (this.dragged) { this.lastDragAt = Date.now(); setTimeout(() => { this.dragged = false; }, 120); } }
                     }"
                     @mousemove.window="moveDrag($event)"
                     @mouseup.window="endDrag()"
                     @blur.window="endDrag()"
                     @resize.window.debounce.150ms="updateArrows()">
                    <button type="button" x-show="canLeft" x-cloak @click="scrollCards(-1)" aria-label="Previous" class="home-brands-nav home-brands-nav--left hidden lg:flex">
                        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7"/></svg>
                    </button>
                    <div x-ref="track" @mousedown="startDrag($event)" @dragstart.prevent @click.capture="if (dragged || (Date.now() - lastDragAt < 180)) { $event.preventDefault(); $event.stopPropagation(); }" @scroll.passive="updateArrows()" :class="{ 'is-dragging': dragging && dragged }" class="home-showcase-track">
                        @if($hasBanner)
                            <div @class(['home-showcase-card-slot relative', 'hidden lg:block' => !$hasMobileBanner])>
                                <a href="{{ $block['url'] }}" @click="loading = true"
                                   class="absolute inset-0 overflow-hidden rounded-2xl"
                                   aria-label="{{ $block['title'] }} — {{ $ctaText }}">
                                    <picture>
                                        @if($hasMobileBanner)
                                            <source media="(max-width: 1023px)" srcset="{{ asset($mobileBanner) }}">
                                        @endif
                                        <img src="{{ asset($banner) }}" alt="" draggable="false"
                                             loading="lazy" decoding="async" class="w-full h-full object-cover">
                                    </picture>
                                </a>
                            </div>
                        @endif
                        @foreach($block['products'] as $index => $product)
                            <div class="home-showcase-card-slot">
                                <x-public-ui.product-card :product="$product" :is-first="$isTop && $blockIndex === 0 && $index === 0" />
                            </div>
                        @endforeach
                    </div>
                    <button type="button" x-show="canRight" x-cloak @click="scrollCards(1)" aria-label="Next" class="home-brands-nav home-brands-nav--right hidden lg:flex">
                        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
                    </button>
                </div>
            @elseif($isMobileStrip)
                <div class="home-showcase-mobile-strip -mx-4 px-4 sm:-mx-6 sm:px-6 lg:mx-0 lg:px-0 lg:grid lg:grid-cols-6 lg:gap-4">
                    @foreach($block['products'] as $index => $product)
                        <div class="home-showcase-mobile-slot">
                            <x-public-ui.product-card :product="$product" :is-first="$isTop && $blockIndex === 0 && $index === 0" />
                        </div>
                    @endforeach
                </div>
            @else
                <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-2.5 sm:gap-3.5 lg:gap-4">
                    @foreach($block['products'] as $index => $product)
                        <x-public-ui.product-card :product="$product" :is-first="$isTop && $blockIndex === 0 && $index === 0" />
                    @endforeach
                </div>
            @endif

            <div class="lg:hidden pt-1">
                <a href="{{ $block['url'] }}" @click="loading = true" class="flex items-center justify-center gap-2 w-full py-3 rounded-2xl bg-white border border-black/[0.1] text-[14px] font-semibold text-[#1d1d1f] active:bg-[#f0f7ff]">
                    <span>{{ $ctaText }}</span>
                    <span aria-hidden="true">&rarr;</span>
                </a>
            </div>
        </section>
    @endif
@endforeach
