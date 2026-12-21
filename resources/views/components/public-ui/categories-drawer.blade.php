@props(['categories' => []])

@php
    $currentLocale = app()->getLocale();

    $drawerCategoryLabels = [
        'sales-offers' => ['ru' => 'Скидки',             'en' => 'Sale',            'ka' => 'ფასდაკლებები'],
        'clothing'     => ['ru' => 'Одежда',             'en' => 'Clothing',        'ka' => 'ტანსაცმელი'],
        'shoes'        => ['ru' => 'Обувь',              'en' => 'Shoes',           'ka' => 'ფეხსაცმელი'],
        'accessories'  => ['ru' => 'Аксессуары',         'en' => 'Accessories',     'ka' => 'აქსესუარები'],
        'beauty'       => ['ru' => 'Красота и здоровье', 'en' => 'Beauty & Health', 'ka' => 'სილამაზე და ჯანმრთელობა'],
        'toys'         => ['ru' => 'Игрушки и хобби',    'en' => 'Toys & Hobbies',  'ka' => 'სათამაშოები და ჰობი'],
        'baby-mom'     => ['ru' => 'Малышам и мамам',    'en' => 'Baby & Mom',      'ka' => 'ჩვილი და დედა'],
        'tech'         => ['ru' => 'Техника и гейминг',  'en' => 'Tech & Gaming',   'ka' => 'ტექნიკა და გეიმინგი'],
    ];

    $treeByGender = app(\App\Services\FeedCategoryTiles::class)->getTreeByGender();

    foreach ($treeByGender as $tabKey => $depts) {
        foreach ($depts as $idx => $dept) {
            $slug = (string) ($dept['slug'] ?? '');
            if (isset($drawerCategoryLabels[$slug][$currentLocale])) {
                $treeByGender[$tabKey][$idx]['label'] = $drawerCategoryLabels[$slug][$currentLocale];
            }

            $editorialRel = 'images/categories/home/' . $slug . '.webp';
            if (!empty($dept['specific_image']) && !empty($dept['image'])) {
                $treeByGender[$tabKey][$idx]['image'] = \App\Services\ImageProxyService::url($dept['image'], 'chip');
                $treeByGender[$tabKey][$idx]['is_editorial'] = false;
            } elseif (empty($dept['specific_image']) && $slug !== '' && is_file(public_path($editorialRel))) {
                $treeByGender[$tabKey][$idx]['image'] = '/' . $editorialRel . '?v=' . filemtime(public_path($editorialRel));
                $treeByGender[$tabKey][$idx]['is_editorial'] = true;
            } else {
                $treeByGender[$tabKey][$idx]['is_editorial'] = false;
            }
        }
    }

    $tabs = [
        ['key' => 'all', 'label' => __('Все')],
        ['key' => 'women', 'label' => __('Женщинам')],
        ['key' => 'men', 'label' => __('Мужчинам')],
        ['key' => 'kids', 'label' => __('Детям')],
    ];

    $salesUrl = route('feed-category.show', ['slug' => 'sales-offers']);
    $salesLabel = $drawerCategoryLabels['sales-offers'][$currentLocale] ?? __('Скидки');
    $salesEditorialRel = 'images/categories/home/sales-offers.webp';
    $salesImage = is_file(public_path($salesEditorialRel))
        ? '/' . $salesEditorialRel . '?v=' . filemtime(public_path($salesEditorialRel))
        : null;
@endphp

