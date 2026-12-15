<?php

namespace App\Services\Monitoring;

use App\Services\DiagnosticPrivacy;

final class LogStatistics
{
    private const MAX_BYTES = 524288;

    private function tail(string $path): string
    {
        if (! is_file($path) || ! ($file = @fopen($path, 'rb'))) {
            return '';
        }

        try {
            $size = fstat($file)['size'] ?? 0;
            if ($size > self::MAX_BYTES && fseek($file, -self::MAX_BYTES, SEEK_END) !== 0) {
                return '';
            }

            return (string) fread($file, self::MAX_BYTES);
        } finally {
            fclose($file);
        }
    }

    /** @return array{errors_15m: int, top_error_15m: ?string, errors_24h: int, llm_warnings_24h: int, grouped_24h: list<array{level: string, message: string, count: int, last_at: string}>} */
    public function read(string $path): array
    {
        $chunk = $this->tail($path);
        $cutoff24h = now()->subDay()->timestamp;
        $cutoff15m = now()->subMinutes(15)->timestamp;

        $errors15m = 0;
        $errors24h = 0;
        $llmWarnings24h = 0;
        $grouped = [];
        $recent = [];

        foreach (preg_split('/\r\n|\r|\n/', $chunk) ?: [] as $line) {
            if (! preg_match('/^\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\]\s+[a-zA-Z0-9_-]+\.(ERROR|CRITICAL|ALERT|EMERGENCY|WARNING):\s+(.*)$/', $line, $m)) {
                continue;
            }
            $ts = strtotime($m[1]);
            if ($ts === false || $ts < $cutoff24h) {
                continue;
            }

            $level = $m[2];
            $msg = trim($m[3]);

            if ($level === 'WARNING') {
                if (preg_match('/gemini|groq|TranslateFeedEntitiesJob|HomeTrendSync/i', $msg)) {
                    $llmWarnings24h++;
                }

                continue;
            }

            $errors24h++;

            // Группировка дублей (убираем JSON-хвост контекста)
            $clean = preg_replace('/\s*\{.*$/u', '', $msg) ?? $msg;
            $clean = mb_substr(DiagnosticPrivacy::message(trim($clean)), 0, 180);
            $key = md5($level.'|'.$clean);

            if ($ts >= $cutoff15m) {
                $errors15m++;
                $recent[$key] = ($recent[$key] ?? 0) + 1;
            }

            if (! isset($grouped[$key])) {
                $grouped[$key] = [
                    'level' => $level,
                    'message' => $clean,
                    'count' => 1,
                    'last_at' => $m[1],
                ];
            } else {
                $grouped[$key]['count']++;
                $grouped[$key]['last_at'] = max($grouped[$key]['last_at'], $m[1]);
            }
        }

        // The alert window is shorter than the dashboard ranking.
        $topRecent = null;
        foreach ($recent as $key => $count) {
            if ($topRecent === null || [$count, $grouped[$key]['last_at']] > [$recent[$topRecent], $grouped[$topRecent]['last_at']]) {
                $topRecent = $key;
            }
        }

        uasort($grouped, static fn (array $a, array $b): int => [$b['count'], $b['last_at']] <=> [$a['count'], $a['last_at']]);

        return [
            'errors_15m' => $errors15m,
            'top_error_15m' => $grouped[$topRecent]['message'] ?? null,
            'errors_24h' => $errors24h,
            'llm_warnings_24h' => $llmWarnings24h,
            'grouped_24h' => array_slice(array_values($grouped), 0, 12),
        ];
    }
}
