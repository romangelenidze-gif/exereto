@props([
    'history' => [],
    'currentPrice' => 0,
    'priceKey' => '',
    'feed' => '',
    'sku' => '',
    'title' => '',
])

@php
    $currency = app(\App\Services\CurrencyService::class);
    $isGel = $currency->isGel();
    $symbol = $isGel ? '₾' : '€';
    $multiplier = 1.0;

    if ($isGel) {
        if (method_exists($currency, 'getRate')) {
            $multiplier = (float) $currency->getRate();
        } elseif (method_exists($currency, 'rate')) {
            $multiplier = (float) $currency->rate();
        } else {
            $raw = preg_replace('/[^\d.,]/', '', $currency->format(100.0));
            $val = (float) str_replace(',', '.', (string) $raw);
            if ($val > 10) {
                $multiplier = $val / 100.0;
            }
        }
    }

    $todayStr = now()->toDateString();
    $points = [];
    foreach ((array) $history as $row) {
        $pEur = round((float) ($row['price'] ?? 0), 2);
        if ($pEur <= 0) {
            continue;
        }
        $points[] = [
            'date' => (string) $row['date'],
            'eur' => $pEur,
            'val' => round($pEur * $multiplier, 2),
        ];
    }

    $currEur = round((float) $currentPrice, 2);
    if ($currEur > 0) {
        if ($points === []) {
            $points[] = [
                'date' => $todayStr,
                'eur' => $currEur,
                'val' => round($currEur * $multiplier, 2),
            ];
        } else {
            $last = $points[count($points) - 1];
            if ($last['date'] !== $todayStr) {
                $points[] = [
                    'date' => $todayStr,
                    'eur' => $currEur,
                    'val' => round($currEur * $multiplier, 2),
                ];
            }
        }
    }

    $currentFormatted = $currency->format($currEur);
    $locale = app()->getLocale();
    $jsLocale = match ($locale) {
        'ka' => 'ka-GE',
        'ru' => 'ru-RU',
        default => 'en-GB',
    };
@endphp