<template x-teleport="body">
    <div x-show="categoriesDrawerOpen"
         x-cloak
         @open-categories.window="categoriesDrawerOpen = true"
         x-effect="
            if (categoriesDrawerOpen) {
                const sbw = window.innerWidth - document.documentElement.clientWidth;
                if (sbw > 0) document.body.style.paddingRight = sbw + 'px';
                document.body.classList.add('overflow-hidden');
            } else {
                document.body.classList.remove('overflow-hidden');
                document.body.style.paddingRight = '';
            }
         "
         @keydown.escape.window="categoriesDrawerOpen = false"
         x-transition:enter="transition duration-300"
         x-transition:leave="transition duration-200"
         class="fixed inset-0 z-[9998] flex justify-end"
    >
        <!-- Белый матовый фон с плавным появлением и исчезновением -->
        <div x-show="categoriesDrawerOpen"
             x-transition:enter="transition-opacity ease-out duration-300"
             x-transition:enter-start="opacity-0"
             x-transition:enter-end="opacity-100"
             x-transition:leave="transition-opacity ease-in duration-200"
             x-transition:leave-start="opacity-100"
             x-transition:leave-end="opacity-0"
             @click="categoriesDrawerOpen = false"
             class="fixed inset-0 bg-black/50"
        ></div>

        <div x-show="categoriesDrawerOpen"
             x-data="{
                activeTab: 'all',
                openDept: null,
                tree: @js($treeByGender),
                get departments() {
                    return this.tree[this.activeTab] || [];
                },
                switchTab(key) {
                    this.activeTab = key;
                    this.openDept = null;
                    this.$nextTick(() => {
                        if (this.$refs.scrollContainer) {
                            this.$refs.scrollContainer.scrollTo({ top: 0, behavior: 'smooth' });
                        }
                    });
                },
                toggleDept(slug, cardEl) {
                    const isOpening = this.openDept !== slug;
                    this.openDept = isOpening ? slug : null;
                    if (isOpening && cardEl) {
                        setTimeout(() => {
                            if (this.openDept === slug) {
                                this.focusCard(cardEl);
                            }
                        }, 220);
                    }
                },
                focusCard(cardEl) {
                    const container = this.$refs.scrollContainer;
                    if (!container || !cardEl) return;

                    const cRect = container.getBoundingClientRect();
                    const elRect = cardEl.getBoundingClientRect();
                    const elTop = elRect.top - cRect.top + container.scrollTop;
                    const elBottom = elTop + elRect.height;
                    const visibleBottom = container.scrollTop + container.clientHeight;

                    if (elBottom > visibleBottom - 16) {
                        const targetTop = elRect.height >= container.clientHeight - 24
                            ? elTop - 12
                            : Math.min(elTop - 12, elBottom - container.clientHeight + 24);
                        container.scrollTo({ top: Math.max(0, targetTop), behavior: 'smooth' });
                    } else if (elTop < container.scrollTop + 8) {
                        container.scrollTo({ top: Math.max(0, elTop - 12), behavior: 'smooth' });
                    }
                }
             }"
             x-transition:enter="transition-transform ease-out duration-300"
             x-transition:enter-start="translate-y-full sm:translate-y-0 sm:translate-x-full"
             x-transition:enter-end="translate-y-0 sm:translate-x-0"
             x-transition:leave="transition-transform ease-in duration-200"
             x-transition:leave-start="translate-y-0 sm:translate-x-0"
             x-transition:leave-end="translate-y-full sm:translate-y-0 sm:translate-x-full"
             class="relative z-10 w-full sm:max-w-md bg-[#f5f5f7] h-full flex flex-col shadow-2xl border-l border-black/[0.08] overflow-hidden will-change-transform"
        >
            <!-- Шапка шторки -->
            <div class="relative flex items-center justify-center px-5 pt-5 pb-3 shrink-0">
                <h2 class="text-[19px] font-semibold tracking-tight text-[#1d1d1f]">
                    {{ __('Категории') }}
                </h2>
                <button type="button"
                        @click="categoriesDrawerOpen = false"
                        aria-label="{{ __('Закрыть') }}"
                        class="apple-icon-btn absolute right-4">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                    </svg>
                </button>
            </div>

            <!-- Вкладки пола (Все / Женщинам / Мужчинам / Детям) -->
            <div class="px-4 pb-3 border-b border-black/[0.06] shrink-0">
                <div class="grid grid-cols-4 gap-1 p-1 rounded-2xl bg-black/[0.06]">
                    @foreach($tabs as $t)
                        <button type="button"
                                @click="switchTab('{{ $t['key'] }}')"
                                :class="activeTab === '{{ $t['key'] }}' ? 'bg-white text-[#1d1d1f] shadow-xs font-semibold' : 'text-[#6e6e73] hover:text-[#1d1d1f] font-medium'"
                                class="py-2.5 px-1.5 rounded-xl text-[13px] transition-all cursor-pointer truncate">
                            {{ $t['label'] }}
                        </button>
                    @endforeach
                </div>
            </div>

            <!-- Прокручиваемое дерево категорий -->
            <div x-ref="scrollContainer" class="flex-1 overflow-y-auto p-4 sm:p-5 pb-10 space-y-3">

                <!-- Плитка «Скидки» в едином стиле со всеми категориями -->
                <div class="rounded-2xl bg-white overflow-hidden border border-black/[0.05] shadow-[0_2px_10px_rgba(0,0,0,0.03)]">
                    <a href="{{ $salesUrl }}"
                       class="w-full flex items-center justify-between gap-3.5 pl-2.5 pr-4 py-2 text-left hover:bg-[#fafafa] active:bg-[#f5f5f7] transition-colors group">
                        <div class="flex items-center gap-4 min-w-0">
                            <div class="w-[72px] h-[72px] rounded-xl flex items-center justify-center shrink-0 overflow-hidden bg-[#f5f5f7]">
                                @if($salesImage)
                                    <img src="{{ $salesImage }}"
                                         alt="{{ $salesLabel }}"
                                         loading="lazy"
                                         decoding="async"
                                         class="w-full h-full object-cover">
                                @else
                                    <span class="text-xl font-bold text-[#1d1d1f]">%</span>
                                @endif
                            </div>
                            <div class="min-w-0 py-1">
                                <div class="text-[18px] sm:text-[19px] font-semibold leading-snug tracking-tight text-[#1d1d1f] truncate">
                                    {{ $salesLabel }}
                                </div>
                                <div class="text-[14px] text-[#6e6e73] font-medium mt-0.5 truncate">
                                    {{ __('Товары со сниженной ценой') }}
                                </div>
                            </div>
                        </div>
                        <svg class="w-5 h-5 text-[#6e6e73] group-hover:text-[#1d1d1f] group-hover:translate-x-0.5 transition-all shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7" />
                        </svg>
                    </a>
                </div>

                <!-- 7 департаментов L1 с автофокусом при раскрытии -->
                <template x-for="dept in departments" :key="activeTab + ':' + dept.slug">
                    <div data-dept-card
                         class="rounded-2xl bg-white overflow-hidden border border-black/[0.05] shadow-[0_2px_10px_rgba(0,0,0,0.03)]"
                         x-data="{ imgError: false }">
                        <button type="button"
                                @click="dept.children.length ? toggleDept(dept.slug, $el.closest('[data-dept-card]')) : (window.location.href = dept.url)"
                                class="w-full flex items-center justify-between gap-3.5 pl-2.5 pr-4 py-2 text-left hover:bg-[#fafafa] active:bg-[#f5f5f7] transition-colors cursor-pointer">
                            <div class="flex items-center gap-4 min-w-0">
                                <div class="w-[72px] h-[72px] rounded-xl flex items-center justify-center shrink-0 overflow-hidden bg-[#f5f5f7]">
                                    <img x-show="dept.image && !imgError"
                                         :src="dept.image"
                                         :alt="dept.label"
                                         loading="lazy"
                                         decoding="async"
                                         x-on:error="imgError = true"
                                         :class="dept.is_editorial ? 'w-full h-full object-cover' : 'w-full h-full object-contain mix-blend-multiply'">
                                    <div x-show="!dept.image || imgError" x-cloak class="w-12 h-12 rounded-xl bg-[#f5f5f7] flex items-center justify-center text-[#6e6e73]">
                                        <svg class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.6">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M16 11V7a4 4 0 00-8 0v4M5 9h14l1 12H4L5 9z" />
                                        </svg>
                                    </div>
                                </div>
                                <div class="min-w-0 py-1">
                                    <div class="text-[18px] sm:text-[19px] font-semibold leading-snug tracking-tight text-[#1d1d1f] truncate"
                                         x-text="dept.label"></div>
                                    <div class="text-[14px] text-[#6e6e73] font-medium mt-0.5"
                                         x-text="dept.count.toLocaleString()"></div>
                                </div>
                            </div>
                            <svg class="w-5 h-5 text-[#6e6e73] shrink-0 transition-transform duration-200"
                                 :class="openDept === dept.slug ? 'rotate-90 text-[#1d1d1f]' : ''"
                                 fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7" />
                            </svg>
                        </button>

                        <!-- Подкатегории L2 -->
                        <div class="grid transition-[grid-template-rows] duration-200 ease-out"
                             :class="openDept === dept.slug ? 'grid-rows-[1fr]' : 'grid-rows-[0fr]'">
                            <div class="overflow-hidden">
                                <div class="bg-white border-t border-black/[0.05] divide-y divide-black/[0.04]">
                                    <a :href="dept.url"
                                       class="flex items-center justify-between px-4 py-3 text-[15px] font-semibold text-[#0066cc] hover:bg-[#0066cc]/[0.05] transition-colors">
                                        <span>{{ __('Смотреть все') }} &rarr;</span>
                                        <span class="text-[13px] text-[#6e6e73] font-normal" x-text="dept.count.toLocaleString()"></span>
                                    </a>
                                    <template x-for="child in dept.children" :key="child.slug">
                                        <a :href="child.url"
                                           class="flex items-center justify-between gap-2 px-4 py-3 text-[15px] text-[#1d1d1f] hover:bg-[#f5f5f7] transition-colors">
                                            <span class="truncate" x-text="child.label"></span>
                                            <span class="text-[13px] text-[#6e6e73] shrink-0" x-text="child.count.toLocaleString()"></span>
                                        </a>
                                    </template>
                                </div>
                            </div>
                        </div>
                    </div>
                </template>

            </div>
        </div>
    </div>
</template>
