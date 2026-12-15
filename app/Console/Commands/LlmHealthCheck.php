<?php

namespace App\Console\Commands;

use App\Services\GroqAiService;
use App\Services\LlmStatistics;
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
        $this->line('Gemini key:   '.($geminiKey !== '' ? 'SET' : 'MISSING'));
        $this->line('Gemini model: '.($geminiModel !== '' ? $geminiModel : '(default)'));
        $this->line('Groq key:     '.($groqKey !== '' ? 'SET (recommended empty while restricted)' : 'DISABLED (OK)'));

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

        $translations = LlmStatistics::translations();
        if ($translations !== null) {
            $this->line("entity_translations: total={$translations['total']}, 24h={$translations['last_24h']}, 7d={$translations['last_7d']}, last={$translations['last_at']}");
        }

        $trends = LlmStatistics::trends();
        if ($trends !== null) {
            $this->line("Trend rules [llm]: total={$trends['total']}, matched={$trends['matched']}, last_upd={$trends['last_at']}");
        }

        if (! $this->option('no-live') && $geminiKey !== '') {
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

            if (is_array($res) && ! empty($res[0]['en']) && ! empty($res[0]['ru']) && ! empty($res[0]['ka'])) {
                $this->info("OK ({$ms} ms, model={$usedModel}): en=\"{$res[0]['en']}\" | ru=\"{$res[0]['ru']}\" | ka=\"{$res[0]['ka']}\"");
            } else {
                $this->error("FAIL ({$ms} ms): LLM returned empty/invalid translation payload.");
                $ok = false;
            }
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
