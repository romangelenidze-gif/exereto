@props([
    'priceRange' => null,
    'filters' => [],
    'compact' => false,
])

@php
    $currency = app(\App\Services\CurrencyService::class);
    $isGel = $currency->isGel();
    $symbol = $currency->symbol();
    $locale = app()->getLocale();

    $ui = match ($locale) {
        'ka' => [
            'price' => 'ფასი',
            'to' => 'მდე',
            'from' => 'დან',
            'up_to' => ':val-მდე',
            'above' => ':val-დან',
            'presets' => 'ფასის დიაპაზონები',
            'reset' => 'განულება',
            'discount' => 'მხოლოდ ფასდაკლებით',
            'items' => 'ნივთი',
        ],
        'en' => [
            'price' => 'Price',
            'to' => 'to',
            'from' => 'from',
            'up_to' => 'Up to :val',
            'above' => ':val+',
            'presets' => 'Price ranges',
            'reset' => 'Reset price',
            'discount' => 'Discounts only',
            'items' => 'items',
        ],
        'el' => [
            'price' => 'Τιμή',
            'to' => 'μέχρι',
            'from' => 'από',
            'up_to' => 'Έως :val',
            'above' => 'Από :val',
            'presets' => 'Εύρος τιμής',
            'reset' => 'Επαναφορά',
            'discount' => 'Μόνο με έκπτωση',
            'items' => 'προϊόντα',
        ],
        default => [
            'price' => 'Цена',
            'to' => 'до',
            'from' => 'от',
            'up_to' => 'До :val',
            'above' => 'От :val и выше',
            'presets' => 'Готовые диапазоны',
            'reset' => 'Сбросить цену',
            'discount' => 'Только со скидкой',
            'items' => 'товаров',
        ],
    };

    $niceRound = static function (float $val): int {
        if ($val <= 25) {
            return max(5, (int) (round($val / 5) * 5));
        }
        if ($val <= 100) {
            return (int) (round($val / 10) * 10);
        }
        if ($val <= 300) {
            return (int) (round($val / 25) * 25);
        }
        if ($val <= 1000) {
            return (int) (round($val / 50) * 50);
        }
        if ($val <= 3000) {
            return (int) (round($val / 100) * 100);
        }

        return (int) (round($val / 250) * 250);
    };

    $hasHistogram = is_array($priceRange)
        && !empty($priceRange['buckets'])
        && (($priceRange['cap'] ?? 0) > ($priceRange['min'] ?? 0));

    $dispMin = 0;
    $dispCap = $isGel ? 500 : 150;
    $hasOverflow = false;
    $bars = [];

    if ($hasHistogram) {
        $dispMin = (int) floor($currency->convert((float) $priceRange['min']));
        $dispCap = max($dispMin + 10, (int) ceil($currency->convert((float) $priceRange['cap'])));
        $hasOverflow = (bool) ($priceRange['has_overflow'] ?? false);

        $rawBuckets = (array) $priceRange['buckets'];
        $maxCount = max(1, ...array_map(static fn (array $b): int => (int) ($b['count'] ?? 0), $rawBuckets));

        foreach ($rawBuckets as $b) {
            $cnt = (int) ($b['count'] ?? 0);
            $bMin = (int) floor($currency->convert((float) ($b['min'] ?? 0)));
            $bMax = isset($b['max']) && $b['max'] !== null
                ? (int) ceil($currency->convert((float) $b['max']))
                : null;
            $pct = $cnt > 0 ? max(10, (int) round(($cnt / $maxCount) * 100)) : 0;

            $bars[] = [
                'min' => $bMin,
                'max' => $bMax,
                'count' => $cnt,
                'pct' => $pct,
                'overflow' => (bool) ($b['overflow'] ?? false),
            ];
        }
    }

    $presets = [];
    if ($hasHistogram) {
        $span = $dispCap - $dispMin;
        $rawBreaks = [
            $niceRound($dispMin + $span * 0.22),
            $niceRound($dispMin + $span * 0.48),
            $niceRound($dispMin + $span * 0.75),
        ];
        $breaks = [];
        foreach ($rawBreaks as $br) {
            if ($br > $dispMin + 2 && $br < $dispCap - 2 && !in_array($br, $breaks, true)) {
                $breaks[] = $br;
            }
        }
        sort($breaks);

        if ($breaks !== []) {
            $first = $breaks[0];
            $presets[] = [
                'min' => '',
                'max' => $first,
                'label' => str_replace(':val', $first . ' ' . $symbol, $ui['up_to']),
            ];

            for ($i = 0; $i < count($breaks) - 1; $i++) {
                $a = $breaks[$i];
                $b = $breaks[$i + 1];
                $presets[] = [
                    'min' => $a,
                    'max' => $b,
                    'label' => "{$a} – {$b} {$symbol}",
                ];
            }

            $last = end($breaks);
            if ($hasOverflow) {
                $presets[] = [
                    'min' => $last,
                    'max' => $dispCap,
                    'label' => "{$last} – {$dispCap} {$symbol}",
                ];
                $presets[] = [
                    'min' => $dispCap,
                    'max' => '',
                    'label' => str_replace(':val', $dispCap . ' ' . $symbol, $ui['above']),
                ];
            } else {
                $presets[] = [
                    'min' => $last,
                    'max' => '',
                    'label' => str_replace(':val', $last . ' ' . $symbol, $ui['above']),
                ];
            }
        }
    }

    if ($presets === []) {
        $defaults = $isGel ? [150, 300, 500] : [50, 100, 150];
        $presets = [
            ['min' => '', 'max' => $defaults[0], 'label' => str_replace(':val', $defaults[0] . ' ' . $symbol, $ui['up_to'])],
            ['min' => $defaults[0], 'max' => $defaults[1], 'label' => "{$defaults[0]} – {$defaults[1]} {$symbol}"],
            ['min' => $defaults[1], 'max' => $defaults[2], 'label' => "{$defaults[1]} – {$defaults[2]} {$symbol}"],
            ['min' => $defaults[2], 'max' => '', 'label' => str_replace(':val', $defaults[2] . ' ' . $symbol, $ui['above'])],
        ];
    }

    $activeMin = isset($filters['min_price']) && $filters['min_price'] !== '' && $filters['min_price'] !== null
        ? (int) round((float) $filters['min_price'])
        : null;
    $activeMax = isset($filters['max_price']) && $filters['max_price'] !== '' && $filters['max_price'] !== null
        ? (int) round((float) $filters['max_price'])
        : null;

    $initMin = $activeMin !== null ? max($dispMin, min($dispCap, $activeMin)) : $dispMin;
    $initMax = $activeMax !== null ? max($initMin, min($dispCap, $activeMax)) : $dispCap;
