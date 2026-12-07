            <!-- САЙДБАР ФИЛЬТРОВ (на десктопе — левая колонка, на мобильном — выдвижная шторка) -->
            <div class="hidden lg:block"
                 :class="{
                    'hidden': !mobileFiltersOpen,
                    'fixed inset-0 z-[9990] flex bg-white/60 backdrop-blur-md lg:static lg:bg-transparent lg:backdrop-blur-none': mobileFiltersOpen
                 }"
                 @click.self="mobileFiltersOpen = false">

                <aside id="catalog-sidebar-slot" data-scroll-key="aside" class="w-full max-w-sm lg:max-w-none bg-white h-full lg:h-auto overflow-y-auto lg:overflow-visible rounded-none lg:rounded-3xl border-r lg:border border-black/[0.06] p-5 sm:p-6 space-y-6 lg:sticky lg:top-20 ml-auto lg:ml-0">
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

                    <form action="{{ $formAction }}" method="GET" x-ref="filterForm" @submit.prevent="submitFilters()" class="space-y-6">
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
                        <x-public-ui.price-range-filter :price-range="$facets['price_range'] ?? null" :filters="$filters" />

                        <!-- Контекстные фильтры категории (тип обуви, особенности, концентрация, память и т.д.) -->
                        @if(!empty($facets['context_groups']))
                            @foreach($facets['context_groups'] as $cGroup)
                                @php
                                    $gKey = (string) ($cGroup['group'] ?? '');
                                    $gOpts = (array) ($cGroup['options'] ?? []);
                                @endphp
                                @if($gKey !== '' && !empty($gOpts))
                                <div class="space-y-2.5 border-t border-black/[0.05] pt-4">
                                    <div class="app-text-xs font-semibold uppercase tracking-wider text-[#1d1d1f]">
                                        {{ \App\Services\Catalog\ContextualFilterTaxonomy::groupLabel($gKey) }}
                                    </div>
                                    <div class="space-y-1.5 max-h-64 overflow-y-auto pr-1" data-scroll-key="ctx-{{ $gKey }}">
                                        @foreach($gOpts as $tIdx => $opt)
                                            @php
                                                $tagVal = (string) ($opt['tag'] ?? '');
                                                $tagCnt = (int) ($opt['count'] ?? 0);
                                                $isTagChecked = in_array($tagVal, $filters['tags'] ?? [], true);
                                            @endphp
                                            <label x-show="expandedTagGroups['{{ $gKey }}'] || {{ $tIdx }} < 6 || {{ $isTagChecked ? 'true' : 'false' }}"
                                                   class="flex items-center justify-between gap-2 app-text-sub text-sm hover:text-[#1d1d1f] cursor-pointer py-0.5">
                                                <span class="flex items-center gap-2 truncate">
                                                    <input type="checkbox" name="tags[]" value="{{ $tagVal }}"
                                                           @checked($isTagChecked)
                                                           onchange="this.form.requestSubmit ? this.form.requestSubmit() : this.form.submit()"
                                                           class="rounded border-zinc-300 text-[#0066cc] focus:ring-[#0066cc]">
                                                    <span class="truncate">{{ \App\Services\Catalog\ContextualFilterTaxonomy::tagLabel($tagVal) }}</span>
                                                </span>
                                                <span class="app-text-xs text-[#6e6e73] shrink-0">{{ number_format($tagCnt) }}</span>
                                            </label>
                                        @endforeach
                                    </div>
                                    @if(count($gOpts) > 6)
                                        <button type="button"
                                                @click="expandedTagGroups['{{ $gKey }}'] = !expandedTagGroups['{{ $gKey }}']"
                                                class="app-text-xs font-medium text-[#0066cc] hover:underline cursor-pointer">
                                            <span x-text="expandedTagGroups['{{ $gKey }}'] ? '{{ __('Свернуть') }}' : '+ {{ __('Показать все') }}'"></span>
                                        </button>
                                    @endif
                                </div>
                                @endif
                            @endforeach
                        @endif

                        <!-- Бренды (выбранные всегда закреплены наверху) -->
                        @if(!empty($facets['brands']))
                        <div class="space-y-2.5 border-t border-black/[0.05] pt-4">
                            <div class="app-text-xs font-semibold uppercase tracking-wider text-[#1d1d1f]">{{ __('Бренды') }}</div>
                            <div class="space-y-1.5 max-h-60 overflow-y-auto pr-1" data-scroll-key="brands">
                                @foreach($facets['brands'] as $idx => $b)
                                    @php $isBrandChecked = in_array($b['name'], $filters['brands'] ?? [], true); @endphp
                                    <label x-show="showAllBrands || {{ $idx }} < 7 || {{ $isBrandChecked ? 'true' : 'false' }}" class="flex items-center justify-between gap-2 app-text-sub text-sm hover:text-[#1d1d1f] cursor-pointer py-0.5">
                                        <span class="flex items-center gap-2 truncate">
                                            <input type="checkbox" name="brands[]" value="{{ $b['name'] }}"
                                                   @checked($isBrandChecked)
                                                   onchange="this.form.requestSubmit ? this.form.requestSubmit() : this.form.submit()"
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
                            <div class="space-y-1.5 max-h-60 overflow-y-auto pr-1" data-scroll-key="stores">
                                @foreach($facets['stores'] as $sIdx => $st)
                                    @php $isStoreChecked = in_array($st['code'], $filters['stores'] ?? [], true); @endphp
                                    <label x-show="showAllStores || {{ $sIdx }} < 7 || {{ $isStoreChecked ? 'true' : 'false' }}" class="flex items-center justify-between gap-2 app-text-sub text-sm hover:text-[#1d1d1f] cursor-pointer py-0.5">
                                        <span class="flex items-center gap-2 truncate">
                                            <input type="checkbox" name="stores[]" value="{{ $st['code'] }}"
                                                   @checked($isStoreChecked)
                                                   onchange="this.form.requestSubmit ? this.form.requestSubmit() : this.form.submit()"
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
                                               onchange="this.form.requestSubmit ? this.form.requestSubmit() : this.form.submit()"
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
                            $resolveSwatchCss = static fn (string $label): string => \App\Services\Feeds\ColorNormalizer::swatch($label);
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
                                            <span class="truncate">{{ \App\Services\Feeds\ColorNormalizer::label($colName) }}</span>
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
