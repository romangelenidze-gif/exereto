<?php

namespace App\Console\Commands;

use App\Services\GroqAiService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class LlmHealthCheck extends Command
{
    protected $signature = 'llm:health {--no-live : Skip live API test call}';
    protected $description = 'Verify LLM translation pipeline, queue health, and trend grounding freshness';

    public function handle(GroqAiService $groq): int
    {
        $ok = true;

        $groqKey = trim((string) config('services.groq.api_key', ''));
        $geminiKey = trim((string) config('services.gemini.api_key', ''));
        $geminiModel = (string) config('services.gemini.model', '');

        $this->line('--- LLM Config ---');
        $this->line('Gemini key:   ' . ($geminiKey !== '' ? 'SET' : 'MISSING'));
        $this->line('Gemini model: ' . ($geminiModel !== '' ? $geminiModel : '(default)'));
        $this->line('Groq key:     ' . ($groqKey !== '' ? 'SET (recommended empty while restricted)' : 'DISABLED (OK)'));

        if ($geminiKey === '') {
            $this->error('FAIL: GEMINI_API_KEY is empty.');
            $ok = false;
        }

        $this->newLine();
        $this->line('--- Queues & Translations ---');
        $pending = Schema::hasTable('jobs') ? DB::table('jobs')->count() : 0;
        $failed = Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0;
        $this->line("Pending jobs: {$pending} | Failed jobs: {$failed}");
        if ($failed > 0) {
            $this->warn("WARN: {$failed} failed jobs in queue.");
            $ok = false;
        }

        if (Schema::hasTable('entity_translations')) {
            $total = DB::table('entity_translations')->count();
            $last24h = DB::table('entity_translations')->where('updated_at', '>=', now()->subDay())->count();
            $last7d = DB::table('entity_translations')->where('updated_at', '>=', now()->subDays(7))->count();
            $lastAt = DB::table('entity_translations')->max('updated_at');
            $this->line("entity_translations: total={$total}, 24h={$last24h}, 7d={$last7d}, last={$lastAt}");
        }

        if (Schema::hasTable('showcase_trend_rules')) {
            $row = DB::table('showcase_trend_rules')
                ->where('source', 'llm')
                ->selectRaw('COUNT(*) as cnt, SUM(CASE WHEN matched_count > 0 THEN 1 ELSE 0 END) as matched, MAX(updated_at) as last_upd')
                ->first();
            $this->line("Trend rules [llm]: total={$row->cnt}, matched={$row->matched}, last_upd={$row->last_upd}");
        }

        if (!$this->option('no-live') && $geminiKey !== '') {
            $this->newLine();
            $this->line('--- Live Translation Probe ---');
            $t0 = microtime(true);
            $res = $groq->translateEntitiesBatch(['Δερμάτινα αθλητικά παπούτσια'], 'title_prefix');
            $ms = (int) round((microtime(true) - $t0) * 1000);

            $usedModel = 'unknown';
            try {
                $ref = new \ReflectionProperty($groq, 'lastModel');
                $ref->setAccessible(true);
                $usedModel = (string) ($ref->getValue($groq) ?: 'unknown');
            } catch (\Throwable) {
            }

            if (is_array($res) && !empty($res[0]['en']) && !empty($res[0]['ru']) && !empty($res[0]['ka'])) {
                $this->info("OK ({$ms} ms, model={$usedModel}): en=\"{$res[0]['en']}\" | ru=\"{$res[0]['ru']}\" | ka=\"{$res[0]['ka']}\"");
            } else {
                $this->error("FAIL ({$ms} ms): LLM returned empty/invalid translation payload.");
                $ok = false;
            }
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
