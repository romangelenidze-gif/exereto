                <!-- Горизонтальная лента подкатегорий с реальными фото и drag-скроллингом -->
                @if(!empty($subcategories))
                    <div x-data="{
                            isDown: false,
                            startX: 0,
                            scrollLeft: 0,
                            moved: false,
                            onMouseDown(e) {
                                this.isDown = true;
                                this.moved = false;
                                this.startX = e.pageX - this.$el.offsetLeft;
                                this.scrollLeft = this.$el.scrollLeft;
                            },
                            onMouseMove(e) {
                                if (!this.isDown) return;
                                const x = e.pageX - this.$el.offsetLeft;
                                const walk = (x - this.startX) * 1.3;
                                if (Math.abs(walk) > 6) {
                                    this.moved = true;
                                    e.preventDefault();
                                    this.$el.scrollLeft = this.scrollLeft - walk;
                                }
                            },
                            onMouseUp() {
                                this.isDown = false;
                            }
                         }"
                         @mousedown="onMouseDown($event)"
                         @mousemove="onMouseMove($event)"
                         @mouseup="onMouseUp()"
                         @mouseleave="onMouseUp()"
                         @click.capture="if (moved) { $event.preventDefault(); $event.stopPropagation(); moved = false; }"
                         class="-mx-4 px-4 sm:-mx-6 sm:px-6 lg:mx-0 lg:px-0 flex items-stretch gap-2.5 sm:gap-3 overflow-x-auto no-scrollbar pb-1 cursor-grab active:cursor-grabbing select-none"
                    >
                        @foreach($subcategories as $sub)
                            @php $isSubActive = $activeSubIndex !== null && (int) $activeSubIndex === (int) $sub['index']; @endphp
                            @if(!empty($sub['url']))
                                <a href="{{ $sub['url'] }}"
                                   draggable="false"
                                   class="inline-flex items-center gap-2.5 pl-1.5 pr-3.5 py-1.5 shrink-0 rounded-2xl bg-white border border-black/[0.08] hover:border-[#0066cc]/45 hover:bg-[#f8fbff] transition-all text-left">
                                    <div class="w-11 h-11 sm:w-12 sm:h-12 shrink-0 flex items-center justify-center overflow-hidden rounded-xl bg-[#f5f5f7] p-0.5 pointer-events-none">
                                        @if(!empty($sub['image']))
                                            <img src="{{ $sub['image'] }}"
                                                 alt="{{ $sub['label'] }}"
                                                 width="48"
                                                 height="48"
                                                 loading="lazy"
                                                 decoding="async"
                                                 draggable="false"
                                                 class="w-full h-full object-contain mix-blend-multiply scale-105">
                                        @else
                                            <span class="app-text-xs font-bold text-[#6e6e73]">{{ mb_substr($sub['label'], 0, 2) }}</span>
                                        @endif
                                    </div>
                                    <span class="text-[13px] sm:text-sm font-medium text-[#1d1d1f] leading-tight whitespace-nowrap">
                                        {{ $sub['label'] }}
                                    </span>
                                </a>
                            @else
                                <button type="button"
                                        @click="selectSub({{ (int) $sub['index'] }})"
                                        class="flex flex-col items-center justify-between w-24 sm:w-28 shrink-0 p-2.5 rounded-2xl border transition-all cursor-pointer text-center {{ $isSubActive ? 'bg-white border-[#0066cc] ring-2 ring-[#0066cc]/20 shadow-sm' : 'bg-white border-black/[0.06] hover:border-black/20' }}">
                                    <div class="w-14 h-14 sm:w-16 sm:h-16 flex items-center justify-center overflow-hidden rounded-xl bg-[#f5f5f7] p-1 mb-2 pointer-events-none">
                                        @if(!empty($sub['image']))
                                            <img src="{{ $sub['image'] }}" alt="{{ $sub['label'] }}" width="64" height="64" loading="lazy" draggable="false" class="w-full h-full object-contain mix-blend-multiply">
                                        @else
                                            <span class="app-text-xs font-bold text-[#6e6e73]">{{ mb_substr($sub['label'], 0, 2) }}</span>
                                        @endif
                                    </div>
                                    <span class="app-text-xs font-medium text-[#1d1d1f] line-clamp-2 leading-tight">
                                        {{ $sub['label'] }}
                                    </span>
                                </button>
                            @endif
                        @endforeach
                    </div>
                @endif
