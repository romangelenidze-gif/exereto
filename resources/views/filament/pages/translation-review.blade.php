<x-filament-panels::page>
    <style>
        .tr-tools,.tr-actions,.tr-tags{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
        .tr-tools strong{margin-inline-end:auto}
        .tr-input{border:1px solid #8885;border-radius:12px;padding:10px 14px;background:transparent;font:inherit;color:inherit;max-width:100%}
        .tr-input:focus{outline:2px solid #4374ec;outline-offset:2px}
        .tr-grid{display:grid;grid-template-columns:minmax(180px,26%) minmax(0,1fr);gap:28px;align-items:start}
        .tr-grid img{width:100%;aspect-ratio:4/5;object-fit:contain;background:white;border-radius:14px}
        .tr-copy{display:grid;gap:16px;overflow-wrap:anywhere;min-width:0}
        .tr-languages{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,290px),1fr));gap:18px}
        .tr-panel{padding:16px;border:1px solid #8884;border-radius:14px;grid-template-rows:auto 1fr auto auto;align-content:start}
        .tr-panel textarea{min-height:135px}
        .tr-label{display:block;font-size:13px;font-weight:600;opacity:.72;margin-bottom:6px}
        .tr-tags span{font-size:13px;border-radius:20px;padding:5px 12px;background:#e6a10c24}
        .tr-copy textarea{width:100%;resize:vertical;min-height:110px}
        .tr-actions{border-top:1px solid #8883;padding-top:18px}
        .tr-empty{padding:32px 0;text-align:center}
        .tr-error{color:#dc2626;font-size:14px}
        @media(max-width:720px){.tr-grid{grid-template-columns:1fr;gap:16px}.tr-grid img{height:150px}.tr-actions>*{width:100%}}
    </style>
    <div class="tr-tools">
        <strong>Товаров на проверке · {{ $remaining }}</strong>
        <x-filament::button color="gray" wire:click="$toggle('english')">{{ $english ? (config('services.gemini.georgian_titles') ? 'Грузинский и русский' : 'Русский и английский') : 'Только английский' }}</x-filament::button>
        <select class="tr-input" aria-label="Фид" wire:model.live="feedFilter">
            <option value="">Все фиды</option>
            @foreach ($feeds->push($feedFilter)->filter()->unique() as $feed)
                <option value="{{ $feed }}">{{ $feed }}</option>
            @endforeach
        </select>
        <x-filament::button color="gray" wire:click="refreshQueue">Обновить</x-filament::button>
    </div>
    <x-filament::section>
        @if ($row)
            <div class="tr-grid" wire:key="review-{{ $row->id }}">
                <div class="tr-copy">
                    @if ($product?->image_url)
                        <img src="{{ \App\Services\ImageProxyService::url($product->image_url) }}" alt="{{ $row->source }}">
                    @endif
                    <div><strong>{{ $row->feed }}</strong> · {{ $row->sku }}</div>
                    @if ($product)
                        <div>{{ $product->category_path }}</div>
                        <x-filament::link :href="$product->detailUrl()" target="_blank" rel="noopener">Открыть товар ↗</x-filament::link>
                    @endif
                </div>
                <div class="tr-copy">
                    <div><span class="tr-label">Оригинал</span>{{ $row->source }}</div>
                    @if ($product)
                        <div class="tr-languages">
                            @foreach ($locales as $lang)
                                @php($entry = $translations[$lang] ?? null)
                                <form class="tr-copy tr-panel" wire:key="review-{{ $revision }}-{{ $lang }}" wire:submit="confirm('{{ $lang }}')">
                                    <div>
                                        <strong>{{ ['ka' => 'Грузинский', 'ru' => 'Русский', 'en' => 'Английский'][$lang] }}</strong>
                                        <span class="tr-label">{{ match ($entry?->status) {
                                            'review' => 'На проверке', 'automatic' => 'Опубликовано автоматически',
                                            'confirmed' => 'Подтверждено редактором', default => 'Без записи в памяти',
                                        } }}</span>
                                        <div class="tr-tags">
                                            @foreach ($reasons[$lang] ?? [] as $reason)
                                                <span>{{ $reason }}</span>
                                            @endforeach
                                        </div>
                                    </div>
                                    <div><span class="tr-label">{{ $entry?->status === 'review' ? 'Предложенный перевод' : 'Текущее название' }}</span>{{ $entry?->title ?? $initial[$lang] ?? '—' }}</div>
                                    @if (isset($suggestions[$lang]) && (! $entry || $entry->status === 'review'))
                                        <div>
                                            <span class="tr-label">Подтверждено для трёх и более брендов</span>
                                            <div lang="{{ $lang }}">{{ $suggestions[$lang] }}</div>
                                            <x-filament::button type="button" color="gray" outlined wire:click="useSuggestion('{{ $lang }}')" wire:confirm="Заменить черновик {{ strtoupper($lang) }} подсказкой?" wire:loading.attr="disabled">Вставить в черновик</x-filament::button>
                                        </div>
                                    @endif
                                    <label>
                                        <span class="tr-label">Ваш перевод · {{ strtoupper($lang) }}</span>
                                        <textarea class="tr-input" lang="{{ $lang }}" wire:model="drafts.{{ $lang }}" maxlength="1000" required wire:loading.attr="readonly"></textarea>
                                    </label>
                                    @error('drafts.'.$lang) <p role="alert" class="tr-error">{{ $message }}</p> @enderror
                                    @if ($canApproveSimilar[$lang] ?? false)
                                        <span class="tr-label">Без правок также одобрятся похожие переводы {{ strtoupper($lang) }} в этой категории по всем фидам.</span>
                                    @endif
                                    <div class="tr-actions">
                                        <x-filament::button type="submit" wire:loading.attr="disabled">Подтвердить {{ strtoupper($lang) }}</x-filament::button>
                                        @if (! $entry || $entry->status === 'review')
                                            <x-filament::button type="button" color="gray" wire:click="retryTranslation('{{ $lang }}')" wire:confirm="Заменить черновик {{ strtoupper($lang) }}? Будет использован один запрос Gemini." wire:loading.attr="disabled">Перевести повторно</x-filament::button>
                                        @endif
                                    </div>
                                </form>
                            @endforeach
                        </div>
                    @else
                        <p>Товар удалён или оригинал изменился. Эта версия недоступна для сохранения.</p>
                    @endif
                    <div class="tr-actions">
                        <x-filament::button type="button" color="gray" outlined wire:click="skip" wire:loading.attr="disabled">Следующий товар →</x-filament::button>
                    </div>
                </div>
            </div>
        @else
            <div class="tr-empty">{{ $remaining ? 'Запись уже обработана. Обновите очередь.' : 'Нет переводов на проверке по выбранным фильтрам.' }}</div>
        @endif
    </x-filament::section>
    <x-filament::section heading="Добавить товар на проверку" collapsible collapsed>
        <form class="tr-tools" wire:submit="addProduct">
            <input class="tr-input" aria-label="Код фида" placeholder="Фид, например hionidis" wire:model="merchant" required maxlength="64">
            <input class="tr-input" aria-label="Артикул" placeholder="Артикул (SKU)" wire:model="sku" required maxlength="64">
            <x-filament::button type="submit" color="gray">Добавить {{ strtoupper($locales[0]) }}</x-filament::button>
            @if (count($locales) > 1)
                <x-filament::button type="button" wire:click="addProduct('{{ $locales[1] }}')" color="gray">Добавить {{ strtoupper($locales[1]) }}</x-filament::button>
            @endif
            @error('sku') <p role="alert" class="tr-error">{{ $message }}</p> @enderror
        </form>
    </x-filament::section>
</x-filament-panels::page>
