                <!-- Вертикальные карточки категорий/подкатегорий с drag-скроллом и стрелками на ПК -->
                @if(!empty($subcategories))
                    <div class="relative"
                         x-data="{
                            isDown: false,
                            moved: false,
                            lastDragAt: 0,
                            startX: 0,
                            scrollLeft: 0,
                            canLeft: false,
                            canRight: false,
                            init() {
                                this.$nextTick(() => this.updateArrows());
                            },
                            updateArrows() {
                                const el = this.$refs.strip;
                                if (!el) return;
                                this.canLeft = el.scrollLeft > 4;
                                this.canRight = el.scrollLeft + el.clientWidth < el.scrollWidth - 4;
                            },
                            scrollStep(dir) {
                                const el = this.$refs.strip;
                                if (!el) return;
                                el.scrollBy({ left: dir * Math.max(260, el.clientWidth * 0.72), behavior: 'smooth' });
                            },
                            onMouseDown(e) {
                                if (e.button !== 0) return;
                                const el = this.$refs.strip;
                                if (!el) return;
                                this.isDown = true;
                                this.moved = false;
                                this.startX = e.pageX - el.offsetLeft;
                                this.scrollLeft = el.scrollLeft;
                            },
                            onMouseMove(e) {
                                if (!this.isDown) return;
                                if (e.buttons === 0) {
                                    this.onMouseUp();
                                    return;
                                }
                                const el = this.$refs.strip;
                                if (!el) return;
                                const x = e.pageX - el.offsetLeft;
                                const walk = (x - this.startX) * 1.25;
                                if (Math.abs(walk) > 6) {
                                    this.moved = true;
                                    e.preventDefault();
                                    el.scrollLeft = this.scrollLeft - walk;
                                }
                            },
                            onMouseUp() {
                                if (!this.isDown) return;
                                this.isDown = false;
                                if (this.moved) {
                                    this.lastDragAt = Date.now();
                                    setTimeout(() => { this.moved = false; }, 120);
                                }
                            }
                         }"
                         @mousemove.window="onMouseMove($event)"
                         @mouseup.window="onMouseUp()"
                         @blur.window="onMouseUp()"
                         @resize.window.debounce.150ms="updateArrows()"
                    >
                        <button type="button"
                                x-show="canLeft"
                                x-cloak
                                @click="scrollStep(-1)"
                                aria-label="Previous"
                                class="hidden lg:flex items-center justify-center absolute -left-3 top-[56px] -translate-y-1/2 z-20 w-9 h-9 rounded-full bg-white/95 hover:bg-white text-[#1d1d1f] border border-black/[0.08] shadow-[0_4px_14px_rgba(0,0,0,0.12)] transition-all cursor-pointer">
                            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7" />
                            </svg>
                        </button>

                        <div x-ref="strip"
                             @mousedown="onMouseDown($event)"
                             @dragstart.prevent
                             @scroll.passive="updateArrows()"
                             @click.capture="if (moved || (Date.now() - lastDragAt < 180)) { $event.preventDefault(); $event.stopPropagation(); }"
                             class="-mx-4 px-4 sm:-mx-6 sm:px-6 lg:mx-0 lg:px-0 flex items-start gap-2.5 sm:gap-3 lg:gap-3.5 overflow-x-auto no-scrollbar pb-1.5 cursor-grab active:cursor-grabbing select-none"
                        >
                            @foreach($subcategories as $sub)
                                @php
                                    $isSubActive = $activeSubIndex !== null && (int) $activeSubIndex === (int) $sub['index'];
                                @endphp
                                @if(!empty($sub['url']))
                                    <a href="{{ $sub['url'] }}"
                                       draggable="false"
                                       class="group flex flex-col items-center w-[90px] sm:w-[100px] lg:w-[106px] shrink-0 text-center focus-visible:outline-none">
                                        <div class="w-full aspect-[7/8] rounded-2xl overflow-hidden bg-[#f0f0f2] flex items-center justify-center pointer-events-none transition-all duration-200 group-hover:shadow-[0_4px_14px_rgba(0,0,0,0.08)]">
                                            @if(!empty($sub['image']))
                                                <img src="{{ $sub['image'] }}"
                                                     alt="{{ $sub['label'] }}"
                                                     width="120"
                                                     height="138"
                                                     loading="lazy"
                                                     decoding="async"
                                                     referrerpolicy="no-referrer"
                                                     draggable="false"
                                                     class="w-full h-full object-cover object-top mix-blend-multiply group-hover:scale-[1.04] transition-transform duration-300">
                                            @else
                                                <span class="text-sm font-bold text-[#6e6e73]">{{ mb_substr($sub['label'], 0, 2) }}</span>
                                            @endif
                                        </div>
                                        <span class="mt-2 px-0.5 text-[12px] sm:text-[13px] font-medium text-[#1d1d1f] group-hover:text-[#0066cc] leading-[1.25] line-clamp-2 transition-colors">
                                            {{ $sub['label'] }}
                                        </span>
                                    </a>
                                @else
                                    <button type="button"
                                            @click="selectSub({{ (int) $sub['index'] }})"
                                            class="group flex flex-col items-center w-[90px] sm:w-[100px] lg:w-[106px] shrink-0 text-center cursor-pointer focus-visible:outline-none">
                                        <div class="w-full aspect-[7/8] rounded-2xl overflow-hidden bg-[#f0f0f2] flex items-center justify-center pointer-events-none transition-all duration-200 {{ $isSubActive ? 'ring-2 ring-[#1d1d1f] ring-offset-2 shadow-sm' : 'group-hover:shadow-[0_4px_14px_rgba(0,0,0,0.08)]' }}">
                                            @if(!empty($sub['image']))
                                                <img src="{{ $sub['image'] }}"
                                                     alt="{{ $sub['label'] }}"
                                                     width="120"
                                                     height="138"
                                                     loading="lazy"
                                                     decoding="async"
                                                     referrerpolicy="no-referrer"
                                                     draggable="false"
                                                     class="w-full h-full object-cover object-top mix-blend-multiply group-hover:scale-[1.04] transition-transform duration-300">
                                            @else
                                                <span class="text-sm font-bold text-[#6e6e73]">{{ mb_substr($sub['label'], 0, 2) }}</span>
                                            @endif
                                        </div>
                                        <span class="mt-2 px-0.5 text-[12px] sm:text-[13px] leading-[1.25] line-clamp-2 transition-colors {{ $isSubActive ? 'font-semibold text-[#1d1d1f]' : 'font-medium text-[#1d1d1f] group-hover:text-[#0066cc]' }}">
                                            {{ $sub['label'] }}
                                        </span>
                                    </button>
                                @endif
                            @endforeach
                        </div>

                        <button type="button"
                                x-show="canRight"
                                x-cloak
                                @click="scrollStep(1)"
                                aria-label="Next"
                                class="hidden lg:flex items-center justify-center absolute -right-3 top-[56px] -translate-y-1/2 z-20 w-9 h-9 rounded-full bg-white/95 hover:bg-white text-[#1d1d1f] border border-black/[0.08] shadow-[0_4px_14px_rgba(0,0,0,0.12)] transition-all cursor-pointer">
                            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7" />
                            </svg>
                        </button>
                    </div>
                @endif
