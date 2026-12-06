            <!-- САЙДБАР ФИЛЬТРОВ (на десктопе — левая колонка, на мобильном — выдвижная шторка) -->
            <div class="hidden lg:block"
                 :class="{
                    'hidden': !mobileFiltersOpen,
                    'fixed inset-0 z-[9990] flex bg-white/60 backdrop-blur-md lg:static lg:bg-transparent lg:backdrop-blur-none': mobileFiltersOpen
                 }"
                 @click.self="mobileFiltersOpen = false">

                <aside class="w-full max-w-sm lg:max-w-none bg-white h-full lg:h-auto overflow-y-auto lg:overflow-visible rounded-none lg:rounded-3xl border-r lg:border border-black/[0.06] p-5 sm:p-6 space-y-6 lg:sticky lg:top-20 ml-auto lg:ml-0">
                    <div class="flex items-center justify-between">
                        <h2 class="app-text-title font-semibold">{{ __('Фильтры') }}</h2>
                        <div class="flex items-center gap-3">
                            @if($activeFiltersCount > 0)
                                <a href="{{ $resetUrl }}" class="app-text-xs text-[#0066cc] font-medium hover:underline">
                                    {{ __('Сбросить') }}
                                </a>
                            @endif
                            <button type="button"
                                    @click="mobileFiltersOpen = false"
                                    aria-label="{{ __('Закрыть') }}"
                                    class="lg:hidden apple-icon-btn">
                                <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                                </svg>
                            </button>
                        </div>
                    </div>

                    <form action="{{ $formAction }}" method="GET" x-ref="filterForm" @submit="loading = true" class="space-y-6">
                        @if($isSearchMode && $searchQuery !== '')
                            <input type="hidden" name="q" value="{{ $searchQuery }}">
                        @endif
                        @if(!empty($catalogMode))
                            <input type="hidden" name="mode" value="{{ $catalogMode }}">
                        @endif
                        @if(!empty($compareOnly))
                            <input type="hidden" name="compare" value="1">
                        @endif
                        @if(!$isSearchMode)
                            <input type="hidden" name="sub" x-ref="subInput" value="{{ $activeSubIndex ?? '' }}">
                        @endif
                        <input type="hidden" name="size" x-ref="sizeInput" value="{{ $filters['size'] ?? '' }}">
                        <input type="hidden" name="color" x-ref="colorInput" value="{{ $filters['color'] ?? '' }}">
                        <input type="hidden" name="sort" x-ref="sortInput" value="{{ $activeSort }}">

                        <!-- Цена -->
                        <div class="space-y-3 border-t border-black/[0.05] pt-4">
                            <div class="app-text-xs font-semibold uppercase tracking-wider text-[#1d1d1f]">
                                {{ __('Цена') }}, {{ $currencySymbol }}
                            </div>
                            <div class="flex items-center gap-2">
                                <input type="number" name="min_price" x-ref="minPriceInput" value="{{ $filters['min_price'] ?? '' }}"
                                       placeholder="{{ __('От') }}" min="0"
                                       class="w-full px-3 py-2 app-text-xs rounded-xl bg-[#f5f5f7] border border-transparent focus:border-[#0066cc] focus:bg-white outline-none">
                                <input type="number" name="max_price" x-ref="maxPriceInput" value="{{ $filters['max_price'] ?? '' }}"
                                       placeholder="{{ __('До') }}" min="0"
                                       class="w-full px-3 py-2 app-text-xs rounded-xl bg-[#f5f5f7] border border-transparent focus:border-[#0066cc] focus:bg-white outline-none">
                                <button type="submit" class="px-3 py-2 rounded-xl bg-[#f5f5f7] hover:bg-[#0066cc] hover:text-white transition-colors shrink-0 cursor-pointer font-semibold" title="{{ __('Применить') }}">
                                    &rsaquo;
                                </button>
                            </div>

                            <div class="space-y-1.5 app-text-sub text-sm">
                                @if($isGel)
                                    <button type="button" @click="setPresetPrice('', 150)" class="block w-full text-left py-1 hover:text-[#0066cc] cursor-pointer">{{ __('До 150 ₾') }}</button>
                                    <button type="button" @click="setPresetPrice(150, 300)" class="block w-full text-left py-1 hover:text-[#0066cc] cursor-pointer">150 – 300 ₾</button>
                                    <button type="button" @click="setPresetPrice(300, 500)" class="block w-full text-left py-1 hover:text-[#0066cc] cursor-pointer">300 – 500 ₾</button>
                                    <button type="button" @click="setPresetPrice(500, '')" class="block w-full text-left py-1 hover:text-[#0066cc] cursor-pointer">{{ __('От 500 ₾ и выше') }}</button>
                                @else
                                    <button type="button" @click="setPresetPrice('', 50)" class="block w-full text-left py-1 hover:text-[#0066cc] cursor-pointer">{{ __('До 50 €') }}</button>
                                    <button type="button" @click="setPresetPrice(50, 100)" class="block w-full text-left py-1 hover:text-[#0066cc] cursor-pointer">50 – 100 €</button>
                                    <button type="button" @click="setPresetPrice(100, 150)" class="block w-full text-left py-1 hover:text-[#0066cc] cursor-pointer">100 – 150 €</button>
                                    <button type="button" @click="setPresetPrice(150, '')" class="block w-full text-left py-1 hover:text-[#0066cc] cursor-pointer">{{ __('От 150 € и выше') }}</button>
                                @endif
                            </div>

                            <label class="flex items-center gap-2.5 pt-1 cursor-pointer app-text-sub text-sm font-medium text-red-600">
                                <input type="checkbox" name="discount" value="1" @checked(!empty($filters['discount'])) onchange="this.form.submit()"
                                       class="rounded border-zinc-300 text-[#0066cc] focus:ring-[#0066cc]">
                                <span>{{ __('Только со скидкой') }}</span>
                            </label>
                        </div>

                        <!-- Бренды (выбранные всегда закреплены наверху) -->
                        @if(!empty($facets['brands']))
                        <div class="space-y-2.5 border-t border-black/[0.05] pt-4">
                            <div class="app-text-xs font-semibold uppercase tracking-wider text-[#1d1d1f]">{{ __('Бренды') }}</div>
                            <div class="space-y-1.5 max-h-60 overflow-y-auto pr-1">
                                @foreach($facets['brands'] as $idx => $b)
                                    @php $isBrandChecked = in_array($b['name'], $filters['brands'] ?? [], true); @endphp
                                    <label x-show="showAllBrands || {{ $idx }} < 7 || {{ $isBrandChecked ? 'true' : 'false' }}" class="flex items-center justify-between gap-2 app-text-sub text-sm hover:text-[#1d1d1f] cursor-pointer py-0.5">
                                        <span class="flex items-center gap-2 truncate">
                                            <input type="checkbox" name="brands[]" value="{{ $b['name'] }}"
                                                   @checked($isBrandChecked)
                                                   onchange="this.form.submit()"
                                                   class="rounded border-zinc-300 text-[#0066cc] focus:ring-[#0066cc]">
                                            <span class="truncate">{{ $b['name'] }}</span>
                                        </span>
                                        <span class="app-text-xs text-[#6e6e73] shrink-0">{{ number_format($b['count']) }}</span>
                                    </label>
                                @endforeach
                            </div>
                            @if(count($facets['brands']) > 7)
                                <button type="button" @click="showAllBrands = !showAllBrands" class="app-text-xs font-medium text-[#0066cc] hover:underline cursor-pointer">
                                    <span x-text="showAllBrands ? '{{ __('Свернуть') }}' : '{{ __('Показать ещё') }}'"></span>
                                </button>
                            @endif
                        </div>
                        @endif

                        <!-- Магазины (выбранные всегда закреплены наверху) -->
                        @if(!empty($facets['stores']) && (count($facets['stores']) > 1 || !empty($filters['stores'])))
                        <div class="space-y-2.5 border-t border-black/[0.05] pt-4">
                            <div class="app-text-xs font-semibold uppercase tracking-wider text-[#1d1d1f]">{{ __('Магазины') }}</div>
                            <div class="space-y-1.5 max-h-60 overflow-y-auto pr-1">
                                @foreach($facets['stores'] as $sIdx => $st)
                                    @php $isStoreChecked = in_array($st['code'], $filters['stores'] ?? [], true); @endphp
                                    <label x-show="showAllStores || {{ $sIdx }} < 7 || {{ $isStoreChecked ? 'true' : 'false' }}" class="flex items-center justify-between gap-2 app-text-sub text-sm hover:text-[#1d1d1f] cursor-pointer py-0.5">
                                        <span class="flex items-center gap-2 truncate">
                                            <input type="checkbox" name="stores[]" value="{{ $st['code'] }}"
                                                   @checked($isStoreChecked)
                                                   onchange="this.form.submit()"
                                                   class="rounded border-zinc-300 text-[#0066cc] focus:ring-[#0066cc]">
                                            <span class="truncate">{{ $st['label'] }}</span>
                                        </span>
                                        <span class="app-text-xs text-[#6e6e73] shrink-0">{{ number_format($st['count']) }}</span>
                                    </label>
                                @endforeach
                            </div>
                            @if(count($facets['stores']) > 7)
                                <button type="button" @click="showAllStores = !showAllStores" class="app-text-xs font-medium text-[#0066cc] hover:underline cursor-pointer">
                                    <span x-text="showAllStores ? '{{ __('Свернуть') }}' : '{{ __('Показать ещё') }}'"></span>
                                </button>
                            @endif
                        </div>
                        @endif

                        <!-- Пол (скрыт автоматически для техники, игрушек и категорий с 1 вариантом) -->
                        @if(count($facets['genders'] ?? []) > 1 || !empty($filters['genders']))
                        <div class="space-y-2 border-t border-black/[0.05] pt-4">
                            <div class="app-text-xs font-semibold uppercase tracking-wider text-[#1d1d1f]">{{ __('Пол') }}</div>
                            @foreach($facets['genders'] as $g)
                                <label class="flex items-center justify-between app-text-sub text-sm cursor-pointer py-0.5">
                                    <span class="flex items-center gap-2">
                                        <input type="checkbox" name="genders[]" value="{{ $g['code'] }}"
                                               @checked(in_array($g['code'], $filters['genders'] ?? [], true))
                                               onchange="this.form.submit()"
                                               class="rounded border-zinc-300 text-[#0066cc] focus:ring-[#0066cc]">
                                        <span>{{ $genderLabels[$g['code']] ?? $g['code'] }}</span>
                                    </span>
                                    <span class="app-text-xs text-[#6e6e73]">{{ number_format($g['count']) }}</span>
                                </label>
                            @endforeach
                        </div>
                        @endif

                        <!-- Размеры (адаптивные, без NO SIZE, без обрезки 32/32, в естественном порядке) -->
                        @if(!empty($facets['sizes']))
                        <div class="space-y-2.5 border-t border-black/[0.05] pt-4">
                            <div class="app-text-xs font-semibold uppercase tracking-wider text-[#1d1d1f]">{{ __('Размер') }}</div>
                            <div class="flex flex-wrap gap-1.5">
                                @foreach($facets['sizes'] as $sz)
                                    @php
                                        $isSzActive = ($filters['size'] ?? '') === $sz;
                                        $szLabel = str_replace('_', '/', (string) $sz);
                                    @endphp
                                    <button type="button" @click="toggleSize(@js($sz))"
                                            class="min-w-[46px] py-1.5 px-2.5 app-text-xs font-medium rounded-full border text-center transition-all cursor-pointer whitespace-nowrap {{ $isSzActive ? 'bg-[#1d1d1f] text-white border-[#1d1d1f]' : 'bg-white text-[#1d1d1f] border-black/15 hover:border-[#0066cc]' }}">
                                        {{ $szLabel }}
                                    </button>
                                @endforeach
                            </div>
                        </div>
                        @endif

                        <!-- Цвета с цветовыми квадратиками слева -->
                        @if(!empty($facets['colors']))
                        @php
                            $resolveSwatchCss = static function (string $label): string {
                                $n = mb_strtolower(trim($label));
                                return match (true) {
                                    str_contains($n, 'multicolor') || str_contains($n, 'πολύχρωμ') => 'linear-gradient(135deg, #ef4444 0%, #eab308 50%, #3b82f6 100%)',
                                    str_contains($n, 'μαύρ') || str_contains($n, 'black') || str_contains($n, 'noir') => '#1d1d1f',
                                    str_contains($n, 'λευκ') || str_contains($n, 'άσπρ') || str_contains($n, 'white') || str_contains($n, 'blanc') => '#ffffff',
                                    str_contains($n, 'σιελ') || str_contains($n, 'light blue') || str_contains($n, 'sky') || str_contains($n, 'γαλάζ') => '#7dd3fc',
                                    str_contains($n, 'denim') => '#3b6998',
                                    str_contains($n, 'σκούρο') && str_contains($n, 'μπλε') || str_contains($n, 'navy') || str_contains($n, 'dark blue') => '#1e3a8a',
                                    str_contains($n, 'μπλε') || str_contains($n, 'blue') || str_contains($n, 'bleu') => '#2563eb',
                                    str_contains($n, 'ανθρακ') || str_contains($n, 'anthracite') || str_contains($n, 'charcoal') => '#374151',
                                    str_contains($n, 'γκρι') || str_contains($n, 'grey') || str_contains($n, 'gray') || str_contains($n, 'gris') => '#9ca3af',
                                    str_contains($n, 'μπεζ') || str_contains($n, 'beige') || str_contains($n, 'ecru') || str_contains($n, 'εκρού') || str_contains($n, 'cream') => '#e7d8c1',
                                    str_contains($n, 'taupe') => '#8b7d70',
                                    str_contains($n, 'καφέ') || str_contains($n, 'brown') || str_contains($n, 'camel') || str_contains($n, 'ταμπά') => '#78350f',
                                    str_contains($n, 'κεραμιδ') || str_contains($n, 'terracotta') || str_contains($n, 'rust') => '#c2410c',
                                    str_contains($n, 'μπορντ') || str_contains($n, 'burgundy') || str_contains($n, 'bordeaux') || str_contains($n, 'wine') => '#7f1d1d',
                                    str_contains($n, 'κόκκιν') || str_contains($n, 'red') || str_contains($n, 'rouge') => '#dc2626',
                                    str_contains($n, 'ροζ') || str_contains($n, 'pink') || str_contains($n, 'rose') => '#f472b6',
                                    str_contains($n, 'πορτοκαλ') || str_contains($n, 'orange') => '#f97316',
                                    str_contains($n, 'κίτριν') || str_contains($n, 'yellow') => '#facc15',
                                    str_contains($n, 'χακί') || str_contains($n, 'khaki') || str_contains($n, 'olive') || str_contains($n, 'λαδί') => '#4d5d33',
                                    str_contains($n, 'πράσιν') || str_contains($n, 'green') || str_contains($n, 'vert') => '#16a34a',
                                    str_contains($n, 'μωβ') || str_contains($n, 'purple') || str_contains($n, 'violet') || str_contains($n, 'λιλά') => '#7c3aed',
                                    str_contains($n, 'χρυσ') || str_contains($n, 'gold') => '#d4af37',
                                    str_contains($n, 'ασημ') || str_contains($n, 'silver') => '#cbd5e1',
                                    default => '#d4d4d8',
                                };
                            };
                        @endphp
                        <div class="space-y-2 border-t border-black/[0.05] pt-4">
                            <div class="app-text-xs font-semibold uppercase tracking-wider text-[#1d1d1f]">{{ __('Цвет') }}</div>
                            <div class="space-y-1">
                                @foreach($facets['colors'] as $colName => $colCnt)
                                    @php
                                        $isColActive = ($filters['color'] ?? '') === $colName;
                                        $swatchBg = $resolveSwatchCss((string) $colName);
                                    @endphp
                                    <button type="button" @click="toggleColor(@js($colName))"
                                            class="flex items-center justify-between gap-2.5 w-full text-left app-text-sub text-sm py-1.5 px-2.5 rounded-xl transition-colors cursor-pointer {{ $isColActive ? 'bg-[#0066cc]/10 text-[#0066cc] font-semibold' : 'hover:bg-[#f5f5f7]' }}">
                                        <span class="flex items-center gap-2.5 min-w-0">
                                            <span class="w-4 h-4 rounded-[5px] border border-black/15 shrink-0 shadow-2xs"
                                                  style="background: {{ $swatchBg }};"></span>
                                            <span class="truncate">{{ $colName }}</span>
                                        </span>
                                        <span class="app-text-xs text-[#6e6e73] shrink-0">{{ $colCnt }}</span>
                                    </button>
                                @endforeach
                            </div>
                        </div>
                        @endif

                        <div class="lg:hidden pt-2">
                            <button type="submit" class="apple-btn-primary w-full">
                                {{ __('Показать товары') }}
                            </button>
                        </div>
                    </form>
                </aside>
            </div>
