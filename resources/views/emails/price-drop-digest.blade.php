@php
    $loc = $alertLocale ?? 'ru';
    $t = match ($loc) {
        'en' => [
            'heading' => count($drops) === 1 ? 'Price dropped on your tracked item' : 'Prices dropped on your favorites',
            'intro' => 'We found better prices across Greek stores for items you are tracking:',
            'size' => 'Size',
            'view' => 'View offer',
            'all_favs' => 'Open all favorites',
            'footer' => 'You received this digest because price drop alerts are enabled on Exereto.',
            'unsub' => 'Unsubscribe from email alerts',
        ],
        'ka' => [
            'heading' => count($drops) === 1 ? 'თქვენს პროდუქტზე ფასი დაიკლო' : 'რჩეულ პროდუქტებზე ფასები დაიკლო',
            'intro' => 'ვიპოვეთ უკეთესი ფასები საბერძნეთის მაღაზიებში:',
            'size' => 'ზომა',
            'view' => 'ნახვა',
            'all_favs' => 'ყველა რჩეული',
            'footer' => 'ეს წერილი გამოგეგზავნათ, რადგან Exereto-ზე ჩართული გაქვთ ფასის კლების შეტყობინება.',
            'unsub' => 'ელფოსტის შეტყობინებების გამორთვა',
        ],
        default => [
            'heading' => count($drops) === 1 ? 'Снизилась цена на ваш товар' : 'Снизились цены на товары из избранного',
            'intro' => 'Мы зафиксировали снижение цены в греческих магазинах по товарам, за которыми вы следите:',
            'size' => 'Размер',
            'view' => 'Открыть товар',
            'all_favs' => 'Все избранные товары',
            'footer' => 'Вы получили это письмо, так как включили отслеживание цен на Exereto.',
            'unsub' => 'Отписаться от email-уведомлений',
        ],
    };
@endphp
<!DOCTYPE html>
<html lang="{{ $loc }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
</head>
<body style="margin:0;padding:0;background-color:#f5f5f7;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#1d1d1f;">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background-color:#f5f5f7;padding:28px 12px;">
    <tr>
        <td align="center">
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px;background:#ffffff;border-radius:20px;overflow:hidden;border:1px solid #e5e5ea;">
                <tr>
                    <td style="padding:28px 28px 16px;">
                        <div style="font-size:22px;font-weight:800;letter-spacing:-0.03em;color:#1d1d1f;">exereto</div>
                        <h1 style="margin:14px 0 8px;font-size:20px;line-height:1.3;font-weight:700;color:#1d1d1f;">{{ $t['heading'] }}</h1>
                        <p style="margin:0;font-size:14px;line-height:1.5;color:#515154;">{{ $t['intro'] }}</p>
                    </td>
                </tr>

                <tr>
                    <td style="padding:8px 28px 20px;">
                        @foreach($drops as $item)
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin-bottom:14px;background:#f9f9fb;border-radius:16px;border:1px solid #ececf0;">
                                <tr>
                                    @if(!empty($item['image_url']))
                                        <td width="92" valign="middle" style="padding:12px 0 12px 12px;">
                                            <a href="{{ $item['url'] }}" style="display:block;width:80px;height:80px;background:#ffffff;border-radius:12px;overflow:hidden;text-align:center;">
                                                <img src="{{ $item['image_url'] }}" alt="{{ $item['title'] }}" width="80" height="80" style="width:80px;height:80px;object-fit:contain;display:block;">
                                            </a>
                                        </td>
                                    @endif
                                    <td valign="middle" style="padding:12px 14px;">
                                        @if(!empty($item['brand']))
                                            <div style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.04em;color:#6e6e73;">{{ $item['brand'] }}</div>
                                        @endif
                                        <a href="{{ $item['url'] }}" style="display:block;margin-top:2px;font-size:14px;font-weight:600;line-height:1.35;color:#1d1d1f;text-decoration:none;">
                                            {{ $item['title'] }}
                                        </a>
                                        @if(!empty($item['selected_size']))
                                            <div style="margin-top:4px;font-size:12px;color:#515154;">
                                                {{ $t['size'] }}: <strong>{{ $item['selected_size'] }}</strong>
                                            </div>
                                        @endif
                                        <div style="margin-top:8px;">
                                            <span style="font-size:17px;font-weight:800;color:#1d1d1f;">€{{ number_format((float) $item['new_price'], 2, '.', '') }}</span>
                                            <span style="margin-left:6px;font-size:13px;color:#86868b;text-decoration:line-through;">€{{ number_format((float) $item['old_price'], 2, '.', '') }}</span>
                                            <span style="margin-left:6px;display:inline-block;padding:2px 7px;border-radius:999px;background:#10b981;color:#ffffff;font-size:11px;font-weight:700;">-{{ $item['drop_percent'] }}%</span>
                                        </div>
                                        <div style="margin-top:10px;">
                                            <a href="{{ $item['url'] }}" style="display:inline-block;padding:7px 14px;border-radius:999px;background:#0071e3;color:#ffffff;font-size:12px;font-weight:600;text-decoration:none;">
                                                {{ $t['view'] }} →
                                            </a>
                                            <span style="margin-left:8px;font-size:12px;color:#6e6e73;">{{ $item['store_name'] }}</span>
                                        </div>
                                    </td>
                                </tr>
                            </table>
                        @endforeach

                        <div style="margin-top:18px;text-align:center;">
                            <a href="{{ $favoritesUrl }}" style="display:inline-block;padding:11px 22px;border-radius:999px;background:#1d1d1f;color:#ffffff;font-size:13px;font-weight:600;text-decoration:none;">
                                {{ $t['all_favs'] }}
                            </a>
                        </div>
                    </td>
                </tr>

                <tr>
                    <td style="padding:16px 28px 24px;border-top:1px solid #ececf0;text-align:center;">
                        <p style="margin:0 0 8px;font-size:12px;line-height:1.5;color:#86868b;">{{ $t['footer'] }}</p>
                        <a href="{{ $unsubscribeUrl }}" style="font-size:12px;color:#6e6e73;text-decoration:underline;">{{ $t['unsub'] }}</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>
</body>
</html>
