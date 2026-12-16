@php
    $loc = $alertLocale ?? 'ru';
    $single = count($drops) === 1;
    $first = $drops[0] ?? null;

    $t = [
        'heading' => __($includesCategory ? 'Актуальные скидки' : ($single ? 'Снизилась цена на ваш товар' : 'Снизились цены в вашем избранном'), [], $loc),
        'intro' => __($single
            ? 'Мы зафиксировали снижение цены в греческих магазинах на товар, за которым вы следите:'
            : 'Снизились цены сразу на несколько товаров, за которыми вы следите:', [], $loc),
        'size' => __('Размер', [], $loc),
        'open_item' => __('Открыть товар', [], $loc),
        'open_favs' => __('Открыть избранное', [], $loc),
        'footer' => __('Вы получили это письмо, так как включили отслеживание цены на Exereto.', [], $loc),
        'unsub' => __('Отписаться от email-уведомлений', [], $loc),
    ];
@endphp

@component('emails.layouts.apple')
    <h2 style="font-size: 20px; font-weight: 600; color: #1d1d1f; margin-top: 0; margin-bottom: 12px; line-height: 1.3;">
        {{ $t['heading'] }}
    </h2>

    @unless($includesCategory)
    <p style="margin: 0 0 20px 0; font-size: 14px; line-height: 1.55; color: #424245;">
        {{ $t['intro'] }}
    </p>
    @endunless

    @foreach($drops as $item)
        <table role="presentation" width="100%" cellspacing="0" cellpadding="0"
               style="margin-bottom: 12px; background-color: #f5f5f7; border-radius: 16px; border: 1px solid rgba(0,0,0,0.04);">
            <tr>
                @if(!empty($item['image_url']))
                    <td width="86" valign="middle" style="padding: 12px 0 12px 12px;">
                        <a href="{{ $item['url'] }}"
                           style="display: block; width: 74px; height: 74px; background-color: #ffffff; border-radius: 12px; overflow: hidden; text-align: center;">
                            <img src="{{ $item['image_url'] }}"
                                 alt="{{ $item['title'] }}"
                                 width="74"
                                 height="74"
                                 style="width: 74px; height: 74px; object-fit: contain; display: block;">
                        </a>
                    </td>
                @endif
                <td valign="middle" style="padding: 12px 14px;">
                    @if(!empty($item['brand']))
                        <div style="font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: #86868b; line-height: 1.2;">
                            {{ $item['brand'] }}
                        </div>
                    @endif
                    <a href="{{ $item['url'] }}"
                       style="display: block; margin-top: 2px; font-size: 14px; font-weight: 600; line-height: 1.35; color: #1d1d1f; text-decoration: none;">
                        {{ $item['title'] }}
                    </a>
                    @if(!empty($item['selected_size']))
                        <div style="margin-top: 4px; font-size: 12px; color: #515154;">
                            {{ $t['size'] }}: <strong style="color: #1d1d1f;">{{ $item['selected_size'] }}</strong>
                        </div>
                    @endif
                    <div style="margin-top: 8px; line-height: 1.3;">
                        <span style="font-size: 16px; font-weight: 700; color: #1d1d1f;">€{{ number_format((float) $item['new_price'], 2, '.', '') }}</span>
                        <span style="margin-left: 6px; font-size: 12px; color: #86868b; text-decoration: line-through;">€{{ number_format((float) $item['old_price'], 2, '.', '') }}</span>
                        <span style="margin-left: 6px; display: inline-block; padding: 2px 7px; border-radius: 999px; background-color: #dc2626; color: #ffffff; font-size: 11px; font-weight: 700;">-{{ $item['drop_percent'] }}%</span>
                    </div>
                    <div style="margin-top: 4px; font-size: 12px; color: #6e6e73;">
                        {{ $item['store_name'] }}
                        @if(!$single)
                            &bull; <a href="{{ $item['url'] }}" style="color: #0071e3; text-decoration: none; font-weight: 600;">{{ $t['open_item'] }} &rarr;</a>
                        @endif
                    </div>
                </td>
            </tr>
        </table>
    @endforeach

    @if($single && $first)
        <a href="{{ $first['url'] }}" class="email-btn">
            {{ $t['open_item'] }}
        </a>
    @else
        <a href="{{ $favoritesUrl }}" class="email-btn">
            {{ $t['open_favs'] }}
        </a>
    @endif

    <p style="margin: 20px 0 0 0; font-size: 12px; color: #86868b; line-height: 1.5; text-align: center;">
        {{ $t['footer'] }}<br>
        <a href="{{ $unsubscribeUrl }}" style="color: #86868b; text-decoration: underline;">{{ $t['unsub'] }}</a>
    </p>
@endcomponent
