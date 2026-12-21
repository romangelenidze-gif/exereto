                <!-- Компактная панель быстрых фильтров и снимаемых активных чипсов -->
                <div class="flex items-center justify-between gap-2 bg-white px-3 sm:px-4 py-1.5 sm:py-2.5 rounded-2xl border border-black/[0.06]">
                    <div class="flex items-center gap-2 overflow-x-auto no-scrollbar py-1 pl-0.5 pr-1">
                        <!-- Кнопка открытия шторки фильтров (мобильный) -->
                        <button type="button" @click="mobileFiltersOpen = true"
                                aria-label="{{ __('Фильтры') }}"
                                class="lg:hidden relative inline-flex items-center justify-center gap-1.5 w-10 h-10 sm:w-auto sm:h-auto sm:px-4 sm:py-2 rounded-full text-xs font-semibold bg-[#0066cc] text-white shrink-0 cursor-pointer">
                            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 6V4m0 2a2 2 0 100 4m0-4a2 2 0 110 4m-6 8a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4m6 6v10m6-2a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4" />
                            </svg>
                            <span class="hidden sm:inline">{{ __('Фильтры') }}</span>
                            @if($activeFiltersCount > 0)
                                <span class="absolute -top-1 -right-1 sm:static min-w-[18px] h-[18px] px-1 sm:w-auto sm:h-auto flex items-center justify-center text-[10px] sm:text-xs sm:px-1.5 bg-[#1d1d1f] sm:bg-white/20 text-white rounded-full ring-2 ring-white sm:ring-0 leading-none">{{ $activeFiltersCount }}</span>
                            @endif
                        </button>

                        <button type="button" @click="desktopFiltersOpen = !desktopFiltersOpen"
                                aria-controls="catalog-sidebar-slot" :aria-expanded="desktopFiltersOpen.toString()"
                                class="hidden lg:flex items-center gap-1.5 px-3.5 py-2 rounded-full app-text-xs font-medium border border-black/15 hover:border-[#0066cc] shrink-0 cursor-pointer">
                            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M4 7h16M4 17h16M9 4v6m6 4v6"/>
                            </svg>
                            <span x-show="desktopFiltersOpen" x-cloak>{{ __('Скрыть фильтры') }}</span>
                            <span x-show="!desktopFiltersOpen" x-cloak>{{ __('Показать фильтры') }}</span>
                        </button>

                        <!-- Кнопка скидок -->
                        <a href="{{ $discountToggleUrl ?? request()->fullUrlWithQuery(['discount' => empty($filters['discount']) ? 1 : null, 'page' => null]) }}"
                           class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-full app-text-xs font-medium border transition-colors shrink-0 {{ !empty($filters['discount']) ? 'bg-red-600 text-white border-red-600' : 'bg-white text-[#1d1d1f] border-black/15 hover:border-[#0066cc]' }}">
                            <span>&#9889; {{ __('Скидки') }}</span>
                        </a>

                        <!-- Активные фильтры: кликабельные чипсы с кнопкой снятия × -->
                        @foreach($filters['brands'] ?? [] as $activeBrand)
                            <button type="button"
                                    @click="removeBrand(@js($activeBrand))"
                                    title="{{ __('Убрать фильтр') }}"
                                    class="inline-flex items-center gap-1.5 pl-3 pr-2 py-1.5 rounded-full text-xs font-medium bg-[#1d1d1f] hover:bg-[#3a3a3c] text-white transition-colors shrink-0 cursor-pointer">
                                <span>{{ $activeBrand }}</span>
                                <svg class="w-3.5 h-3.5 text-white/75" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                                </svg>
                            </button>
                        @endforeach

                        @foreach($filters['stores'] ?? [] as $activeStore)
                            @php
                                $activeStoreLabel = config("feeds.feeds.{$activeStore}.label")
                                    ?: config("feed_rules.stores.{$activeStore}.store_name")
                                    ?: ucfirst((string) $activeStore);
                            @endphp
                            <button type="button"
                                    @click="removeStore(@js($activeStore))"
                                    title="{{ __('Убрать фильтр') }}"
                                    class="inline-flex items-center gap-1.5 pl-3 pr-2 py-1.5 rounded-full text-xs font-medium bg-[#1d1d1f] hover:bg-[#3a3a3c] text-white transition-colors shrink-0 cursor-pointer">
                                <span>{{ $activeStoreLabel }}</span>
                                <svg class="w-3.5 h-3.5 text-white/75" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                                </svg>
                            </button>
                        @endforeach

                        @foreach($filters['genders'] ?? [] as $activeGender)
                            <button type="button"
                                    @click="removeGender(@js($activeGender))"
                                    title="{{ __('Убрать фильтр') }}"
                                    class="inline-flex items-center gap-1.5 pl-3 pr-2 py-1.5 rounded-full text-xs font-medium bg-[#1d1d1f] hover:bg-[#3a3a3c] text-white transition-colors shrink-0 cursor-pointer">
                                <span>{{ $genderLabels[$activeGender] ?? $activeGender }}</span>
                                <svg class="w-3.5 h-3.5 text-white/75" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                                </svg>
                            </button>
                        @endforeach
                        @foreach($filters['tags'] ?? [] as $activeTag)
                            <button type="button"
                                    @click="removeTag(@js($activeTag))"
                                    title="{{ __('Убрать фильтр') }}"
                                    class="inline-flex items-center gap-1.5 pl-3 pr-2 py-1.5 rounded-full text-xs font-medium bg-[#1d1d1f] hover:bg-[#3a3a3c] text-white transition-colors shrink-0 cursor-pointer">
                                <span>{{ \App\Services\Catalog\ContextualFilterTaxonomy::tagLabel($activeTag) }}</span>
                                <svg class="w-3.5 h-3.5 text-white/75" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                                </svg>
                            </button>
                        @endforeach

                        @if(!empty($filters['size']))
                            <button type="button"
                                    @click="toggleSize(@js($filters['size']))"
                                    title="{{ __('Убрать фильтр') }}"
                                    class="inline-flex items-center gap-1.5 pl-3 pr-2 py-1.5 rounded-full text-xs font-medium bg-[#1d1d1f] hover:bg-[#3a3a3c] text-white transition-colors shrink-0 cursor-pointer">
                                <span>{{ str_replace('_', '/', (string) $filters['size']) }}</span>
                                <svg class="w-3.5 h-3.5 text-white/75" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                                </svg>
                            </button>
                        @endif

                        @if(!empty($filters['color']))
                            <button type="button"
                                    @click="toggleColor(@js($filters['color']))"
                                    title="{{ __('Убрать фильтр') }}"
                                    class="inline-flex items-center gap-1.5 pl-3 pr-2 py-1.5 rounded-full text-xs font-medium bg-[#1d1d1f] hover:bg-[#3a3a3c] text-white transition-colors shrink-0 cursor-pointer">
                                <span>{{ \App\Services\Feeds\ColorNormalizer::label((string) $filters['color']) }}</span>
                                <svg class="w-3.5 h-3.5 text-white/75" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                                </svg>
                            </button>
                        @endif

                        @if($hasPriceFilter)
                            <button type="button"
                                    @click="setPresetPrice('', '')"
                                    title="{{ __('Убрать фильтр') }}"
                                    class="inline-flex items-center gap-1.5 pl-3 pr-2 py-1.5 rounded-full text-xs font-medium bg-[#1d1d1f] hover:bg-[#3a3a3c] text-white transition-colors shrink-0 cursor-pointer">
                                <span>{{ $priceChipLabel }}</span>
                                <svg class="w-3.5 h-3.5 text-white/75" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                                </svg>
                            </button>
                        @endif

                        @if($activeFiltersCount > 1)
                            <a href="{{ $resetUrl }}"
                               class="px-2.5 py-1.5 text-xs font-medium text-[#0066cc] hover:underline shrink-0">
                                {{ __('Сбросить') }}
                            </a>
                        @endif
                    </div>

                    <!-- Сортировка справа -->
                    <div class="relative shrink-0" x-data="{ openSort: false }" @click.outside="openSort = false">
                        <button type="button" @click="openSort = !openSort"
                                aria-label="{{ __('Сортировка') }}"
                                class="inline-flex items-center justify-center gap-1.5 w-10 h-10 sm:w-auto sm:h-auto sm:px-4 sm:py-2 rounded-full text-xs font-medium bg-[#f5f5f7] hover:bg-[#e8e8ed] text-[#1d1d1f] transition-colors cursor-pointer">
                            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M7 16V4m0 0L3 8m4-4l4 4m6 0v12m0 0l4-4m-4 4l-4-4" />
                            </svg>
                            <span class="hidden sm:inline">{{ $sortLabels[$activeSort] ?? __('Рекомендуемые') }}</span>
                        </button>

                        <div x-show="openSort" x-cloak
                             class="absolute right-0 mt-2 w-48 bg-white rounded-2xl shadow-xl border border-black/[0.08] py-1.5 z-40">
                            @foreach($sortLabels as $sKey => $sLabel)
                                <button type="button" @click="setSort('{{ $sKey }}')"
                                        class="block w-full text-left px-4 py-2 text-xs transition-colors cursor-pointer {{ $activeSort === $sKey ? 'text-[#0066cc] font-semibold bg-[#0066cc]/5' : 'text-[#1d1d1f] hover:bg-[#f5f5f7]' }}">
                                    {{ $sLabel }}
                                </button>
                            @endforeach
                        </div>
                    </div>
                </div>