@endphp

@once
<style>
    .ex-price-hist {
        position: relative;
        height: 46px;
        display: flex;
        align-items: flex-end;
        gap: 2px;
        padding: 0 7px;
        user-select: none;
    }
    .ex-price-bar {
        flex: 1 1 0%;
        min-width: 0;
        border-radius: 3px 3px 0 0;
        transition: background-color 0.15s ease;
    }
    .ex-price-bar--on {
        background-color: #d5d9e2;
    }
    .ex-price-bar--off {
        background-color: #eceef2;
    }
    .ex-slider-wrap {
        position: relative;
        height: 22px;
        margin-top: -11px;
        display: flex;
        align-items: center;
        user-select: none;
    }
    .ex-slider-track {
        position: relative;
        width: 100%;
        height: 3px;
        border-radius: 9999px;
        background-color: #d5d9e2;
    }
    .ex-slider-fill {
        position: absolute;
        top: 0;
        bottom: 0;
        border-radius: 9999px;
        background-color: #2f55c8;
    }
    .ex-range-input {
        -webkit-appearance: none;
        appearance: none;
        position: absolute;
        left: 0;
        right: 0;
        top: 0;
        width: 100%;
        height: 22px;
        margin: 0;
        padding: 0;
        background: transparent;
        pointer-events: none;
        outline: none;
    }
    .ex-range-input::-webkit-slider-thumb {
        -webkit-appearance: none;
        appearance: none;
        pointer-events: auto;
        width: 18px;
        height: 18px;
        border-radius: 9999px;
        background: #2f55c8;
        border: 2.5px solid #ffffff;
        box-shadow: 0 1px 4px rgba(0, 0, 0, 0.28);
        cursor: grab;
        transition: transform 0.12s ease, background-color 0.12s ease;
    }
    .ex-range-input::-webkit-slider-thumb:active {
        cursor: grabbing;
        transform: scale(1.12);
    }
    .ex-range-input::-moz-range-thumb {
        pointer-events: auto;
        width: 18px;
        height: 18px;
        border-radius: 9999px;
        background: #2f55c8;
        border: 2.5px solid #ffffff;
        box-shadow: 0 1px 4px rgba(0, 0, 0, 0.28);
        cursor: grab;
        transition: transform 0.12s ease, background-color 0.12s ease;
    }
    .ex-range-input::-webkit-slider-runnable-track {
        background: transparent;
        height: 3px;
    }
    .ex-range-input::-moz-range-track {
        background: transparent;
        height: 3px;
    }
    .ex-price-dropdown {
        position: absolute;
        left: 0;
        top: 44px;
        width: 224px;
        z-index: 50;
    }
    .ex-price-num::-webkit-outer-spin-button,
    .ex-price-num::-webkit-inner-spin-button {
        -webkit-appearance: none;
        margin: 0;
    }
    .ex-price-num {
        -moz-appearance: textfield;
    }
