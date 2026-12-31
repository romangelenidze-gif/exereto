@php
    $showDeals = app()->getLocale() === 'ka';
    $links = [];
    $links[] = ['route' => 'categories.index', 'label' => __('Все категории')];
    $links[] = ['route' => 'help',    'label' => __('Помощь')];
    $links[] = ['route' => 'terms',   'label' => __('Условия обслуживания')];
    $links[] = ['route' => 'privacy', 'label' => __('Политика конфиденциальности')];
@endphp

<footer class="apple-footer !py-10 lg:!py-12">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
        <div class="flex flex-col items-center text-center gap-6 lg:grid lg:grid-cols-[1.35fr_0.75fr_1.15fr] lg:items-stretch lg:text-left lg:gap-0">

            {{-- Колонка 1: Логотип, подзаголовок и капсулы ссылок --}}
            <div class="order-1 flex flex-col items-center lg:items-start {{ $showDeals ? 'lg:justify-start' : 'lg:justify-center' }} lg:pr-8 space-y-4">
                <div class="flex flex-col items-center gap-1.5 lg:flex-row lg:items-center lg:gap-3">
                    <a href="{{ route('home') }}" class="shrink-0 hover:opacity-80 transition-opacity" aria-label="exereto">
                        <img src="{{ asset('favicon.svg') }}"
                             alt="exereto"
                             class="w-9 h-9 lg:w-8 lg:h-8 object-contain"
                             style="mix-blend-mode: multiply;"
                             width="36"
                             height="36">
                    </a>
                    <div class="space-y-0.5">
                        <a href="{{ route('home') }}" class="block text-[22px] lg:text-xl leading-none font-bold tracking-tight text-[#1d1d1f]">
                            exereto
                        </a>
                        <p class="text-xs text-[#6e6e73] leading-snug">
                            {{ __('Платформа поиска и сравнения товаров в интернет-магазинах Греции.') }}
                        </p>
                        @if (request()->routeIs(['home', '*.home']))
                            <p class="text-xs text-[#424245] leading-snug">
                                Exereto.com — <span lang="ka">ინდივიდუალური მეწარმე ივანე ბექაური</span>
                            </p>
                        @endif
                    </div>
                </div>

                <nav class="flex flex-wrap items-center justify-center lg:justify-start gap-2">
                    @foreach ($links as $link)
                        <a href="{{ route($link['route']) }}"
                           class="px-3.5 py-1.5 rounded-full bg-black/[0.045] hover:bg-black/[0.09] text-xs font-medium text-[#424245] hover:text-[#1d1d1f] transition-colors">
                            {{ $link['label'] }}
                        </a>
                    @endforeach
                </nav>
            </div>

            {{-- Колонка 2 на ПК (и нижний блок на мобильном): Каналы и копирайт --}}
            <div class="order-3 lg:order-2 w-full lg:w-auto flex flex-col items-center pt-5 border-t border-black/[0.06] lg:border-t-0 lg:border-x {{ $showDeals ? 'gap-5 lg:min-h-[228px] lg:pt-[22px] lg:px-2' : 'justify-center lg:pt-0 lg:px-8' }}">
                @if ($showDeals)
                    <nav aria-labelledby="daily-deals-label" class="flex flex-col items-center gap-4 text-center">
                        <span id="daily-deals-label" class="text-xs text-[#6e6e73]">არ გამოტოვო ფასდაკლებები</span>
                        <div class="flex flex-wrap justify-center gap-2">
                            @if ($telegramChannel = \App\Services\SupportContacts::telegramChannel())
                                <a href="{{ $telegramChannel }}" target="_blank" rel="noopener noreferrer"
                                   class="inline-flex items-center gap-2 rounded-full bg-black/[0.045] pl-1.5 pr-2.5 py-1 text-xs font-semibold text-[#1d1d1f] transition-colors hover:bg-black/[0.09] focus-visible:outline-offset-4">
                                    <svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                                        <path d="M12 0c-6.627 0-12 5.373-12 12s5.373 12 12 12 12-5.373 12-12-5.373-12-12-12zm5.894 8.221l-1.97 9.28c-.145.658-.537.818-1.084.508l-3-2.21-1.446 1.394c-.14.14-.26.26-.534.26l.213-3.05 5.56-5.022c.24-.213-.054-.334-.373-.121l-6.869 4.326-2.96-.924c-.64-.203-.658-.64.135-.954l11.566-4.458c.538-.196 1.006.128.832.941z"/>
                                    </svg>
                                    Telegram
                                </a>
                            @endif
                            <a href="https://www.facebook.com/exeretoofficial/" target="_blank" rel="noopener noreferrer"
                               class="inline-flex items-center gap-2 rounded-full bg-black/[0.045] pl-1.5 pr-2.5 py-1 text-xs font-semibold text-[#1d1d1f] transition-colors hover:bg-black/[0.09] focus-visible:outline-offset-4">
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                                    <path d="M24 12a12 12 0 1 0-13.875 11.854v-8.385H7.078V12h3.047V9.356c0-3.007 1.792-4.668 4.533-4.668 1.313 0 2.686.235 2.686.235v2.953h-1.513c-1.491 0-1.956.925-1.956 1.874V12h3.328l-.532 3.469h-2.796v8.385A12 12 0 0 0 24 12Z"/>
                                </svg>
                                Facebook
                            </a>
                        </div>
                    </nav>
                @endif
                <div class="text-xs text-[#6e6e73] text-center">
                    @if ($showDeals)
                        {{ __('Все права защищены') }}<br>
                        exereto © {{ date('Y') }}
                    @else
                        {{ __('Все права защищены') }} © {{ date('Y') }} exereto
                    @endif
                </div>
            </div>

            {{-- Колонка 3 на ПК (и средний блок на мобильном): Дисклеймер официальных цен --}}
            <div class="order-2 lg:order-3 flex items-center justify-center lg:justify-start lg:pl-8 {{ $showDeals ? 'lg:items-start lg:pt-[22px]' : '' }}">
                <p class="text-xs leading-relaxed text-[#6e6e73] max-w-md">
                    {{ __('Все товары на exereto представлены по официальным ценам и скидкам магазинов-партнёров, без дополнительных наценок. Комиссию сервиса оплачивают партнёры, а не покупатели.') }}
                </p>
            </div>

        </div>
    </div>
</footer>
