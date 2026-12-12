<x-filament-panels::page>
    <style>
        .ex-cov-wrap { display: flex; flex-direction: column; gap: 18px; }
        .ex-cov-toolbar {
            background: #ffffff; border: 1px solid #e5e7eb; border-radius: 16px;
            padding: 14px 16px; display: flex; flex-direction: column; gap: 12px;
        }
        .dark .ex-cov-toolbar { background: #18181b; border-color: #27272a; }
        .ex-cov-row { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px; }
        .ex-cov-pills { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; }
        .ex-cov-pill {
            padding: 6px 12px; border-radius: 9999px; font-size: 12.5px; font-weight: 500;
            border: 1px solid #d4d4d8; background: #ffffff; color: #27272a; cursor: pointer;
            transition: all .15s ease;
        }
        .dark .ex-cov-pill { background: #27272a; border-color: #3f3f46; color: #e4e4e7; }
        .ex-cov-pill:hover { border-color: #0066cc; color: #0066cc; }
        .ex-cov-pill.is-active { background: #18181b; border-color: #18181b; color: #ffffff; }
        .dark .ex-cov-pill.is-active { background: #ffffff; border-color: #ffffff; color: #18181b; }

        .ex-cov-input {
            min-width: 240px; flex: 0 1 300px; padding: 7px 12px; border-radius: 10px;
            border: 1px solid #d4d4d8; background: #ffffff; color: #18181b; font-size: 13px;
        }
        .dark .ex-cov-input { background: #27272a; border-color: #3f3f46; color: #f4f4f5; }

        .ex-cov-section {
            background: #ffffff; border: 1px solid #e5e7eb; border-radius: 18px;
            padding: 18px 20px; display: flex; flex-direction: column; gap: 16px;
        }
        .dark .ex-cov-section { background: #18181b; border-color: #27272a; }

        .ex-cov-l1-head {
            display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between;
            gap: 14px; padding-bottom: 14px; border-bottom: 1px solid #f1f5f9;
        }
        .dark .ex-cov-l1-head { border-bottom-color: #27272a; }
        .ex-cov-l1-left { display: flex; align-items: center; gap: 14px; min-width: 0; }
        .ex-cov-l1-thumb {
            width: 72px; height: 82px; flex: 0 0 72px; border-radius: 14px; background: #f0f0f2;
            overflow: hidden; position: relative; cursor: pointer; border: 1px solid rgba(0,0,0,0.06);
        }
        .ex-cov-l1-thumb img { width: 100%; height: 100%; object-fit: cover; object-position: center top; display: block; }
        .ex-cov-l1-title { font-size: 17px; font-weight: 700; color: #18181b; line-height: 1.25; }
        .dark .ex-cov-l1-title { color: #fafafa; }
        .ex-cov-l1-sub { font-size: 12px; color: #71717a; margin-top: 3px; display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }

        .ex-cov-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(124px, 1fr));
            gap: 14px 12px;
        }
        .ex-cov-card {
            display: flex; flex-direction: column; align-items: center; text-align: center; gap: 6px;
        }
        .ex-cov-thumb {
            width: 100%; aspect-ratio: 7 / 8; border-radius: 14px; background: #f0f0f2;
            overflow: hidden; position: relative; cursor: pointer; border: 1px solid rgba(0,0,0,0.06);
            transition: transform .15s ease, box-shadow .15s ease;
        }
        .ex-cov-thumb:hover { transform: translateY(-2px); box-shadow: 0 8px 20px rgba(0,0,0,0.10); }
        .ex-cov-thumb img { width: 100%; height: 100%; object-fit: cover; object-position: center top; display: block; }
        .ex-cov-empty-ph {
            width: 100%; height: 100%; display: flex; align-items: center; justify-content: center;
            font-size: 11px; font-weight: 600; color: #a1a1aa;
        }
        .ex-cov-badge {
            position: absolute; top: 6px; right: 6px; padding: 2px 7px; border-radius: 9999px;
            font-size: 10px; font-weight: 700; line-height: 1.3; backdrop-filter: blur(4px);
        }
        .ex-cov-badge--manual { background: rgba(5, 150, 105, 0.92); color: #ffffff; }
        .ex-cov-badge--auto { background: rgba(255, 255, 255, 0.88); color: #52525b; border: 1px solid rgba(0,0,0,0.08); }
        .ex-cov-badge--missing { background: rgba(220, 38, 38, 0.9); color: #ffffff; }

        .ex-cov-hover-cta {
            position: absolute; left: 8px; right: 8px; bottom: 8px; padding: 5px 8px;
            border-radius: 8px; background: rgba(24, 24, 27, 0.84); color: #ffffff;
            font-size: 11px; font-weight: 600; opacity: 0; transition: opacity .15s ease;
            pointer-events: none;
        }
        .ex-cov-thumb:hover .ex-cov-hover-cta, .ex-cov-l1-thumb:hover .ex-cov-hover-cta { opacity: 1; }

        .ex-cov-name {
            font-size: 12.5px; font-weight: 600; color: #18181b; line-height: 1.25;
            display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden;
        }
        .dark .ex-cov-name { color: #f4f4f5; }
        .ex-cov-meta { font-size: 11px; color: #71717a; display: flex; align-items: center; gap: 6px; flex-wrap: wrap; justify-content: center; }

        .ex-cov-btn {
            padding: 6px 12px; border-radius: 9px; font-size: 12px; font-weight: 600;
            cursor: pointer; border: 1px solid #d4d4d8; background: #ffffff; color: #18181b;
            transition: all .15s ease;
        }
        .dark .ex-cov-btn { background: #27272a; border-color: #3f3f46; color: #f4f4f5; }
        .ex-cov-btn:hover { border-color: #0066cc; color: #0066cc; }
        .ex-cov-btn--primary { background: #0066cc; border-color: #0066cc; color: #ffffff; }
        .ex-cov-btn--primary:hover { background: #0055aa; color: #ffffff; }
        .ex-cov-btn--danger { background: #fef2f2; border-color: #fecaca; color: #b91c1c; }
        .ex-cov-btn--tiny { padding: 3px 8px; font-size: 11px; border-radius: 7px; }

        .ex-cov-l3-box {
            margin-top: 8px; padding: 14px; border-radius: 14px;
            background: #f8fafc; border: 1px dashed #cbd5e1;
        }
        .dark .ex-cov-l3-box { background: #09090b; border-color: #3f3f46; }
        .ex-cov-l3-title { font-size: 12px; font-weight: 700; color: #52525b; margin-bottom: 10px; }
        .dark .ex-cov-l3-title { color: #a1a1aa; }

        /* Modal */
        .ex-cov-modal-bg {
            position: fixed; inset: 0; z-index: 9999; background: rgba(15, 23, 42, 0.58);
            backdrop-filter: blur(3px); display: flex; align-items: center; justify-content: center;
            padding: 16px;
        }
        .ex-cov-modal {
            width: 100%; max-width: 1040px; max-height: 90vh; background: #ffffff;
            border-radius: 20px; display: flex; flex-direction: column; overflow: hidden;
            box-shadow: 0 25px 60px rgba(0,0,0,0.28);
        }
        .dark .ex-cov-modal { background: #18181b; border: 1px solid #27272a; }
        .ex-cov-modal-hd {
            padding: 16px 20px; border-bottom: 1px solid #e5e7eb;
            display: flex; align-items: center; justify-content: space-between; gap: 12px;
        }
        .dark .ex-cov-modal-hd { border-bottom-color: #27272a; }
        .ex-cov-modal-bd {
            padding: 16px 20px; overflow-y: auto; display: flex; flex-direction: column; gap: 14px;
        }
        .ex-cov-cand-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(136px, 1fr));
            gap: 12px;
        }
        .ex-cov-cand {
            display: flex; flex-direction: column; text-align: left; padding: 6px;
            border-radius: 13px; border: 1.5px solid #e5e7eb; background: #ffffff;
            cursor: pointer; transition: all .15s ease;
        }
        .dark .ex-cov-cand { background: #27272a; border-color: #3f3f46; }
        .ex-cov-cand:hover { border-color: #0066cc; transform: translateY(-2px); }
        .ex-cov-cand.is-picked { border-color: #059669; box-shadow: 0 0 0 2px rgba(5,150,105,0.25); }
        .ex-cov-cand-img {
            width: 100%; aspect-ratio: 7 / 8; border-radius: 9px; background: #f0f0f2; overflow: hidden;
        }
        .ex-cov-cand-img img { width: 100%; height: 100%; object-fit: cover; object-position: center top; display: block; }
        .ex-cov-cand-brand { font-size: 11px; font-weight: 700; color: #18181b; margin-top: 6px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; width: 100%; }
        .dark .ex-cov-cand-brand { color: #f4f4f5; }
        .ex-cov-cand-name { font-size: 10.5px; color: #71717a; line-height: 1.25; margin-top: 2px; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
    </style>

    <div class="ex-cov-wrap">
        {{-- Верхняя панель фильтров и быстрого перехода по L1 --}}
        <div class="ex-cov-toolbar">
            <div class="ex-cov-row">
                <div class="ex-cov-pills">
                    @foreach(['all' => 'Все категории', 'auto' => 'Только авто', 'custom' => 'Только ручные', 'missing' => 'Без фото'] as $mKey => $mLabel)
                        <button type="button"
                                wire:click="$set('filterMode', '{{ $mKey }}')"
                                class="ex-cov-pill {{ $filterMode === $mKey ? 'is-active' : '' }}">
                            {{ $mLabel }}
                        </button>
                    @endforeach
                </div>

                <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
                    <label style="display: inline-flex; align-items: center; gap: 6px; font-size: 12.5px; color: #52525b; cursor: pointer;">
                        <input type="checkbox" wire:model.live="showEmpty">
                        <span>Пустые (0)</span>
                    </label>
                    <input type="text"
                           wire:model.live.debounce.300ms="search"
                           placeholder="Поиск категории или slug..."
                           class="ex-cov-input">
                </div>
            </div>

            <div class="ex-cov-pills">
                <button type="button"
                        wire:click="$set('activeRootSlug', '')"
                        class="ex-cov-pill {{ $activeRootSlug === '' ? 'is-active' : '' }}">
                    Все разделы
                </button>
                @foreach($this->rootNav as $rn)
                    <button type="button"
                            wire:click="$set('activeRootSlug', '{{ $rn['slug'] }}')"
                            class="ex-cov-pill {{ $activeRootSlug === $rn['slug'] ? 'is-active' : '' }}">
                        {{ $rn['name'] }}
                    </button>
                @endforeach
            </div>
        </div>

        {{-- Визуальная иерархия L1 -> L2 (-> L3) с реальными фото сайта --}}
        @forelse($this->hierarchy as $sec)
            <div class="ex-cov-section" wire:key="l1-{{ $sec['id'] }}">
                <div class="ex-cov-l1-head">
                    <div class="ex-cov-l1-left">
                        <div class="ex-cov-l1-thumb"
                             wire:click="openPicker({{ $sec['id'] }}, @js($sec['name']), @js($sec['preview']))">
                            @if($sec['preview'] !== '')
                                <img src="{{ $sec['preview'] }}" alt="{{ $sec['name'] }}" loading="lazy" referrerpolicy="no-referrer">
                            @else
                                <div class="ex-cov-empty-ph">Нет</div>
                            @endif
                            <span class="ex-cov-badge {{ $sec['is_custom'] ? 'ex-cov-badge--manual' : ($sec['preview'] !== '' ? 'ex-cov-badge--auto' : 'ex-cov-badge--missing') }}">
                                {{ $sec['is_custom'] ? 'Ручная' : ($sec['preview'] !== '' ? 'Авто' : 'Нет') }}
                            </span>
                            <div class="ex-cov-hover-cta" style="text-align: center;">Заменить</div>
                        </div>

                        <div>
                            <div class="ex-cov-l1-title">{{ $sec['name'] }}</div>
                            <div class="ex-cov-l1-sub">
                                <span>slug: <code>{{ $sec['slug'] }}</code></span>
                                <span>·</span>
                                <span>{{ number_format($sec['count'], 0, '.', ' ') }} товаров</span>
                                <span>·</span>
                                <span>подкатегорий: {{ count($sec['children']) }}</span>
                            </div>
                        </div>
                    </div>

                    <div style="display: flex; align-items: center; gap: 8px;">
                        <button type="button"
                                wire:click="openPicker({{ $sec['id'] }}, @js($sec['name']), @js($sec['preview']))"
                                class="ex-cov-btn ex-cov-btn--primary">
                            Заменить фото L1
                        </button>
                        @if($sec['is_custom'])
                            <button type="button"
                                    wire:click="resetCover({{ $sec['id'] }})"
                                    class="ex-cov-btn ex-cov-btn--danger">
                                Сбросить
                            </button>
                        @endif
                    </div>
                </div>

                @if(!empty($sec['children']))
                    <div class="ex-cov-grid">
                        @foreach($sec['children'] as $l2)
                            <div class="ex-cov-card" wire:key="l2-{{ $l2['id'] }}">
                                <div class="ex-cov-thumb"
                                     wire:click="openPicker({{ $l2['id'] }}, @js($l2['breadcrumb']), @js($l2['preview']))">
                                    @if($l2['preview'] !== '')
                                        <img src="{{ $l2['preview'] }}" alt="{{ $l2['name'] }}" loading="lazy" referrerpolicy="no-referrer">
                                    @else
                                        <div class="ex-cov-empty-ph">Нет фото</div>
                                    @endif
                                    <span class="ex-cov-badge {{ $l2['is_custom'] ? 'ex-cov-badge--manual' : ($l2['preview'] !== '' ? 'ex-cov-badge--auto' : 'ex-cov-badge--missing') }}">
                                        {{ $l2['is_custom'] ? 'Ручная' : ($l2['preview'] !== '' ? 'Авто' : 'Нет') }}
                                    </span>
                                    <div class="ex-cov-hover-cta">Заменить фото</div>
                                </div>

                                <div class="ex-cov-name" title="{{ $l2['name'] }}">{{ $l2['name'] }}</div>

                                <div class="ex-cov-meta">
                                    <span>{{ number_format($l2['count'], 0, '.', ' ') }}</span>
                                    @if($l2['is_custom'])
                                        <button type="button"
                                                wire:click="resetCover({{ $l2['id'] }})"
                                                style="color: #dc2626; font-weight: 600; background: none; border: 0; padding: 0; cursor: pointer; font-size: 11px;">
                                            Сбросить
                                        </button>
                                    @endif
                                </div>

                                @if($l2['l3_total'] > 0)
                                    <button type="button"
                                            wire:click="toggleL2({{ $l2['id'] }})"
                                            class="ex-cov-btn ex-cov-btn--tiny">
                                        {{ $l2['expanded'] ? 'Скрыть L3 ▴' : 'L3 (' . $l2['l3_total'] . ') ▾' }}
                                    </button>
                                @endif
                            </div>
                        @endforeach
                    </div>

                    {{-- Раскрытые подкатегории L3 --}}
                    @foreach($sec['children'] as $l2)
                        @if($l2['expanded'] && !empty($l2['l3_items']))
                            <div class="ex-cov-l3-box" wire:key="l3-box-{{ $l2['id'] }}">
                                <div class="ex-cov-l3-title">
                                    {{ $sec['name'] }} → {{ $l2['name'] }} (подкатегории L3)
                                </div>
                                <div class="ex-cov-grid">
                                    @foreach($l2['l3_items'] as $l3)
                                        <div class="ex-cov-card" wire:key="l3-{{ $l3['id'] }}">
                                            <div class="ex-cov-thumb"
                                                 wire:click="openPicker({{ $l3['id'] }}, @js($l3['breadcrumb']), @js($l3['preview']))">
                                                @if($l3['preview'] !== '')
                                                    <img src="{{ $l3['preview'] }}" alt="{{ $l3['name'] }}" loading="lazy" referrerpolicy="no-referrer">
                                                @else
                                                    <div class="ex-cov-empty-ph">Нет фото</div>
                                                @endif
                                                <span class="ex-cov-badge {{ $l3['is_custom'] ? 'ex-cov-badge--manual' : ($l3['preview'] !== '' ? 'ex-cov-badge--auto' : 'ex-cov-badge--missing') }}">
                                                    {{ $l3['is_custom'] ? 'Ручная' : ($l3['preview'] !== '' ? 'Авто' : 'Нет') }}
                                                </span>
                                                <div class="ex-cov-hover-cta">Заменить фото</div>
                                            </div>
                                            <div class="ex-cov-name">{{ $l3['name'] }}</div>
                                            <div class="ex-cov-meta">
                                                <span>{{ number_format($l3['count'], 0, '.', ' ') }}</span>
                                                @if($l3['is_custom'])
                                                    <button type="button"
                                                            wire:click="resetCover({{ $l3['id'] }})"
                                                            style="color: #dc2626; font-weight: 600; background: none; border: 0; padding: 0; cursor: pointer; font-size: 11px;">
                                                        Сбросить
                                                    </button>
                                                @endif
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @endif
                    @endforeach
                @endif
            </div>
        @empty
            <div class="ex-cov-section" style="text-align: center; color: #71717a; padding: 32px;">
                По выбранным фильтрам категории не найдены.
            </div>
        @endforelse
    </div>

    {{-- Модальное окно выбора фото из реальных товаров категории --}}
    @if($selectedCategoryId && $this->selectedCategory)
        <div class="ex-cov-modal-bg" wire:click.self="closePicker">
            <div class="ex-cov-modal">
                <div class="ex-cov-modal-hd">
                    <div style="display: flex; align-items: center; gap: 12px; min-width: 0;">
                        <div style="width: 48px; height: 54px; flex: 0 0 48px; border-radius: 10px; background: #f0f0f2; overflow: hidden;">
                            @if($selectedLivePreview !== '')
                                <img src="{{ $selectedLivePreview }}" alt="" style="width: 100%; height: 100%; object-fit: cover; object-position: center top;">
                            @endif
                        </div>
                        <div style="min-width: 0;">
                            <div style="font-size: 15px; font-weight: 700;">{{ $selectedBreadcrumb }}</div>
                            <div style="font-size: 12px; color: #71717a;">
                                slug: <code>{{ $this->selectedCategory->slug }}</code> · кликните на удачный товар ниже, чтобы закрепить обложку
                            </div>
                        </div>
                    </div>

                    <button type="button" wire:click="closePicker" class="ex-cov-btn">Закрыть ✕</button>
                </div>

                <div class="ex-cov-modal-bd">
                    <div style="display: flex; flex-wrap: wrap; gap: 8px;">
                        <input type="text"
                               wire:model.live.debounce.350ms="candidateSearch"
                               placeholder="Найти товар внутри категории (бренд или название: dior, air max, jacket, lego)..."
                               class="ex-cov-input"
                               style="flex: 1 1 280px;">
                    </div>

                    <div style="display: flex; flex-wrap: wrap; gap: 8px; align-items: center;">
                        <input type="text"
                               wire:model="manualUrl"
                               placeholder="Или вставьте свой URL картинки (/images/... или https://...)"
                               class="ex-cov-input"
                               style="flex: 1 1 260px;">
                        <button type="button" wire:click="saveManualUrl" class="ex-cov-btn ex-cov-btn--primary">
                            Сохранить URL
                        </button>
                        @if(!empty($this->selectedCategory->custom_image_url))
                            <button type="button" wire:click="resetCover({{ $this->selectedCategory->id }})" class="ex-cov-btn ex-cov-btn--danger">
                                Сбросить в авто
                            </button>
                        @endif
                    </div>

                    <div style="display: flex; flex-direction: column; gap: 6px; padding: 10px 12px; border-radius: 12px; background: #f8fafc; border: 1px dashed #cbd5e1;">
                        <div style="display: flex; flex-wrap: wrap; gap: 8px; align-items: center;">
                            <input type="file"
                                   wire:model="coverUpload"
                                   accept=".webp,image/webp"
                                   style="font-size: 12.5px; flex: 1 1 220px;">
                            <button type="button"
                                    wire:click="uploadCover"
                                    wire:loading.attr="disabled"
                                    wire:target="coverUpload,uploadCover"
                                    class="ex-cov-btn ex-cov-btn--primary">
                                <span wire:loading.remove wire:target="coverUpload,uploadCover">Загрузить WebP</span>
                                <span wire:loading wire:target="coverUpload,uploadCover">Загрузка...</span>
                            </button>
                        </div>
                        <div style="font-size: 11.5px; color: #64748b;">
                            Формат: .webp (до 2 МБ) · Точный размер: 420×480 px (пропорция 7:8, мин. 280×320 px, фокус по верхнему краю)
                        </div>
                        @error('coverUpload')
                            <div style="font-size: 12px; color: #dc2626; font-weight: 600;">{{ $message }}</div>
                        @enderror
                    </div>

                    @if(!empty($candidates))
                        <div class="ex-cov-cand-grid">
                            @foreach($candidates as $cand)
                                @php
                                    $isPicked = $manualUrl !== '' && $manualUrl === $cand['url'];
                                @endphp
                                <button type="button"
                                        wire:key="cand-{{ $cand['id'] }}"
                                        wire:click="pickCover(@js($cand['url']))"
                                        class="ex-cov-cand {{ $isPicked ? 'is-picked' : '' }}">
                                    <div class="ex-cov-cand-img">
                                        <img src="{{ $cand['preview'] }}" alt="{{ $cand['name'] }}" loading="lazy" referrerpolicy="no-referrer">
                                    </div>
                                    <div class="ex-cov-cand-brand">{{ $cand['brand'] ?: $cand['feed'] }}</div>
                                    <div class="ex-cov-cand-name">{{ $cand['name'] }}</div>
                                </button>
                            @endforeach
                        </div>

                        @if(count($candidates) >= $candidateLimit && $candidateLimit < 96)
                            <div style="text-align: center; padding-top: 4px;">
                                <button type="button" wire:click="loadMoreCandidates" class="ex-cov-btn">
                                    Показать ещё 24 товара
                                </button>
                            </div>
                        @endif
                    @else
                        <div style="text-align: center; color: #71717a; padding: 24px 0; font-size: 13px;">
                            Товары по этому запросу не найдены.
                        </div>
                    @endif
                </div>
            </div>
        </div>
    @endif
</x-filament-panels::page>