<div x-data="{
        open: false,
        period: 'all',
        hoveredIdx: null,
        points: @js($points),
        symbol: @js($symbol),
        jsLocale: @js($jsLocale),
        pk: @js((string) $priceKey),
        feed: @js((string) $feed),
        sku: @js((string) $sku),
        currEur: @js($currEur),
        W: 640,
        H: 230,
        padL: 58,
        padR: 18,
        padT: 22,
        padB: 32,

        get filtered() {
            if (!this.points.length) return [];
            if (this.period === 'all') return this.points;
            const days = this.period === '1m' ? 30 : (this.period === '3m' ? 90 : 180);
            const cutoff = new Date();
            cutoff.setDate(cutoff.getDate() - days);
            const cutStr = cutoff.toISOString().slice(0, 10);
            const sub = this.points.filter((p) => p.date >= cutStr);
            if (sub.length >= 2) return sub;
            return this.points.slice(-Math.min(this.points.length, 2));
        },

        get hasChart() {
            return this.filtered.length >= 2;
        },

        get minVal() {
            if (!this.filtered.length) return 0;
            return Math.min(...this.filtered.map((p) => p.val));
        },

        get maxVal() {
            if (!this.filtered.length) return 0;
            return Math.max(...this.filtered.map((p) => p.val));
        },

        get bounds() {
            const mn = this.minVal;
            const mx = this.maxVal;
            const span = mx - mn;
            const pad = span > 0 ? span * 0.22 : Math.max(2, mn * 0.12);
            const yMin = Math.max(0, Math.floor((mn - pad) * 10) / 10);
            const yMax = Math.ceil((mx + pad) * 10) / 10;
            return { yMin, yMax: yMax <= yMin ? yMin + 10 : yMax };
        },

        get coords() {
            const list = this.filtered;
            const n = list.length;
            if (n < 2) return [];
            const { yMin, yMax } = this.bounds;
            const plotW = this.W - this.padL - this.padR;
            const plotH = this.H - this.padT - this.padB;

            const times = list.map((p) => new Date(p.date + 'T00:00:00Z').getTime());
            const tMin = times[0];
            const tMax = times[n - 1];
            const tSpan = Math.max(1, tMax - tMin);

            return list.map((p, idx) => {
                const ratioX = tMax > tMin ? (times[idx] - tMin) / tSpan : idx / (n - 1);
                const ratioY = (p.val - yMin) / (yMax - yMin);
                return {
                    ...p,
                    x: +(this.padL + ratioX * plotW).toFixed(1),
                    y: +(this.padT + (1 - ratioY) * plotH).toFixed(1),
                };
            });
        },

        get linePath() {
            const pts = this.coords;
            if (pts.length < 2) return '';
            return pts.map((p, i) => (i === 0 ? 'M' : 'L') + p.x + ' ' + p.y).join(' ');
        },

        get areaPath() {
            const pts = this.coords;
            if (pts.length < 2) return '';
            const baseY = this.H - this.padB;
            return this.linePath + ' L' + pts[pts.length - 1].x + ' ' + baseY + ' L' + pts[0].x + ' ' + baseY + ' Z';
        },

        get yTicks() {
            const { yMin, yMax } = this.bounds;
            const plotH = this.H - this.padT - this.padB;
            const steps = 4;
            const out = [];
            for (let i = 0; i <= steps; i++) {
                const ratio = i / steps;
                const val = yMin + (yMax - yMin) * (1 - ratio);
                out.push({
                    y: +(this.padT + ratio * plotH).toFixed(1),
                    label: this.fmt(val, true),
                });
            }
            return out;
        },

        get xTicks() {
            const pts = this.coords;
            if (pts.length < 2) return [];
            const maxLabels = 5;
            if (pts.length <= maxLabels) {
                return pts.map((p) => ({ x: p.x, label: this.fmtDate(p.date) }));
            }
            const out = [];
            for (let i = 0; i < maxLabels; i++) {
                const idx = Math.round((i / (maxLabels - 1)) * (pts.length - 1));
                out.push({ x: pts[idx].x, label: this.fmtDate(pts[idx].date) });
            }
            return out;
        },

        get activePoint() {
            const pts = this.coords;
            if (!pts.length) return null;
            if (this.hoveredIdx !== null && pts[this.hoveredIdx]) return pts[this.hoveredIdx];
            return pts[pts.length - 1];
        },

        fmt(val, compact = false) {
            const num = Number(val || 0);
            const str = compact ? Math.round(num).toString() : num.toFixed(2);
            return this.symbol === '€' ? (str + ' €') : (str + ' ₾');
        },

        fmtDate(dateStr) {
            try {
                const d = new Date(dateStr + 'T00:00:00');
                return d.toLocaleDateString(this.jsLocale, { day: 'numeric', month: 'short' });
            } catch (e) {
                return dateStr;
            }
        }
     }"
     @keydown.escape.window="open = false">

    {{-- Пилюля "История цены" под названием товара (как у Skroutz) --}}
    <button type="button"
            @click="open = true"
            class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full bg-[#f5f5f7] hover:bg-[#e8e8ed] border border-black/[0.06] text-[12.5px] font-semibold text-[#1d1d1f] transition-colors cursor-pointer">
        <svg class="w-3.5 h-3.5 text-[#515154]" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
            <rect x="3" y="13" width="4" height="8" rx="1.2" />
            <rect x="10" y="8" width="4" height="13" rx="1.2" />
            <rect x="17" y="4" width="4" height="17" rx="1.2" />
        </svg>
        <span>{{ __('История цены') }}</span>
    </button>

    {{-- Модальное окно графика --}}
    <template x-teleport="body">
        <div x-show="open"
             x-cloak
             x-transition:enter="transition ease-out duration-150"
             x-transition:enter-start="opacity-0"
             x-transition:enter-end="opacity-100"
             x-transition:leave="transition ease-in duration-100"
             x-transition:leave-start="opacity-100"
             x-transition:leave-end="opacity-0"
             class="fixed inset-0 z-50 flex items-center justify-center p-3 sm:p-5 bg-black/45">
            <div @click.outside="open = false"
                 class="relative w-full max-w-2xl rounded-3xl bg-white p-5 sm:p-7 shadow-[0_24px_64px_rgba(0,0,0,0.22)] border border-black/[0.08]">

                <div class="flex items-start justify-between gap-4">
                    <div class="min-w-0">
                        <h3 class="text-lg sm:text-xl font-bold text-[#1d1d1f] tracking-tight">
                            {{ __('История цены') }}
                        </h3>
                        <p class="mt-0.5 text-xs sm:text-sm text-[#6e6e73] truncate">{{ $title }}</p>
                    </div>
                    <button type="button"
                            @click="open = false"
                            aria-label="{{ __('Закрыть') }}"
                            class="w-8 h-8 rounded-full text-zinc-400 hover:text-zinc-900 hover:bg-zinc-100 flex items-center justify-center transition-colors shrink-0 cursor-pointer">
                        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" />
                        </svg>
                    </button>
                </div>

                {{-- Сводка: текущая / мин / макс --}}
                <div class="mt-4 grid grid-cols-3 gap-2 sm:gap-3">
                    <div class="rounded-2xl bg-[#f5f5f7] px-3 py-2.5">
                        <div class="text-[11px] font-medium text-[#6e6e73]">{{ __('Текущая цена') }}</div>
                        <div class="mt-0.5 text-sm sm:text-base font-bold text-[#1d1d1f] tabular-nums">{{ $currentFormatted }}</div>
                    </div>
                    <div class="rounded-2xl bg-emerald-50/70 px-3 py-2.5">
                        <div class="text-[11px] font-medium text-emerald-700">{{ __('Минимум') }}</div>
                        <div class="mt-0.5 text-sm sm:text-base font-bold text-emerald-800 tabular-nums" x-text="fmt(minVal)"></div>
                    </div>
                    <div class="rounded-2xl bg-[#f5f5f7] px-3 py-2.5">
                        <div class="text-[11px] font-medium text-[#6e6e73]">{{ __('Максимум') }}</div>
                        <div class="mt-0.5 text-sm sm:text-base font-bold text-[#1d1d1f] tabular-nums" x-text="fmt(maxVal)"></div>
                    </div>
                </div>

                {{-- График (если >= 2 точек) --}}
                <template x-if="hasChart">
                    <div class="mt-5">
                        <div class="relative w-full">
                            <svg :viewBox="'0 0 ' + W + ' ' + H" class="w-full h-auto overflow-visible select-none">
                                <defs>
                                    <linearGradient id="exeretoPriceAreaGrad" x1="0" y1="0" x2="0" y2="1">
                                        <stop offset="0%" stop-color="#f97316" stop-opacity="0.38" />
                                        <stop offset="100%" stop-color="#f97316" stop-opacity="0.02" />
                                    </linearGradient>
                                </defs>

                                <template x-for="(tick, ti) in yTicks" :key="ti">
                                    <g>
                                        <line :x1="padL" :y1="tick.y" :x2="W - padR" :y2="tick.y" stroke="#e5e7eb" stroke-width="1" />
                                        <text :x="padL - 8" :y="tick.y + 4" text-anchor="end" fill="#6e6e73" font-size="11" x-text="tick.label"></text>
                                    </g>
                                </template>

                                <path :d="areaPath" fill="url(#exeretoPriceAreaGrad)" />
                                <path :d="linePath" fill="none" stroke="#f97316" stroke-width="2.4" stroke-linejoin="round" stroke-linecap="round" />

                                <template x-for="(xt, xi) in xTicks" :key="xi">
                                    <text :x="xt.x" :y="H - 8" text-anchor="middle" fill="#6e6e73" font-size="11" x-text="xt.label"></text>
                                </template>

                                <template x-if="activePoint">
                                    <g>
                                        <line :x1="activePoint.x" :y1="padT" :x2="activePoint.x" :y2="H - padB" stroke="#f97316" stroke-width="1" stroke-dasharray="3 3" opacity="0.65" />
                                        <circle :cx="activePoint.x" :cy="activePoint.y" r="5" fill="#ffffff" stroke="#f97316" stroke-width="2.5" />
                                        <g :transform="'translate(' + Math.min(Math.max(activePoint.x - 42, padL), W - padR - 86) + ',' + Math.max(4, activePoint.y - 32) + ')'">
                                            <rect width="84" height="22" rx="6" fill="#f97316" />
                                            <text x="42" y="14.5" text-anchor="middle" fill="#ffffff" font-size="11" font-weight="700" x-text="fmt(activePoint.val)"></text>
                                        </g>
                                    </g>
                                </template>

                                <template x-for="(pt, idx) in coords" :key="idx">
                                    <circle :cx="pt.x" :cy="pt.y" r="14" fill="transparent" class="cursor-pointer"
                                            @mouseenter="hoveredIdx = idx"
                                            @click="hoveredIdx = idx" />
                                </template>
                            </svg>
                        </div>

                        <div class="mt-4 flex flex-wrap items-center justify-between gap-3">
                            <div class="inline-flex items-center gap-1.5">
                                <template x-for="tab in [
                                    { id: '1m', label: @js(__('1 мес')) },
                                    { id: '3m', label: @js(__('3 мес')) },
                                    { id: '6m', label: @js(__('6 мес')) },
                                    { id: 'all', label: @js(__('Всё')) }
                                ]" :key="tab.id">
                                    <button type="button"
                                            @click="period = tab.id; hoveredIdx = null"
                                            :class="period === tab.id
                                                ? 'bg-[#0071e3]/10 text-[#0071e3] border-[#0071e3]/25'
                                                : 'bg-white text-[#515154] border-black/10 hover:bg-[#f5f5f7]'"
                                            class="px-3 py-1.5 rounded-xl border text-xs font-semibold transition-colors cursor-pointer"
                                            x-text="tab.label"></button>
                                </template>
                            </div>

                            <div class="text-xs text-[#6e6e73]" x-show="activePoint">
                                <span x-text="activePoint ? fmtDate(activePoint.date) : ''"></span>
                                ·
                                <span class="font-semibold text-[#1d1d1f]" x-text="activePoint ? fmt(activePoint.val) : ''"></span>
                            </div>
                        </div>
                    </div>
                </template>

                {{-- Состояние до первого изменения цены (1 точка) --}}
                <template x-if="!hasChart">
                    <div class="mt-5 rounded-2xl bg-[#f5f5f7] p-5 text-center space-y-2">
                        <div class="text-xs font-semibold text-[#6e6e73]">
                            {{ __('Мониторинг цены начат') }}:
                            <span class="text-[#1d1d1f]" x-text="points.length ? fmtDate(points[0].date) : ''"></span>
                        </div>
                        <p class="text-sm text-[#515154] max-w-md mx-auto leading-relaxed">
                            {{ __('График появится, как только цена изменится. Вы можете включить уведомление — мы сообщим о снижении.') }}
                        </p>
                    </div>
                </template>

                {{-- Кнопка подписки на падение цены прямо из модалки --}}
                <div class="mt-5 pt-4 border-t border-black/[0.06] flex items-center justify-between gap-3">
                    <button type="button"
                            @click="open = false; $store.fav && $store.fav.toggleAlert(pk, feed, sku, currEur)"
                            :class="($store.fav && $store.fav.hasAlert(pk))
                                ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
                                : 'bg-[#0071e3] hover:bg-[#0077ed] text-white border-transparent'"
                            class="w-full inline-flex items-center justify-center gap-2 px-5 py-2.5 rounded-full border text-sm font-semibold transition-colors cursor-pointer">
                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M14.857 17.082a23.848 23.848 0 0 0 5.454-1.31A8.967 8.967 0 0 1 18 9.75V9A6 6 0 0 0 6 9v.75a8.967 8.967 0 0 1-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 0 1-5.714 0m5.714 0a3 3 0 1 1-5.714 0" />
                        </svg>
                        <span x-text="($store.fav && $store.fav.hasAlert(pk)) ? @js(__('Уведомление о цене включено')) : @js(__('Включить уведомление о снижении цены'))"></span>
                    </button>
                </div>
            </div>
        </div>
    </template>
</div>