</style>
@endonce

<div class="space-y-3 border-t border-black/[0.05] pt-4"
     x-data="{
        boundMin: {{ $dispMin }},
        boundCap: {{ $dispCap }},
        hasOverflow: @js($hasOverflow),
        symbol: @js($symbol),
        bars: @js($bars),
        presets: @js($presets),
        sliderMin: {{ $initMin }},
        sliderMax: {{ $initMax }},
        inputMin: @js($activeMin !== null ? (string) $activeMin : ''),
        inputMax: @js($activeMax !== null ? (string) $activeMax : ''),
        origMin: @js($activeMin !== null ? (string) $activeMin : ''),
        origMax: @js($activeMax !== null ? (string) $activeMax : ''),
        openPresets: false,

        get hasActivePrice() {
            return this.inputMin !== '' || this.inputMax !== '';
        },
        get minPct() {
            const span = Math.max(1, this.boundCap - this.boundMin);
            return Math.max(0, Math.min(100, ((this.sliderMin - this.boundMin) / span) * 100));
        },
        get maxPct() {
            const span = Math.max(1, this.boundCap - this.boundMin);
            return Math.max(0, Math.min(100, ((this.sliderMax - this.boundMin) / span) * 100));
        },
        get minPlaceholder() {
            return this.boundMin + ' ' + this.symbol;
        },
        get maxPlaceholder() {
            return this.boundCap + (this.hasOverflow ? '+ ' : ' ') + this.symbol;
        },
        isBarActive(bar) {
            if (bar.overflow) {
                return this.sliderMax >= this.boundCap;
            }
            const bMax = bar.max !== null ? bar.max : this.boundCap;
            return bMax >= this.sliderMin && bar.min <= this.sliderMax;
        },
        onSlideMin(e) {
            let v = Math.round(Number(e.target.value));
            if (v > this.sliderMax) {
                v = this.sliderMax;
                e.target.value = String(v);
            }
            this.sliderMin = v;
            this.inputMin = v <= this.boundMin ? '' : String(v);
        },
        onSlideMax(e) {
            let v = Math.round(Number(e.target.value));
            if (v < this.sliderMin) {
                v = this.sliderMin;
                e.target.value = String(v);
            }
            this.sliderMax = v;
            this.inputMax = v >= this.boundCap ? '' : String(v);
        },
        syncAndSubmit() {
            if (this.inputMin === this.origMin && this.inputMax === this.origMax) {
                return;
            }
            const form = this.$el.closest('form');
            if (!form) return;
            this.$refs.minPriceInput.value = this.inputMin;
            this.$refs.maxPriceInput.value = this.inputMax;
            form.submit();
        },
        applyManualInput() {
            const minNum = this.inputMin !== '' ? Math.max(0, Math.round(Number(this.inputMin))) : null;
            const maxNum = this.inputMax !== '' ? Math.max(0, Math.round(Number(this.inputMax))) : null;
            if (minNum !== null && maxNum !== null && minNum > maxNum) {
                this.inputMin = String(maxNum);
                this.inputMax = String(minNum);
            } else {
                this.inputMin = minNum !== null ? String(minNum) : '';
                this.inputMax = maxNum !== null ? String(maxNum) : '';
            }
            this.syncAndSubmit();
        },
        selectPreset(p) {
            this.inputMin = p.min !== '' ? String(p.min) : '';
            this.inputMax = p.max !== '' ? String(p.max) : '';
            this.openPresets = false;
            const form = this.$el.closest('form');
            if (!form) return;
            this.$refs.minPriceInput.value = this.inputMin;
            this.$refs.maxPriceInput.value = this.inputMax;
            form.submit();
        },
        resetPrice() {
            this.inputMin = '';
            this.inputMax = '';
            this.sliderMin = this.boundMin;
            this.sliderMax = this.boundCap;
            this.openPresets = false;
            const form = this.$el.closest('form');
            if (!form) return;
            this.$refs.minPriceInput.value = '';
            this.$refs.maxPriceInput.value = '';
            form.submit();
        }
     }"
     @click.outside="openPresets = false">

    {{-- Заголовок + быстрый сброс --}}
    <div class="flex items-center justify-between gap-2">
        <div class="{{ $compact ? 'text-xs font-bold' : 'app-text-xs font-semibold' }} uppercase tracking-wider text-[#1d1d1f]">
            {{ $ui['price'] }}, {{ $symbol }}
        </div>
        <button type="button"
                x-show="hasActivePrice"
                x-cloak
                @click="resetPrice()"
                class="text-[11px] font-medium text-[#0066cc] hover:underline cursor-pointer">
            {{ $ui['reset'] }}
        </button>
    </div>

    <input type="hidden" name="min_price" x-ref="minPriceInput" value="{{ $activeMin !== null ? (string) $activeMin : '' }}">
    <input type="hidden" name="max_price" x-ref="maxPriceInput" value="{{ $activeMax !== null ? (string) $activeMax : '' }}">

    {{-- Гистограмма + двойной ползунок --}}
    @if($hasHistogram)
        <div style="padding-top: 4px; padding-bottom: 4px;">
            <div class="ex-price-hist">
                <template x-for="(bar, idx) in bars" :key="idx">
                    <div class="ex-price-bar"
                         :class="isBarActive(bar) ? 'ex-price-bar--on' : 'ex-price-bar--off'"
                         :style="'height:' + (bar.pct > 0 ? bar.pct : 0) + '%'"
                         :title="(bar.overflow ? (bar.min + '+ ' + symbol) : (bar.min + '–' + bar.max + ' ' + symbol)) + ' (' + bar.count + ' ' + @js($ui['items']) + ')'">
                    </div>
                </template>
            </div>

            <div class="ex-slider-wrap">
                <div class="ex-slider-track">
                    <div class="ex-slider-fill"
                         :style="'left:' + minPct + '%; right:' + (100 - maxPct) + '%'"></div>
                </div>

                <input type="range"
                       min="{{ $dispMin }}"
                       max="{{ $dispCap }}"
                       step="1"
                       :value="sliderMin"
                       :style="'z-index:' + (sliderMin >= boundCap - Math.max(1, (boundCap - boundMin) * 0.1) ? 30 : 20)"
                       @input="onSlideMin($event)"
                       @change="syncAndSubmit()"
                       aria-label="{{ $ui['from'] }}"
                       class="ex-range-input">

                <input type="range"
                       min="{{ $dispMin }}"
                       max="{{ $dispCap }}"
                       step="1"
                       :value="sliderMax"
                       style="z-index: 25;"
                       @input="onSlideMax($event)"
                       @change="syncAndSubmit()"
                       aria-label="{{ $ui['to'] }}"
                       class="ex-range-input">
            </div>
        </div>
    @endif

    {{-- Компактная строка: [v дропдаун пресетов] [от] до [до] --}}
    <div class="relative flex items-center gap-1.5">
        <button type="button"
                @click="openPresets = !openPresets"
                :class="openPresets ? 'border-[#0066cc] text-[#0066cc] bg-white' : 'border-black/15 text-[#424245] bg-white hover:border-black/35'"
                class="w-9 h-9 rounded-full border flex items-center justify-center shrink-0 transition-colors cursor-pointer"
                title="{{ $ui['presets'] }}"
                aria-label="{{ $ui['presets'] }}">
            <svg class="w-3.5 h-3.5 transition-transform duration-150"
                 :class="openPresets ? 'rotate-180' : ''"
                 fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2">
                <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
            </svg>
        </button>

        <input type="number"
               min="0"
               inputmode="numeric"
               x-model="inputMin"
               :placeholder="minPlaceholder"
               @keydown.enter.prevent="applyManualInput()"
               @blur="applyManualInput()"
               class="ex-price-num w-full min-w-0 h-9 px-2.5 text-center text-xs font-medium text-[#1d1d1f] placeholder:text-[#6e6e73] rounded-full bg-white border border-black/15 focus:border-[#0066cc] outline-none tabular-nums">

        <span class="text-[11px] text-[#6e6e73] shrink-0">{{ $ui['to'] }}</span>

        <input type="number"
               min="0"
               inputmode="numeric"
               x-model="inputMax"
               :placeholder="maxPlaceholder"
               @keydown.enter.prevent="applyManualInput()"
               @blur="applyManualInput()"
               class="ex-price-num w-full min-w-0 h-9 px-2.5 text-center text-xs font-medium text-[#1d1d1f] placeholder:text-[#6e6e73] rounded-full bg-white border border-black/15 focus:border-[#0066cc] outline-none tabular-nums">

        {{-- Всплывающий дропдаун с готовыми интервалами цен --}}
        <div x-show="openPresets"
             x-cloak
             x-transition.opacity.duration.120ms
             class="ex-price-dropdown rounded-2xl bg-white border border-black/10 shadow-xl py-1.5 overflow-hidden">
            <div class="px-3 py-1.5 text-[11px] font-semibold uppercase tracking-wider text-[#6e6e73] border-b border-black/[0.05]">
                {{ $ui['presets'] }}
            </div>
            <template x-for="(p, i) in presets" :key="i">
                <button type="button"
                        @click="selectPreset(p)"
                        :class="(String(p.min) === inputMin && String(p.max) === inputMax) ? 'bg-[#f5f5f7] text-[#0066cc] font-semibold' : 'text-[#1d1d1f] hover:bg-[#f5f5f7]'"
                        class="w-full text-left px-3 py-2 text-xs transition-colors cursor-pointer flex items-center justify-between">
                    <span x-text="p.label"></span>
                </button>
            </template>
            <template x-if="hasActivePrice">
                <button type="button"
                        @click="resetPrice()"
                        class="w-full text-left px-3 py-2 text-xs text-red-600 hover:bg-red-50 border-t border-black/[0.05] font-medium cursor-pointer">
                    {{ $ui['reset'] }}
                </button>
            </template>
        </div>
    </div>

    {{-- Только со скидкой --}}
    <label class="flex items-center gap-2.5 pt-1 cursor-pointer {{ $compact ? 'text-xs' : 'app-text-sub text-sm' }} font-medium text-red-600">
        <input type="checkbox" name="discount" value="1" @checked(!empty($filters['discount'])) onchange="this.form.submit()"
               class="rounded border-zinc-300 text-[#0066cc] focus:ring-[#0066cc]">
        <span>{{ $ui['discount'] }}</span>
    </label>
</div>