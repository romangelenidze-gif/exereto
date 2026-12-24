<?php

namespace App\Services\Monitoring;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class DailyDigest
{
    public function render(array $metrics, array $feedStats, HealthHistory $history, ?array $llmProbe): string
    {
        $tasks = $this->digestTasks($feedStats['run_id']);
        $activity = $history->activity;
        $avgMs = $history->http['avg_ms'] ?? $metrics['http']['ms'] ?? 0;
        $p95Ms = $history->http['p95_ms'] ?? $metrics['http']['ms'] ?? 0;
        $downtimeChecks = $history->http['downtime'];
        $totalChecks = $history->http['total'];

        $hasProblems = $tasks['failed'] || $tasks['warning'] !== null
            || ($metrics['currency']['stale'] ?? true)
            || ! empty($feedStats['drops'])
            || ($metrics['queues']['failed'] > 0)
            || ! $metrics['infra']['meili_ok']
            || ($metrics['http']['status'] !== 200)
            || ($llmProbe !== null && ! $llmProbe['ok'])
            || ($downtimeChecks > 0);

        $headerEmoji = $hasProblems ? '🟡' : '🟢';
        $dateStr = now()->timezone('Asia/Tbilisi')->format('d.m.Y H:i');

        $lines = [];
        $lines[] = "{$headerEmoji} <b>Exereto — Утренняя сводка ({$dateStr})</b>";
        $lines[] = '';
        $lines[] = '<b>🌐 Сайт (24ч):</b> HTTP '.($metrics['http']['status'] ?? '—')
            ." | avg {$avgMs} мс | p95 {$p95Ms} мс"
            .($downtimeChecks > 0 ? " | ⚠️ сбоев: {$downtimeChecks}/{$totalChecks}" : ' | сбоев: 0');

        if ($llmProbe !== null) {
            $llmIcon = $llmProbe['ok'] ? '✅' : '❌';
            $lines[] = "<b>🤖 LLM Gemini:</b> {$llmIcon} {$llmProbe['model']} ({$llmProbe['ms']} мс) | warn: {$metrics['llm']['warnings_24h']}";
        } else {
            $lines[] = "<b>🤖 LLM:</b> {$metrics['llm']['gemini_model']} | warn: {$metrics['llm']['warnings_24h']}";
        }
        $lines[] = "📚 Обновлено записей словаря за 24ч · <b>{$metrics['llm']['translations_24h']}</b>";
        foreach ($metrics['llm']['title_counts'] ?? [] as $locale => $counts) {
            $lines[] = '<b>Названия '.strtoupper($locale).'</b> · '.($counts['automatic'] ?? 0).' авто · '
                .($counts['confirmed'] ?? 0).' подтверждено · '.($counts['review'] ?? 0).' на проверке';
        }

        $lines[] = "<b>⚙️ Очереди:</b> pending {$metrics['queues']['pending']} | failed <b>{$metrics['queues']['failed']}</b> | Meilisearch: ".($metrics['infra']['meili_ok'] ? 'OK' : '❌ DOWN');
        $lines[] = '<b>EUR/GEL:</b> '.($metrics['currency']['rate'] ?? '—').' с '.($metrics['currency']['date'] ?? '—')
            .(($metrics['currency']['stale'] ?? true) ? ' ⚠️ Проверьте обновление' : '');
        if ($tasks['warning'] !== null) {
            $lines[] = '⚠️ '.$tasks['warning'];
        }
        $lines[] = '<b>📦 Каталог:</b> '.($feedStats['captured_at'] === null
            ? 'нет сохранённого снимка'
            : number_format($feedStats['total_active'], 0, '.', ' ').' активных товаров ('.count($feedStats['counts_map']).' фидов)'
                .' · '.($tasks['warning'] !== null ? 'прошлый снимок ' : 'снимок ').$feedStats['captured_at'].' UTC');

        if (! empty($feedStats['drops'])) {
            foreach ($feedStats['drops'] as $d) {
                $lines[] = "   ⚠️ Просадка <b>{$d['feed']}</b>: {$d['prev']} → {$d['now']} ({$d['delta_pct']}%)";
            }
        }

        $lines[] = '<b>🖥 VPS:</b> Load '.($metrics['infra']['load_1m'] ?? '—')
            .' | RAM '.($metrics['infra']['ram_used_pct'] ?? '—').'%'
            .' | Disk '.($metrics['infra']['disk_used_pct'] ?? '—').'%'
            .' | /dev/shm '.($metrics['infra']['shm_used_pct'] ?? '—').'%'
            .' | Redis '.($metrics['infra']['redis_mb'] ?? '—').' МБ';

        if (isset($activity['peak_read_rate'])) {
            $hitRate = isset($activity['hit_pct']) ? $activity['hit_pct'].'%' : 'н/д';
            $lines[] = "<b>InnoDB (24ч):</b> кеш {$hitRate} | пик чтений {$activity['peak_read_rate']}/с в {$activity['peak_time']} UTC";
        }
        if (isset($activity['swap_in'], $activity['swap_out'])) {
            $lines[] = '<b>SWAP (24ч):</b> прочитано '.number_format($activity['swap_in'], 0, '.', ' ')
                .' | записано '.number_format($activity['swap_out'], 0, '.', ' ').' стр.';
        }

        $lines[] = "<b>🔎 Логи и тормоза (24ч):</b> ошибок {$metrics['logs']['errors_24h']} | медленных запросов/SQL: {$metrics['slow']['last_24h']}";

        if ($tasks['lines'] !== []) {
            $lines[] = '';
            $lines[] = '<b>🌙 Ночные задачи (с 00:00 UTC):</b>';
            foreach ($tasks['lines'] as $tl) {
                $lines[] = $tl;
            }
        }

        $lines[] = '';
        $lines[] = TelegramNotifier::dashboardLink();

        return implode("\n", $lines);
    }

    /** @return array{lines: list<string>, warning: ?string, failed: bool} */
    private function digestTasks(?int $snapshotRunId): array
    {
        $now = now('UTC');
        $runs = Schema::hasTable('system_task_runs')
            ? DB::table('system_task_runs')
                ->where('started_at', '>=', $now->copy()->startOfDay())
                ->orderByDesc('id')
                ->get(['id', 'command', 'status', 'duration_ms', 'started_at', 'finished_at'])
                ->unique('command')->keyBy('command')
            : collect();

        $import = $runs->get('feeds:sync-all');
        $warning = match ($import?->status) {
            'ok' => $snapshotRunId === $import->id && $import->finished_at !== null
                ? null : 'Импорт завершён без нового снимка каталога.',
            'running' => 'Импорт ещё выполняется.',
            'failed' => 'Импорт завершился с ошибкой.',
            default => 'Сегодня запуск импорта не зарегистрирован.',
        };
        $lines = [];
        $failed = false;
        foreach ($runs as $r) {
            if (in_array($r->command, ['sitemap:generate', 'prices:notify-drops'], true)
                && ($import?->status !== 'ok' || ! $import->finished_at || $r->started_at < $import->finished_at)) {
                continue;
            }
            $icon = match ($r->status) {
                'ok' => '✅', 'failed' => '❌', default => '⏳',
            };
            $failed = $failed || $r->status === 'failed';
            $duration = $r->duration_ms === null ? '—' : ($r->duration_ms >= 60000
                ? round($r->duration_ms / 60000, 1).' мин' : round($r->duration_ms / 1000, 1).' с');
            $lines[] = "{$icon} <code>".e($r->command)."</code> ({$duration})";
        }

        return ['lines' => $lines, 'warning' => $warning, 'failed' => $failed];
    }
}
