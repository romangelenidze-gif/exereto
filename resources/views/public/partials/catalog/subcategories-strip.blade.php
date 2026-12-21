                <!-- Вертикальные карточки категорий/подкатегорий с drag-скроллом и стрелками на ПК -->
                @if(!empty($subcategories))
                    <div class="relative"
                         x-data="cardCarousel('categories')"
                         @mousemove.window="moveDrag($event)"
                         @mouseup.window="endDrag()"
                         @blur.window="endDrag()"
                         @resize.window.debounce.150ms="updateArrows()"
                    >
                        <button type="button"
                                x-show="canLeft"
                                x-cloak
                                @click="scrollCards(-1)"
                                aria-label="Previous"
                                style="position: absolute; left: -12px; top: 57px; transform: translateY(-50%); width: 36px; height: 36px; border-radius: 9999px; background: rgba(255,255,255,0.96); border: 1px solid rgba(0,0,0,0.08); box-shadow: 0 4px 14px rgba(0,0,0,0.12);"
                                class="hidden lg:flex items-center justify-center z-20 text-[#1d1d1f] cursor-pointer">
                            <svg style="width: 16px; height: 16px;" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7" />
                            </svg>
                        </button>

                        <div x-ref="track"
                             @mousedown="startDrag($event)"
                             @dragstart.prevent
                             @scroll.passive="updateArrows()"
                             @click.capture="guardClick($event)"
                             style="display: flex; align-items: flex-start; gap: 12px; padding-bottom: 6px;"
                             class="-mx-4 px-4 sm:-mx-6 sm:px-6 lg:mx-0 lg:px-0 overflow-x-auto no-scrollbar cursor-grab active:cursor-grabbing select-none"
                        >
                            @foreach($subcategories as $sub)
                                @php
                                    $isSubActive = $activeSubIndex !== null && (int) $activeSubIndex === (int) $sub['index'];
                                    $rawSubImg = (string) ($sub['image'] ?? '');
                                    $chipImg = preg_match('#^https?://#i', $rawSubImg) ? \App\Services\ImageProxyService::url($rawSubImg, 'chip') : $rawSubImg;
                                @endphp
                                @if(!empty($sub['url']))
                                    <a href="{{ $sub['url'] }}"
                                       @if(!empty($sub['active'])) aria-current="page" @endif
                                       draggable="false"
                                       style="width: 100px; flex: 0 0 100px; display: flex; flex-direction: column; align-items: center; text-align: center;"
                                       class="group focus-visible:outline-none">
                                        <div style="width: 100px; height: 114px; border-radius: 16px; background-color: #f0f0f2; overflow: hidden; display: flex; align-items: center; justify-content: center; pointer-events: none;"
                                             class="transition-all duration-200 group-hover:shadow-md">
                                            @if($chipImg !== '')
                                                <img src="{{ $chipImg }}"
                                                     alt="{{ $sub['label'] }}"
                                                     width="100"
                                                     height="114"
                                                     loading="lazy"
                                                     decoding="async"
                                                     referrerpolicy="no-referrer"
                                                     draggable="false"
                                                     style="width: 100%; height: 100%; object-fit: cover; object-position: center top; mix-blend-mode: multiply;"
                                                     class="group-hover:scale-105 transition-transform duration-300">
                                            @else
                                                <span class="text-sm font-bold text-[#6e6e73]">{{ mb_substr($sub['label'], 0, 2) }}</span>
                                            @endif
                                        </div>
                                        <span style="margin-top: 7px; font-size: 12.5px; line-height: 1.25; padding: 0 2px;"
                                              class="font-medium text-[#1d1d1f] group-hover:text-[#0066cc] line-clamp-2 transition-colors">
                                            {{ $sub['label'] }}
                                        </span>
                                    </a>
                                @else
                                    <button type="button"
                                            @click="selectSub({{ (int) $sub['index'] }})"
                                            style="width: 100px; flex: 0 0 100px; display: flex; flex-direction: column; align-items: center; text-align: center; background: transparent; border: 0; padding: 0;"
                                            class="group cursor-pointer focus-visible:outline-none">
                                        <div style="width: 100px; height: 114px; border-radius: 16px; background-color: #f0f0f2; overflow: hidden; display: flex; align-items: center; justify-content: center; pointer-events: none;{{ $isSubActive ? ' box-shadow: 0 0 0 2px #1d1d1f;' : '' }}"
                                             class="transition-all duration-200 group-hover:shadow-md">
                                            @if($chipImg !== '')
                                                <img src="{{ $chipImg }}"
                                                     alt="{{ $sub['label'] }}"
                                                     width="100"
                                                     height="114"
                                                     loading="lazy"
                                                     decoding="async"
                                                     referrerpolicy="no-referrer"
                                                     draggable="false"
                                                     style="width: 100%; height: 100%; object-fit: cover; object-position: center top; mix-blend-mode: multiply;"
                                                     class="group-hover:scale-105 transition-transform duration-300">
                                            @else
                                                <span class="text-sm font-bold text-[#6e6e73]">{{ mb_substr($sub['label'], 0, 2) }}</span>
                                            @endif
                                        </div>
                                        <span style="margin-top: 7px; font-size: 12.5px; line-height: 1.25; padding: 0 2px;"
                                              class="{{ $isSubActive ? 'font-semibold text-[#1d1d1f]' : 'font-medium text-[#1d1d1f] group-hover:text-[#0066cc]' }} line-clamp-2 transition-colors">
                                            {{ $sub['label'] }}
                                        </span>
                                    </button>
                                @endif
                            @endforeach
                        </div>

                        <button type="button"
                                x-show="canRight"
                                x-cloak
                                @click="scrollCards(1)"
                                aria-label="Next"
                                style="position: absolute; right: -12px; top: 57px; transform: translateY(-50%); width: 36px; height: 36px; border-radius: 9999px; background: rgba(255,255,255,0.96); border: 1px solid rgba(0,0,0,0.08); box-shadow: 0 4px 14px rgba(0,0,0,0.12);"
                                class="hidden lg:flex items-center justify-center z-20 text-[#1d1d1f] cursor-pointer">
                            <svg style="width: 16px; height: 16px;" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7" />
                            </svg>
                        </button>
                    </div>
                @endif
