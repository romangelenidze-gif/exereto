<x-filament-panels::page>
    @php
        $live = $data['live'] ?? [];
        $infra = $live['infra'] ?? [];
        $queues = $live['queues'] ?? [];
        $llm = $live['llm'] ?? [];
        $logs = $live['logs'] ?? [];
        $http24 = $data['http_stats_24h'] ?? [];
        $snap = $data['latest_snap'] ?? null;
        $snaps = $data['snapshots_24h'] ?? [];
        $feedStats = $data['feed_stats'] ?? ['total_active' => 0, 'feeds' => [], 'drops' => []];
        $latestTasks = $data['latest_tasks'] ?? [];
        $slowReq = $data['top_slow_requests'] ?? [];
        $slowSql = $data['top_slow_sql'] ?? [];
        $tgOk = (bool) ($data['telegram_configured'] ?? false);

        $currency = $live['currency'] ?? [];
        $activity = $data['activity'] ?? [];
        $outage = ($snap !== null && (int) $snap['http_status'] !== 200)
            || !($infra['meili_ok'] ?? false) || ($queues['oldest_age_min'] ?? 0) >= 20;
        $warning = !$snap || ($snap['captured_at'] ?? '') < now()->subMinutes(15)->toDateTimeString()
            || ($queues['failed'] ?? 0) > 0 || ($currency['stale'] ?? true)
            || !empty($feedStats['drops']) || in_array('failed', array_column($latestTasks, 'status'), true)
            || ($logs['errors_15m'] ?? 0) >= 10 || ($infra['disk_used_pct'] ?? 0) >= 85
            || ($infra['shm_used_pct'] ?? 0) >= 80 || ($infra['ram_used_pct'] ?? 0) >= 92;
        $maxSnapMs = max(100, ...array_map(fn($s) => (int) ($s['http_ms'] ?? 0), $snaps ?: [['http_ms' => 100]]));
    @endphp

    <style>
        .ex-cc { display: flex; flex-direction: column; gap: 1.25rem; font-size: 0.875rem; }
        .ex-cc-bar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 0.75rem; }
        .ex-cc-actions { display: flex; flex-wrap: wrap; gap: 0.5rem; }
        .ex-cc-grid-4 { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 1rem; }
        .ex-cc-grid-2 { display: grid; grid-template-columns: repeat(auto-fit, minmax(380px, 1fr)); gap: 1rem; }
        .ex-cc-card { background: rgba(255,255,255,0.95); border: 1px solid rgba(15,23,42,0.1); border-radius: 0.75rem; padding: 1rem 1.15rem; box-shadow: 0 1px 2px rgba(0,0,0,0.04); }
        .dark .ex-cc-card { background: rgba(24,24,27,0.9); border-color: rgba(255,255,255,0.1); }
        .ex-cc-title { font-size: 0.95rem; font-weight: 700; margin-bottom: 0.75rem; display: flex; align-items: center; justify-content: space-between; gap: 0.5rem; }
        .ex-cc-kpi-label { font-size: 0.75rem; opacity: 0.65; text-transform: uppercase; letter-spacing: 0.04em; }
        .ex-cc-kpi-val { font-size: 1.55rem; font-weight: 800; margin: 0.2rem 0; line-height: 1.2; }
        .ex-cc-sub { font-size: 0.78rem; opacity: 0.72; }
        .ex-cc-badge { display: inline-flex; align-items: center; gap: 0.3rem; padding: 0.15rem 0.55rem; border-radius: 999px; font-size: 0.72rem; font-weight: 600; }
        .ex-cc-ok { background: rgba(16,185,129,0.14); color: #059669; }
        .dark .ex-cc-ok { color: #34d399; }
        .ex-cc-warn { background: rgba(245,158,11,0.16); color: #b45309; }
        .dark .ex-cc-warn { color: #fbbf24; }
        .ex-cc-err { background: rgba(239,68,68,0.15); color: #dc2626; }
        .dark .ex-cc-err { color: #f87171; }
        .ex-cc-tbl { width: 100%; border-collapse: collapse; font-size: 0.8rem; }
        .ex-cc-tbl th { text-align: left; font-weight: 600; opacity: 0.65; padding: 0.45rem 0.5rem; border-bottom: 1px solid rgba(127,127,127,0.2); }
        .ex-cc-tbl td { padding: 0.45rem 0.5rem; border-bottom: 1px solid rgba(127,127,127,0.1); vertical-align: top; }
        .ex-cc-mono { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 0.76rem; word-break: break-all; }
        .ex-cc-bars { display: flex; align-items: flex-end; gap: 3px; height: 90px; padding-top: 8px; }
        .ex-cc-bar-col { flex: 1; min-width: 4px; border-radius: 3px 3px 0 0; transition: opacity .15s; }
        .ex-cc-bar-col:hover { opacity: 0.75; }
        .ex-cc-meter { height: 6px; border-radius: 999px; background: rgba(127,127,127,0.18); overflow: hidden; margin-top: 4px; }
        .ex-cc-meter > span { display: block; height: 100%; border-radius: 999px; }
    </style>

    <div class="ex-cc">
        {{-- Панель действий --}}
        <div class="ex-cc-bar">
            <div style="display:flex;align-items:center;gap:0.6rem;flex-wrap:wrap;">
                <span class="ex-cc-badge {{ $outage ? 'ex-cc-err' : ($warning ? 'ex-cc-warn' : 'ex-cc-ok') }}">
                    {{ $outage ? '● Критическая проблема' : ($warning ? '● Требует внимания' : '● Система в норме') }}
                </span>
                <span class="ex-cc-badge {{ $tgOk ? 'ex-cc-ok' : 'ex-cc-warn' }}">
                    Telegram: {{ $tgOk ? 'подключён' : 'нужен TELEGRAM_ADMIN_CHAT_ID' }}
                </span>
                @if($snap)
                    <span class="ex-cc-sub">Последний срез: {{ $snap['captured_at'] }}</span>
                @endif
            </div>
            <div class="ex-cc-actions">
                <x-filament::button size="sm" color="gray" wire:click="loadData" wire:loading.attr="disabled">
                    Обновить
                </x-filament::button>
                <x-filament::button size="sm" color="primary" wire:click="captureNow" wire:loading.attr="disabled">
                    Снять срез сейчас
                </x-filament::button>
                <x-filament::button size="sm" color="info" wire:click="runLlmProbe" wire:loading.attr="disabled">
                    Тест LLM Gemini
                </x-filament::button>
                <x-filament::button size="sm" color="success" wire:click="sendTestTelegram" wire:loading.attr="disabled">
                    Тест сводки в Telegram
                </x-filament::button>
            </div>
        </div>

        @if($lastLlmProbe)
            <div class="ex-cc-card" style="border-left: 4px solid {{ $lastLlmProbe['ok'] ? '#10b981' : '#ef4444' }};">
                <strong>Результат живого теста LLM:</strong>
                @if($lastLlmProbe['ok'])
                    OK за {{ $lastLlmProbe['ms'] }} мс (<code>{{ $lastLlmProbe['model'] }}</code>) — {{ $lastLlmProbe['sample'] }}
                @else
                    FAIL за {{ $lastLlmProbe['ms'] }} мс — {{ $lastLlmProbe['error'] }}
                @endif
            </div>
        @endif

        {{-- 1. Верхние KPI --}}
        <div class="ex-cc-grid-4">
            <div class="ex-cc-card">
                <div class="ex-cc-kpi-label">Доступность и скорость (24ч)</div>
                <div class="ex-cc-kpi-val">
                    {{ $snap ? ('HTTP ' . ($snap['http_status'] ?? '—')) : 'Нет среза' }}
                </div>
                <div class="ex-cc-sub">
                    avg: <b>{{ $http24['avg_ms'] ?? '—' }} мс</b> · p95: <b>{{ $http24['p95_ms'] ?? '—' }} мс</b> · сбоев: <b>{{ $http24['downtime'] ?? 0 }}</b>
                </div>
            </div>

            <div class="ex-cc-card">
                <div class="ex-cc-kpi-label">Обновления словаря переводов</div>
                <div class="ex-cc-kpi-val">{{ number_format((int) ($llm['translations_24h'] ?? 0), 0, '.', ' ') }} <span style="font-size:0.85rem;font-weight:500;">за 24ч</span></div>
                <div class="ex-cc-sub">
                    <code>{{ $llm['gemini_model'] ?? '—' }}</code> · всего {{ number_format((int) ($llm['translations_total'] ?? 0), 0, '.', ' ') }} · warn: {{ $llm['warnings_24h'] ?? 0 }}
                </div>
            </div>

            <div class="ex-cc-card">
                <div class="ex-cc-kpi-label">Очереди и Meilisearch</div>
                <div class="ex-cc-kpi-val">
                    {{ $queues['pending'] ?? 0 }} / <span style="color:{{ ($queues['failed'] ?? 0) > 0 ? '#dc2626' : 'inherit' }}">{{ $queues['failed'] ?? 0 }}</span>
                </div>
                <div class="ex-cc-sub">
                    pending / failed · Meilisearch: <b>{{ ($infra['meili_ok'] ?? false) ? ('OK (' . $infra['meili_ms'] . ' мс)') : 'DOWN' }}</b>
                </div>
            </div>

            <div class="ex-cc-card">
                <div class="ex-cc-kpi-label">Ошибки и тормоза (24ч)</div>
                <div class="ex-cc-kpi-val">
                    <span style="color:{{ ($logs['errors_24h'] ?? 0) > 0 ? '#dc2626' : '#059669' }}">{{ $logs['errors_24h'] ?? 0 }}</span>
                    <span style="font-size:0.85rem;font-weight:500;">err</span>
                    · {{ $live['slow']['last_24h'] ?? 0 }} <span style="font-size:0.85rem;font-weight:500;">slow</span>
                </div>
                <div class="ex-cc-sub">
                    за 15 мин: {{ $logs['errors_15m'] ?? 0 }} ошибок · {{ $live['slow']['last_15m'] ?? 0 }} медленных
                </div>
            </div>
        </div>

        {{-- 2. График времени ответа + Инфраструктура VPS --}}
        <div class="ex-cc-grid-2">
            <div class="ex-cc-card">
                <div class="ex-cc-title">
                    <span>Динамика времени ответа главной (последние срезы)</span>
                    <span class="ex-cc-sub">max за 24 ч: {{ $http24['max_ms'] ?? '—' }} мс</span>
                </div>
                @if($snaps !== [])
                    <div class="ex-cc-bars">
                        @foreach($snaps as $pt)
                            @php
                                $h = max(6, (int) round(($pt['http_ms'] / $maxSnapMs) * 84));
                                $col = ((int) $pt['http_status'] !== 200)
                                    ? '#ef4444'
                                    : ($pt['http_ms'] > 1200 ? '#f59e0b' : '#10b981');
                            @endphp
                            <div class="ex-cc-bar-col"
                                 style="height: {{ $h }}px; background: {{ $col }};"
                                 title="{{ $pt['time'] }} | HTTP {{ $pt['http_status'] }} | {{ $pt['http_ms'] }} мс | Load {{ $pt['load_1m'] }} | Err {{ $pt['errors_15m'] }}">
                            </div>
                        @endforeach
                    </div>
                    <div style="display:flex;justify-content:space-between;margin-top:4px;" class="ex-cc-sub">
                        <span>{{ $snaps[0]['time'] ?? '' }}</span>
                        <span>зелёный ≤1.2с · жёлтый &gt;1.2с · красный ≠200</span>
                        <span>{{ end($snaps)['time'] ?? '' }}</span>
                    </div>
                @else
                    <div class="ex-cc-sub">Срезы начнут накапливаться каждые 5 минут после запуска <code>site:monitor</code>. Нажмите «Снять срез сейчас».</div>
                @endif
            </div>

            <div class="ex-cc-card">
                <div class="ex-cc-title">
                    <span>Инфраструктура VPS</span>
                    <span class="ex-cc-sub">Load: {{ $infra['load_1m'] ?? '—' }} / {{ $infra['load_5m'] ?? '—' }} / {{ $infra['load_15m'] ?? '—' }}</span>
                </div>
                <div style="display:grid;gap:0.65rem;">
                    @php
                        $meters = [
                            ['label' => 'RAM', 'pct' => $infra['ram_used_pct'], 'detail' => ($infra['ram_used_gb'] ?? '—') . ' / ' . ($infra['ram_total_gb'] ?? '—') . ' ГБ', 'warn' => 80, 'crit' => 92],
                            ['label' => 'Диск /', 'pct' => $infra['disk_used_pct'], 'detail' => 'свободно ' . ($infra['disk_free_gb'] ?? '—') . ' из ' . ($infra['disk_total_gb'] ?? '—') . ' ГБ', 'warn' => 75, 'crit' => 85],
                            ['label' => '/dev/shm (FastCGI cache)', 'pct' => $infra['shm_used_pct'], 'detail' => ($infra['shm_used_mb'] ?? '—') . ' / ' . ($infra['shm_total_mb'] ?? '—') . ' МБ', 'warn' => 65, 'crit' => 80],
                        ];
                    @endphp
                    @foreach($meters as $mt)
                        @php
                            $p = (float) ($mt['pct'] ?? 0);
                            $c = $p >= $mt['crit'] ? '#ef4444' : ($p >= $mt['warn'] ? '#f59e0b' : '#10b981');
                        @endphp
                        <div>
                            <div style="display:flex;justify-content:space-between;font-size:0.8rem;">
                                <span><b>{{ $mt['label'] }}</b> ({{ $mt['detail'] }})</span>
                                <b>{{ $mt['pct'] !== null ? $mt['pct'] . '%' : 'n/a' }}</b>
                            </div>
                            <div class="ex-cc-meter"><span style="width:{{ min(100, $p) }}%;background:{{ $c }};"></span></div>
                        </div>
                    @endforeach
                    <div style="display:flex;justify-content:space-between;padding-top:0.35rem;border-top:1px solid rgba(127,127,127,0.15);" class="ex-cc-sub">
                        <span>Redis DB 1: <b>{{ $infra['redis_mb'] ?? '—' }} МБ</b> ({{ number_format((int) ($infra['redis_keys'] ?? 0), 0, '.', ' ') }} ключей)</span>
                        <span>Старшая задача в очереди: <b>{{ $queues['oldest_age_min'] ?? 0 }} мин</b></span>
                    </div>
                    @if(isset($activity['swap_in']) || isset($activity['peak_read_rate']))
                        <div class="ex-cc-sub" style="line-height:1.6">
                            <b>По срезам за 24 часа</b> · пик RAM {{ $activity['peak_ram'] ?? '—' }}%<br>
                            @isset($activity['peak_read_rate'])
                                InnoDB · оценка попаданий в кеш <b>{{ isset($activity['hit_pct']) ? $activity['hit_pct'].'%' : 'н/д' }}</b> · пик чтений
                                {{ $activity['peak_read_rate'] }}/с к {{ $activity['peak_time'] }} UTC<br>
                            @endisset
                            @isset($activity['swap_in'])
                                SWAP · прочитано {{ number_format($activity['swap_in'], 0, '.', ' ') }} стр. · записано {{ number_format($activity['swap_out'], 0, '.', ' ') }} стр.
                            @endisset
                        </div>
                    @endif
                </div>
            </div>
        </div>

        @php
            $views = \Illuminate\Support\Facades\Cache::get('storefront.views.report');
            $today = now('Asia/Tbilisi');
        @endphp
        <div class="ex-cc-card">
            <div class="ex-cc-title">
                <span>Просмотры витрины · Тбилиси</span>
                <span>{{ $views['updated'] ?? 'Нет свежих данных' }}</span>
            </div>
            @if(isset($views['breakdown']))
                @php
                    $viewDays = ['Сегодня' => $today->toDateString(), 'Вчера' => $today->copy()->subDay()->toDateString()];
                    $viewGroups = [
                        'total' => 'Всего с роботами',
                        'likely' => 'Вероятно, люди',
                        'suspicious' => 'Подозрительные просмотры',
                        'unknown' => 'Не определено',
                        'robots' => 'Роботы по User-Agent',
                    ];
                @endphp
                <table class="ex-cc-tbl" style="font-variant-numeric:tabular-nums">
                    <thead>
                        <tr>
                            <th>Просмотры страниц</th>
                            @foreach($viewDays as $label => $day)
                                <th style="text-align:right">
                                    {{ $label }}
                                    @if(substr($views['first'], 0, 10) === $day)
                                        (с {{ substr($views['first'], 11) }})
                                    @endif
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($viewGroups as $group => $label)
                            <tr>
                                <td>{{ $label }}</td>
                                @foreach($viewDays as $day)
                                    @php
                                        $counts = $views['breakdown'][$day] ?? null;
                                        $value = $counts && substr($views['first'], 0, 10) <= $day
                                            ? ($group === 'total' ? array_sum($counts) : $counts[$group])
                                            : null;
                                    @endphp
                                    <td style="text-align:right;font-weight:{{ $group === 'total' ? 700 : 500 }}">
                                        {{ $value === null ? '—' : number_format($value, 0, '.', ' ') }}
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <div class="ex-cc-muted" style="margin-top:0.6rem">
                    Повторные просмотры учитываются. Число посетителей не подсчитывается.
                </div>
                <details class="ex-cc-muted">
                    <summary style="cursor:pointer">Как оцениваем трафик</summary>
                    Вероятные просмотры людьми — переходы, для которых за предыдущие 30 минут в журнале есть запрос
                    страницы-источника с тем же IP и браузером. Если у карточки товара указан внутренний источник
                    и совпадения нет, просмотр считается подозрительным. Так бывает и при смене сети или загрузке из кеша.
                    Прямые и внешние заходы попадают в «Не определено». Роботов распознаём по названию программы.
                    Наши нагрузочные тесты и мониторинг исключены.
                </details>
            @else
                <div class="ex-cc-muted">Обновление каждые 15 минут из журнала Nginx. Для проверки запустите site:views.</div>
            @endif
        </div>

        <div class="ex-cc-card">
            <div class="ex-cc-title">
                <span>Курс EUR/GEL · NBG</span>
                <span class="ex-cc-badge {{ ($currency['stale'] ?? true) ? 'ex-cc-warn' : 'ex-cc-ok' }}">
                    {{ ($currency['stale'] ?? true) ? 'Проверьте обновление' : 'Обновляется' }}
                </span>
            </div>
            <b>{{ $currency['rate'] ?? '—' }}</b> с {{ $currency['date'] ?? '—' }}
            @if(isset($currency['next_rate']))
                · Следующий курс <b>{{ $currency['next_rate'] }}</b> с {{ $currency['next_date'] }} UTC
            @endif
            <div class="ex-cc-sub">Последний успешный запрос · {{ $currency['fetched_at'] ?? '—' }} UTC</div>
        </div>

        {{-- 3. Ночные задачи + LLM детали --}}
        <div class="ex-cc-grid-2">
            <div class="ex-cc-card">
                <div class="ex-cc-title">
                    <span>Ночные и плановые задачи</span>
                    <span class="ex-cc-sub">последний статус каждой команды</span>
                </div>
                <table class="ex-cc-tbl">
                    <thead>
                        <tr><th>Команда</th><th>Статус</th><th>Время</th><th>Запуск</th></tr>
                    </thead>
                    <tbody>
                        @foreach(\App\Services\SystemMonitorService::TRACKED_COMMANDS as $cmd)
                            @php $r = $latestTasks[$cmd] ?? null; @endphp
                            <tr>
                                <td class="ex-cc-mono">{{ $cmd }}</td>
                                <td>
                                    @if(!$r)
                                        <span class="ex-cc-badge" style="opacity:.6;">ожидает</span>
                                    @elseif($r['status'] === 'ok')
                                        <span class="ex-cc-badge ex-cc-ok">OK</span>
                                    @elseif($r['status'] === 'running')
                                        <span class="ex-cc-badge ex-cc-warn">идёт</span>
                                    @else
                                        <span class="ex-cc-badge ex-cc-err">FAIL ({{ $r['exit_code'] }})</span>
                                        @if($r['error_summary'] && in_array($cmd, ['currency:sync-nbg', 'feeds:sync-all'], true))
                                            <div class="ex-cc-sub" style="max-width:16rem;overflow-wrap:anywhere">{{ $r['error_summary'] }}</div>
                                        @endif
                                    @endif
                                </td>
                                <td>{{ $r && $r['duration_s'] !== null ? $r['duration_s'] . ' с' : '—' }}</td>
                                <td class="ex-cc-sub">{{ $r['started_at'] ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <div class="ex-cc-card">
                <div class="ex-cc-title">
                    <span>Переводы и тренды</span>
                    <span class="ex-cc-badge {{ ($llm['gemini_set'] ?? false) && ($llm['groq_disabled'] ?? false) ? 'ex-cc-ok' : 'ex-cc-warn' }}">
                        Groq {{ ($llm['groq_disabled'] ?? false) ? 'отключён' : 'активен!' }}
                    </span>
                </div>
                <table class="ex-cc-tbl">
                    <tbody>
                        <tr><td>Модель по умолчанию</td><td class="ex-cc-mono"><b>{{ $llm['gemini_model'] ?? '—' }}</b></td></tr>
                        <tr><td>Gemini · запросы с полуночи в Лос-Анджелесе</td><td><b>{{ $data['pilot_quota']['used'] ?? '—' }}</b> / {{ $data['pilot_quota']['limit'] ?? '—' }} · лимит пилота</td></tr>
                        <tr><td>Автоперевод Hionidis · Gemini</td><td>{{ config('services.gemini.hionidis_auto') === true ? 'Включён' : 'Выключен' }}</td></tr>
                        @if (!empty($data['pilot_quota']['blocked_until']))
                            <tr><td>Пауза Gemini до</td><td>{{ $data['pilot_quota']['blocked_until'] }}</td></tr>
                        @endif
                        @foreach (['ru' => 'RU', 'en' => 'EN', 'ka' => config('services.gemini.georgian_titles') ? 'KA' : 'KA (пауза)'] as $lang => $label)
                            <tr><td>Названия · {{ $label }}</td><td>
                                <b>{{ $data['title_counts'][$lang]['review'] ?? 0 }}</b> на проверке ·
                                {{ $data['title_counts'][$lang]['automatic'] ?? 0 }} авто ·
                                {{ $data['title_counts'][$lang]['pending'] ?? 0 }} ждут публикации ·
                                {{ $data['title_counts'][$lang]['confirmed'] ?? 0 }} подтверждено
                            </td></tr>
                        @endforeach
                        <tr><td>Записей в словаре</td><td><b>{{ number_format((int) ($llm['translations_total'] ?? 0), 0, '.', ' ') }}</b></td></tr>
                        <tr><td>Обновлено записей за 24ч / 7д</td><td><b>{{ $llm['translations_24h'] ?? 0 }}</b> / {{ $llm['translations_7d'] ?? 0 }}</td></tr>
                        <tr><td>Обновление словаря</td><td class="ex-cc-sub">{{ $llm['translations_last'] ?? '—' }}</td></tr>
                        <tr><td>Тренды LLM (пн и чт)</td><td><b>{{ $llm['trends_matched'] ?? 0 }}</b> / {{ $llm['trends_total'] ?? 0 }} сматчено</td></tr>
                        <tr><td>Последний граундинг трендов</td><td class="ex-cc-sub">{{ $llm['trends_last'] ?? '—' }}</td></tr>
                        <tr><td>Предупреждений LLM за 24ч</td><td><b style="color:{{ ($llm['warnings_24h'] ?? 0) > 5 ? '#b45309' : 'inherit' }}">{{ $llm['warnings_24h'] ?? 0 }}</b></td></tr>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="ex-cc-card">
            <strong>Перевод названий · {{ config('services.gemini.georgian_titles') ? 'KA и RU' : 'RU и EN' }} за 24 часа</strong>
            @unless (config('services.gemini.georgian_titles'))
                <div class="ex-cc-sub">Оригинал → RU и EN. Грузинская витрина использует английское название. В колонках RU и EN указано, сколько переводов подготовлено автоматически и сколько передано редактору.</div>
            @endunless
            <div class="ex-cc-sub">
                Ротация после синхронизации · {{ config('services.gemini.georgian_titles') ? 'каждые 10 минут до 20 товаров' : 'каждые 5 минут до 40 товаров' }} · {{ match (config('services.gemini.title_feeds', '')) {
                    '' => 'выключена', '*' => 'все активные фиды', default => str_replace(',', ', ', config('services.gemini.title_feeds')),
                } }}
            </div>
            @if (!empty($data['title_batches']))
                <div style="overflow-x:auto">
                    <table class="ex-cc-tbl">
                        <thead><tr>
                            <th>Фид</th><th>Последний запуск · UTC</th><th>Запуски</th><th>Ошибки</th>
                            <th>Попытки API</th><th>Словарь</th><th>Gemini</th><th>Редактору</th><th>Автоматически</th>
                            @foreach (\App\Services\Feeds\CatalogTitleMemory::translationLocales() as $language)
                                <th>{{ strtoupper($language) }} · авто / редактору</th>
                            @endforeach
                        </tr></thead>
                        <tbody>
                            @foreach ($data['title_batches'] as $feed => $batch)
                                <tr>
                                    <td><b>{{ $feed }}</b></td>
                                    <td>{{ $batch['last'] }} · {{ $batch['completed'] ? 'OK' : 'Ошибка' }}</td>
                                    <td>{{ $batch['runs'] }}</td><td>{{ $batch['errors'] }}</td>
                                    <td>{{ $batch['attempts'] }}</td><td>{{ $batch['dictionary'] }}</td>
                                    <td>{{ $batch['gemini'] }}</td><td>{{ $batch['queued'] }}</td>
                                    <td><b>{{ $batch['percent'] === null ? '—' : $batch['percent'].'%' }}</b></td>
                                    @foreach (\App\Services\Feeds\CatalogTitleMemory::translationLocales() as $language)
                                        <td>{{ $batch['languages'][$language]['published'] ?? '—' }} / {{ $batch['languages'][$language]['queued'] ?? '—' }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="ex-cc-sub">Словарь и Gemini показывают подготовленные переводы. Плановые переводы публикуются при следующей полной синхронизации. Каждый язык учитывается отдельно.</div>
            @else
                <div class="ex-cc-sub">За 24 часа нет данных о запусках.</div>
            @endif
            <div class="ex-cc-sub">Учитываются запуски ротации и ручная обработка с --window. Предпросмотры исключены.</div>
        </div>

        <div class="ex-cc-card">
            <strong>Скидки · сегодня по Тбилиси</strong>
            @foreach(['telegram' => 'Telegram', 'facebook' => 'Facebook'] as $channel => $label)
            <div class="ex-cc-sub">
                {{ $label }} · {{ config("services.{$channel}_deals.enabled") === true ? 'Публикация включена' : 'Публикация выключена' }}
                @foreach(($data[$channel.'_posts'] ?? []) as $hour => $status)
                    · {{ $hour }}:00 {{ match ($status) {
                        'ready' => 'подготовлено', 'sending' => 'отправляется', 'sent' => 'отправлено',
                        'skipped' => 'пропущено', default => 'отправка не подтверждена',
                    } }}
                @endforeach
            </div>
            @endforeach
        </div>

        @if(!empty($latestTasks['feeds:sync-all']['stages']))
            <details class="ex-cc-card">
                <summary style="cursor:pointer;font-weight:600;">Этапы импорта · {{ $latestTasks['feeds:sync-all']['started_at'] }} UTC</summary>
                @php
                    $imports = collect($latestTasks['feeds:sync-all']['stages'])->whereNotNull('timings')->sortByDesc('duration_ms');
                    $phases = [
                        'download_ms' => 'Загрузка', 'count_ms' => 'Подсчёт', 'csv_ms' => 'CSV / GZIP',
                        'mapping_ms' => 'Правила и разбор', 'merge_ms' => 'Объединение', 'upsert_ms' => 'Запись',
                        'deactivate_ms' => 'Деактивация', 'cleanup_ms' => 'Очистка',
                        'translation_dispatch_ms' => 'Очередь переводов', 'classification_ms' => 'Категории',
                    ];
                @endphp
                @if($imports->isNotEmpty())
                    <h3 class="ex-cc-title">Время обработки фидов, с</h3>
                    <p class="ex-cc-sub">Сначала самые долгие импорты. CSV включает проверку GZIP. Один товар может попасть в несколько пакетов записи.</p>
                    <div style="overflow-x:auto;">
                        <table class="ex-cc-tbl">
                            <thead><tr>
                                <th>Фид</th><th>Всего, с</th><th>Файл, МиБ</th><th>Строк / товаров</th>
                                @foreach($phases as $label)
                                    <th>{{ $label }}</th>
                                @endforeach
                                <th>Строк на запись / пакетов</th>
                            </tr></thead>
                            <tbody>
                                @foreach($imports as $import)
                                    @php $metrics = $import['timings']; @endphp
                                    <tr>
                                        <td>{{ $import['feed'] }}</td>
                                        <td><strong>{{ round($import['duration_ms'] / 1000, 2) }}</strong></td>
                                        <td>{{ round($metrics['source_bytes'] / 1048576, 2) }}</td>
                                        <td style="white-space:nowrap">{{ $metrics['rows'] }} / {{ $metrics['products'] }}</td>
                                        @foreach($phases as $metric => $label)
                                            <td>{{ isset($metrics[$metric]) ? round($metrics[$metric] / 1000, 3) : '—' }}</td>
                                        @endforeach
                                        <td style="white-space:nowrap">{{ $metrics['upsert_rows'] }} / {{ $metrics['upsert_batches'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
                <p class="ex-cc-sub">Старт и пик PHP показывают память, зарезервированную процессом импорта. Прирост показывает, насколько выросла фактически занятая память от начала этапа до пика. Чтения InnoDB и обмен со SWAP учитывают весь сервер за время этапа.</p>
                <div style="overflow-x:auto;">
                    <table class="ex-cc-tbl">
                        <thead><tr>
                            <th>Старт UTC</th><th>Этап</th><th>Фид</th><th>Время, с</th><th>PHP старт / пик, МиБ</th><th>Прирост, МиБ</th>
                            <th>Чтения InnoDB</th><th>SWAP вход, стр.</th><th>SWAP выход, стр.</th>
                        </tr></thead>
                        <tbody>
                            @foreach($latestTasks['feeds:sync-all']['stages'] as $stage)
                                <tr>
                                    <td>{{ substr($stage['started_at'], 11) }}</td>
                                    <td class="ex-cc-mono">{{ $stage['stage'] }}</td>
                                    <td>{{ $stage['feed'] ?? '—' }}</td>
                                    <td>{{ round($stage['duration_ms'] / 1000, 2) }}</td>
                                    <td>{{ $stage['php_start_mib'] ?? '—' }} / {{ $stage['php_peak_mib'] }}</td>
                                    <td>{{ $stage['php_used_growth_mib'] ?? '—' }}</td>
                                    @foreach(['reads', 'swap_in', 'swap_out'] as $metric)
                                        <td>{{ isset($stage[$metric]) ? number_format($stage[$metric], 0, '.', ' ') : '—' }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </details>
        @endif

        {{-- 4. Каталог и фиды --}}
        <div class="ex-cc-card">
            <div class="ex-cc-title">
                <span>Каталог по партнёрским фидам (активные в наличии)
                    <small class="ex-cc-sub">· Снимок {{ $feedStats['captured_at'] ?? 'ещё не получен' }}</small></span>
                <span class="ex-cc-sub">Всего: <b>{{ number_format((int) ($feedStats['total_active'] ?? 0), 0, '.', ' ') }}</b></span>
            </div>
            <div style="overflow-x:auto;">
                <table class="ex-cc-tbl">
                    <thead>
                        <tr><th>Фид</th><th>Активных</th><th>Прошлый синк</th><th>Дельта</th><th>Без фото</th></tr>
                    </thead>
                    <tbody>
                        @forelse($feedStats['feeds'] as $f)
                            <tr>
                                <td><b>{{ $f['feed'] }}</b></td>
                                <td>{{ number_format($f['count'], 0, '.', ' ') }}</td>
                                <td class="ex-cc-sub">{{ $f['prev'] !== null ? number_format($f['prev'], 0, '.', ' ') : '—' }}</td>
                                <td>
                                    @if($f['delta_pct'] === null)
                                        <span class="ex-cc-sub">—</span>
                                    @elseif($f['delta_pct'] <= -40)
                                        <span class="ex-cc-badge ex-cc-err">{{ $f['delta_pct'] }}%</span>
                                    @elseif($f['delta_pct'] < 0)
                                        <span class="ex-cc-badge ex-cc-warn">{{ $f['delta_pct'] }}%</span>
                                    @else
                                        <span class="ex-cc-badge ex-cc-ok">+{{ $f['delta_pct'] }}%</span>
                                    @endif
                                </td>
                                <td style="color:{{ $f['no_img'] > 0 ? '#b45309' : 'inherit' }}">{{ $f['no_img'] ?? '—' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="ex-cc-sub">Нет данных по фидам.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        {{-- 5. Топ медленных HTTP и SQL --}}
        <div class="ex-cc-grid-2">
            <div class="ex-cc-card">
                <div class="ex-cc-title">
                    <span>Медленные URL (&gt; 1.5с за 24ч)</span>
                    @if($slowReq !== [] || $slowSql !== [])
                        <x-filament::button size="xs" color="gray" wire:click="clearSlowEvents">Очистить</x-filament::button>
                    @endif
                </div>
                <table class="ex-cc-tbl">
                    <thead><tr><th>URL</th><th>Хиты</th><th>Avg / Max</th></tr></thead>
                    <tbody>
                        @forelse($slowReq as $sr)
                            <tr>
                                <td class="ex-cc-mono">{{ $sr['signature'] }}
                                    <div class="ex-cc-sub">Последний раз {{ $sr['last_at'] }} UTC</div>
                                </td>
                                <td>{{ $sr['hits'] }}</td>
                                <td>{{ $sr['avg_ms'] }} / <b>{{ $sr['max_ms'] }} мс</b></td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="ex-cc-sub">Медленных HTTP-запросов за 24ч не зафиксировано.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <div class="ex-cc-card">
                <div class="ex-cc-title">
                    <span>Медленные SQL (&gt; 0.8с за 24ч)</span>
                </div>
                <table class="ex-cc-tbl">
                    <thead><tr><th>SQL-запрос</th><th>Хиты</th><th>Max</th></tr></thead>
                    <tbody>
                        @forelse($slowSql as $sq)
                            <tr>
                                <td class="ex-cc-mono">{{ \Illuminate\Support\Str::limit($sq['signature'], 110) }}
                                    <div class="ex-cc-sub">Последний раз {{ $sq['last_at'] }} UTC</div>
                                </td>
                                <td>{{ $sq['hits'] }}</td>
                                <td><b>{{ $sq['max_ms'] }} мс</b></td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="ex-cc-sub">Медленных SQL-запросов за 24ч не зафиксировано.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        {{-- 6. Свежие ошибки laravel.log --}}
        <div class="ex-cc-card">
            <div class="ex-cc-title">
                <span>Свежие ошибки laravel.log (сгруппированы за 24ч)</span>
                <span class="ex-cc-sub">Всего записей: {{ $logs['errors_24h'] ?? 0 }}</span>
            </div>
            <table class="ex-cc-tbl">
                <thead><tr><th>Уровень</th><th>Сообщение</th><th>Кол-во</th><th>Последний раз</th></tr></thead>
                <tbody>
                    @forelse(($logs['grouped_24h'] ?? []) as $err)
                        <tr>
                            <td><span class="ex-cc-badge ex-cc-err">{{ $err['level'] }}</span></td>
                            <td class="ex-cc-mono">{{ $err['message'] }}</td>
                            <td><b>{{ $err['count'] }}</b></td>
                            <td class="ex-cc-sub">{{ $err['last_at'] }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="ex-cc-sub">Критических ошибок в laravel.log за последние 24 часа нет.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</x-filament-panels::page>
