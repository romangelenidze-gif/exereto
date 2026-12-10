<x-filament-panels::page>
    <div class="space-y-6">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-2">
                @foreach(['l1' => 'Главные (L1)', 'sub' => 'Подкатегории (L2/L3)', 'custom' => 'С ручной обложкой', 'all' => 'Все'] as $key => $label)
                    <button type="button"
                            wire:click="$set('scope', '{{ $key }}')"
                            class="px-3.5 py-1.5 rounded-lg text-sm font-medium transition {{ $scope === $key ? 'bg-primary-600 text-white' : 'bg-white dark:bg-gray-800 border border-gray-300 dark:border-gray-700 text-gray-700 dark:text-gray-200' }}">
                        {{ $label }}
                    </button>
                @endforeach
            </div>

            <input type="text"
                   wire:model.live.debounce.300ms="search"
                   placeholder="Поиск категории или slug..."
                   class="w-full sm:w-72 rounded-lg border border-gray-300 dark:border-gray-700 bg-white dark:bg-gray-900 px-3 py-1.5 text-sm">
        </div>

        @if($this->selectedCategory)
            <div class="rounded-2xl border border-primary-500/40 bg-white dark:bg-gray-900 p-5 space-y-4 shadow-sm">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h3 class="text-base font-bold text-gray-900 dark:text-white">
                            Выбор обложки: {{ $this->selectedCategory->name_ru ?: $this->selectedCategory->name_en }}
                            <span class="text-xs font-normal text-gray-500">({{ $this->selectedCategory->slug }})</span>
                        </h3>
                        <p class="text-xs text-gray-500">Кликните по любому товару ниже — фото сразу закрепится как обложка чипса.</p>
                    </div>
                    <button type="button"
                            wire:click="closePicker"
                            class="px-3 py-1.5 rounded-lg text-xs font-medium bg-gray-100 dark:bg-gray-800 text-gray-700 dark:text-gray-200">
                        Закрыть
                    </button>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <input type="text"
                           wire:model.live.debounce.350ms="candidateSearch"
                           placeholder="Фильтр товаров внутри категории (например: dior, jacket, air max)..."
                           class="flex-1 min-w-[220px] rounded-lg border border-gray-300 dark:border-gray-700 bg-white dark:bg-gray-800 px-3 py-1.5 text-sm">
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <input type="text"
                           wire:model="manualUrl"
                           placeholder="Или вставьте свой URL картинки (/images/... или https://...)"
                           class="flex-1 min-w-[240px] rounded-lg border border-gray-300 dark:border-gray-700 bg-white dark:bg-gray-800 px-3 py-1.5 text-sm">
                    <button type="button"
                            wire:click="saveManualUrl"
                            class="px-3.5 py-1.5 rounded-lg text-xs font-semibold bg-primary-600 text-white">
                        Сохранить URL
                    </button>
                    @if(!empty($this->selectedCategory->custom_image_url))
                        <button type="button"
                                wire:click="resetCover({{ $this->selectedCategory->id }})"
                                class="px-3.5 py-1.5 rounded-lg text-xs font-medium bg-red-50 text-red-700 border border-red-200">
                            Сбросить в авто
                        </button>
                    @endif
                </div>

                @if(!empty($candidates))
                    <div class="grid grid-cols-3 sm:grid-cols-4 md:grid-cols-6 lg:grid-cols-8 gap-3">
                        @foreach($candidates as $cand)
                            @php $isPicked = $manualUrl === $cand['url']; @endphp
                            <button type="button"
                                    wire:click="pickCover(@js($cand['url']))"
                                    class="group flex flex-col items-center text-left rounded-xl p-1.5 border transition {{ $isPicked ? 'border-primary-600 ring-2 ring-primary-500/40 bg-primary-50/40' : 'border-gray-200 dark:border-gray-700 hover:border-primary-500' }}">
                                <div style="width: 100%; aspect-ratio: 7 / 8; border-radius: 10px; background: #f0f0f2; overflow: hidden;">
                                    <img src="{{ $cand['preview'] }}"
                                         alt="{{ $cand['name'] }}"
                                         loading="lazy"
                                         referrerpolicy="no-referrer"
                                         style="width: 100%; height: 100%; object-fit: cover; object-position: center top;">
                                </div>
                                <div class="mt-1.5 w-full text-[11px] font-semibold text-gray-800 dark:text-gray-200 truncate">
                                    {{ $cand['brand'] ?: $cand['feed'] }}
                                </div>
                                <div class="w-full text-[10px] text-gray-500 line-clamp-2 leading-tight">
                                    {{ $cand['name'] }}
                                </div>
                            </button>
                        @endforeach
                    </div>
                @else
                    <div class="text-sm text-gray-500 py-4">Товаров по этому фильтру не найдено.</div>
                @endif
            </div>
        @endif

        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-3">
            @foreach($this->categories as $cat)
                <div class="flex items-center gap-3 rounded-xl border border-gray-200 dark:border-gray-800 bg-white dark:bg-gray-900 p-3">
                    <div style="width: 58px; height: 66px; flex: 0 0 58px; border-radius: 12px; background: #f0f0f2; overflow: hidden; display: flex; align-items: center; justify-content: center;">
                        @if($cat['preview_url'] !== '')
                            <img src="{{ $cat['preview_url'] }}"
                                 alt="{{ $cat['name_ru'] }}"
                                 loading="lazy"
                                 referrerpolicy="no-referrer"
                                 style="width: 100%; height: 100%; object-fit: cover; object-position: center top;">
                        @else
                            <span class="text-[11px] font-semibold text-gray-400">Авто</span>
                        @endif
                    </div>

                    <div class="min-w-0 flex-1 space-y-1">
                        <div class="text-sm font-semibold text-gray-900 dark:text-white truncate">
                            {{ $cat['name_ru'] }}
                        </div>
                        <div class="text-[11px] text-gray-500 truncate">
                            {{ $cat['parent_label'] ? $cat['parent_label'] . ' · ' : '' }}{{ $cat['slug'] }}
                        </div>
                        <div class="flex items-center gap-2 pt-0.5">
                            <button type="button"
                                    wire:click="openPicker({{ $cat['id'] }})"
                                    class="text-xs font-semibold text-primary-600 hover:underline">
                                Выбрать фото
                            </button>
                            @if($cat['custom_image_url'] !== '')
                                <button type="button"
                                        wire:click="resetCover({{ $cat['id'] }})"
                                        class="text-xs text-red-600 hover:underline">
                                    Сбросить
                                </button>
                            @endif
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
    </div>
</x-filament-panels::page>
