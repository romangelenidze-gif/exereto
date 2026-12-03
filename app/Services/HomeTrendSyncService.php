<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Автоматический синк сезонных трендов по ключевым брендам:
 * 1) Если настроен SERPER_API_KEY или TAVILY_API_KEY — собираем живые Google/Web SERP-сниппеты по каждому бренду
 *    и извлекаем структурированные токены через LLM в чистом JSON-режиме (настоящий RAG).
 * 2) Если внешнего Search API ключа нет — используем встроенный веб-поиск LLM
 *    (Groq openai/gpt-oss-120b & 20b с tools:[browser_search] -> Gemini+google_search).
 * 3) Резерв без веб-поиска (Gemini JSON -> Groq llama-3.3-70b -> Groq gpt-oss-20b), чтобы крон никогда не падал.
 */
class HomeTrendSyncService
{
    private const ALLOWED_L1 = ['shoes', 'clothing', 'accessories', 'beauty', 'tech', 'toys', 'baby-mom'];
    private const BRANDS_PER_BATCH = 3;

    /**
     * @return array{ok: bool, search_source: string, provider: ?string, count: int, rules: array<int, array<string, mixed>>, error: ?string}
     */
    public function sync(bool $dryRun = false): array
    {
        $brands = array_values((array) config('home_showcase.anchor_brands', []));
        $perBrand = max(4, (int) config('home_showcase.items_per_brand', 7));
        $minValid = max(10, (int) config('home_showcase.min_valid_rules', 25));

        [$dateLabel, $seasonLabel] = $this->currentSeasonContext();

        // Шаг 1: пытаемся собрать живой веб-контекст через Serper.dev или Tavily (если ключ задан)
        $webContextByBrand = [];
        $searchSource = 'llm_builtin_search';

        $serperKey = trim((string) config('services.serper.api_key', ''));
        $tavilyKey = trim((string) config('services.tavily.api_key', ''));

        if ($serperKey !== '') {
            $webContextByBrand = $this->fetchSerperEvidence($serperKey, $brands, $seasonLabel);
            if ($webContextByBrand !== []) {
                $searchSource = 'serper_google_serp';
            }
        } elseif ($tavilyKey !== '') {
            $webContextByBrand = $this->fetchTavilyEvidence($tavilyKey, $brands, $seasonLabel);
            if ($webContextByBrand !== []) {
                $searchSource = 'tavily_web_search';
            }
        }

        $hasExternalEvidence = $webContextByBrand !== [];
        $batches = array_chunk($brands, self::BRANDS_PER_BATCH);
        $allRules = [];
        $providersUsed = [];
        $errors = [];
        $disabledProviders = [];

        foreach ($batches as $batchIndex => $batchBrands) {
            if ($batchIndex > 0) {
                usleep(1000000); // 1 сек между батчами
            }

            $batchEvidence = [];
            foreach ($batchBrands as $brand) {
                if (!empty($webContextByBrand[$brand])) {
                    $batchEvidence[$brand] = $webContextByBrand[$brand];
                }
            }

            $prompt = $this->buildPrompt($batchBrands, $perBrand, $dateLabel, $seasonLabel, $batchEvidence);
            $batchRules = [];
            $batchMin = max(4, count($batchBrands) * 2);

            foreach ($this->buildProviderQueue($hasExternalEvidence) as $attempt) {
                $label = $attempt['label'];
                if (isset($disabledProviders[$label])) {
                    continue;
                }

                $maxRetries = ($attempt['type'] === 'gemini' && !$attempt['web_tool']) ? 2 : 1;

                for ($try = 1; $try <= $maxRetries; $try++) {
                    try {
                        $text = $attempt['type'] === 'gemini'
                            ? $this->callGemini($attempt['api_key'], $attempt['model'], $prompt, $attempt['web_tool'])
                            : $this->callGroq($attempt['api_key'], $attempt['model'], $prompt, $attempt['web_tool']);

                        if (is_string($text) && trim($text) !== '') {
                            $parsed = $this->parseAndValidateRules($text, $batchBrands);
                            if (count($parsed) >= $batchMin) {
                                $batchRules = $parsed;
                                $providersUsed[$label] = true;
                                break 2;
                            }
                            $errors[] = "b" . ($batchIndex + 1) . " {$label}: low rules (" . count($parsed) . ")";
                            break;
                        }

                        $errors[] = "b" . ($batchIndex + 1) . " {$label}: empty response";
                        break;
                    } catch (\Throwable $e) {
                        $msg = $e->getMessage();

                        // Не тратим время в следующих батчах на 404/400/недоступную квоту веб-поиска
                        if (
                            str_contains($msg, 'HTTP 404')
                            || str_contains($msg, 'HTTP 400')
                            || ($attempt['web_tool'] && str_contains($msg, 'HTTP 429'))
                        ) {
                            $disabledProviders[$label] = true;
                            $errors[] = "b" . ($batchIndex + 1) . " {$label}: " . mb_substr($msg, 0, 140);
                            break;
                        }

                        if ($try < $maxRetries && (str_contains($msg, 'HTTP 503') || str_contains($msg, 'HTTP 429'))) {
                            sleep($try * 3);
                            continue;
                        }

                        $errors[] = "b" . ($batchIndex + 1) . " {$label}: " . mb_substr($msg, 0, 140);
                        Log::warning('HomeTrendSync: provider attempt failed', [
                            'batch' => $batchIndex + 1,
                            'provider' => $label,
                            'error' => $msg,
                        ]);
                        break;
                    }
                }
            }

            foreach ($batchRules as $rule) {
                $allRules[] = $rule;
            }
        }

        // Определяем фактический источник данных для отчёта
        if (!$hasExternalEvidence) {
            $usedSearchModel = false;
            foreach (array_keys($providersUsed) as $pLabel) {
                if (str_contains($pLabel, '+browser_search') || str_contains($pLabel, '+search')) {
                    $usedSearchModel = true;
                    break;
                }
            }
            $searchSource = $usedSearchModel ? 'llm_builtin_search' : 'llm_knowledge_fallback';
        }

        // Дедупликация по brand|model
        $deduped = [];
        $seen = [];
        foreach ($allRules as $rule) {
            $key = mb_strtolower($rule['brand'] . '|' . $rule['model']);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $deduped[] = $rule;
        }

        if (count($deduped) < $minValid) {
            $errMsg = implode(' | ', $errors) ?: 'No configured LLM providers';
            Log::error('HomeTrendSync: insufficient valid rules, keeping existing table', [
                'received' => count($deduped),
                'required' => $minValid,
                'errors' => $errMsg,
            ]);

            return [
                'ok' => false,
                'search_source' => $searchSource,
                'provider' => $providersUsed !== [] ? implode(', ', array_keys($providersUsed)) : null,
                'count' => count($deduped),
                'rules' => $deduped,
                'error' => sprintf('Получено %d правил при минимуме %d. %s', count($deduped), $minValid, $errMsg),
            ];
        }

        if (!$dryRun && Schema::hasTable('showcase_trend_rules')) {
            $now = now();
            DB::transaction(function () use ($deduped, $now): void {
                DB::table('showcase_trend_rules')
                    ->where('source', 'llm')
                    ->delete();

                $rows = [];
                foreach ($deduped as $rule) {
                    $rows[] = [
                        'brand' => $rule['brand'],
                        'model' => $rule['model'],
                        'must_tokens' => json_encode($rule['must_tokens'], JSON_UNESCAPED_UNICODE),
                        'any_tokens' => json_encode($rule['any_tokens'], JSON_UNESCAPED_UNICODE),
                        'exclude_tokens' => json_encode($rule['exclude_tokens'], JSON_UNESCAPED_UNICODE),
                        'category_l1' => $rule['category_l1'],
                        'rank' => $rule['rank'],
                        'season_note' => $rule['season_note'],
                        'source' => 'llm',
                        'matched_count' => 0,
                        'is_active' => true,
                        'synced_at' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                foreach (array_chunk($rows, 50) as $chunk) {
                    DB::table('showcase_trend_rules')->insert($chunk);
                }
            });
        }

        return [
            'ok' => true,
            'search_source' => $searchSource,
            'provider' => implode(', ', array_keys($providersUsed)),
            'count' => count($deduped),
            'rules' => $deduped,
            'error' => null,
        ];
    }

    /**
     * Живые Google SERP-сниппеты через Serper.dev (15 запросов = ~0.6% бесплатной квоты).
     *
     * @param array<int, string> $brands
     * @return array<string, string>
     */
    private function fetchSerperEvidence(string $apiKey, array $brands, string $seasonLabel): array
    {
        $year = now()->format('Y');
        $evidence = [];

        foreach ($brands as $brand) {
            try {
                $response = Http::timeout(12)
                    ->withHeaders(['X-API-KEY' => $apiKey])
                    ->acceptJson()
                    ->post('https://google.serper.dev/search', [
                        'q' => sprintf('"%s" most popular trending bestselling models %s %s', $brand, $seasonLabel, $year),
                        'gl' => 'gr',
                        'hl' => 'en',
                        'num' => 5,
                    ]);

                if (!$response->successful()) {
                    Log::warning('HomeTrendSync: Serper failed', ['brand' => $brand, 'status' => $response->status()]);
                    if (in_array($response->status(), [401, 403, 429], true)) {
                        break;
                    }
                    continue;
                }

                $json = $response->json();
                $lines = [];

                $answer = data_get($json, 'answerBox.snippet') ?: data_get($json, 'answerBox.answer');
                if (is_string($answer) && trim($answer) !== '') {
                    $lines[] = '- ' . mb_substr(trim($answer), 0, 220);
                }

                foreach (array_slice((array) data_get($json, 'organic', []), 0, 5) as $hit) {
                    $title = trim((string) ($hit['title'] ?? ''));
                    $snippet = trim((string) ($hit['snippet'] ?? ''));
                    if ($title !== '' || $snippet !== '') {
                        $lines[] = '- ' . mb_substr(trim($title . ': ' . $snippet), 0, 230);
                    }
                }

                if ($lines !== []) {
                    $evidence[$brand] = implode("\n", $lines);
                }
            } catch (\Throwable $e) {
                Log::warning('HomeTrendSync: Serper exception', ['brand' => $brand, 'error' => $e->getMessage()]);
            }
        }

        return $evidence;
    }

    /**
     * Живой веб-контекст через Tavily Search API.
     *
     * @param array<int, string> $brands
     * @return array<string, string>
     */
    private function fetchTavilyEvidence(string $apiKey, array $brands, string $seasonLabel): array
    {
        $year = now()->format('Y');
        $evidence = [];

        foreach ($brands as $brand) {
            try {
                $response = Http::timeout(15)
                    ->withToken($apiKey)
                    ->acceptJson()
                    ->post('https://api.tavily.com/search', [
                        'query' => sprintf('%s most popular trending bestselling models %s %s Europe', $brand, $seasonLabel, $year),
                        'search_depth' => 'basic',
                        'max_results' => 4,
                    ]);

                if (!$response->successful()) {
                    Log::warning('HomeTrendSync: Tavily failed', ['brand' => $brand, 'status' => $response->status()]);
                    if (in_array($response->status(), [401, 403, 429], true)) {
                        break;
                    }
                    continue;
                }

                $lines = [];
                foreach (array_slice((array) data_get($response->json(), 'results', []), 0, 4) as $hit) {
                    $title = trim((string) ($hit['title'] ?? ''));
                    $content = trim((string) ($hit['content'] ?? ''));
                    if ($title !== '' || $content !== '') {
                        $lines[] = '- ' . mb_substr(trim($title . ': ' . $content), 0, 240);
                    }
                }

                if ($lines !== []) {
                    $evidence[$brand] = implode("\n", $lines);
                }
            } catch (\Throwable $e) {
                Log::warning('HomeTrendSync: Tavily exception', ['brand' => $brand, 'error' => $e->getMessage()]);
            }
        }

        return $evidence;
    }

    /**
     * Очередь LLM-провайдеров:
     * - Если уже собрали живой SERP через Serper/Tavily: сразу чистый быстрый JSON-режим (Groq llama-3.3 -> Gemini -> gpt-oss).
     * - Если SERP-ключа нет: сначала модели со встроенным живым веб-поиском (Groq gpt-oss + browser_search -> Gemini + google_search), затем резерв.
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildProviderQueue(bool $hasExternalEvidence): array
    {
        $queue = [];
        $geminiKey = trim((string) config('services.gemini.api_key', ''));
        $geminiModel = trim((string) config('services.gemini.model', 'gemini-3.5-flash-lite'));
        $groqKey = trim((string) config('services.groq.api_key', ''));
        $primaryGroq = trim((string) config('services.groq.model', 'openai/gpt-oss-20b'));
        $fallbacks = array_filter(array_map('trim', explode(',', (string) config('services.groq.fallback_models', ''))));

        if (!$hasExternalEvidence) {
            // 1. Встроенный живой browser_search на Groq (production на gpt-oss-120b и gpt-oss-20b)
            if ($groqKey !== '') {
                foreach (['openai/gpt-oss-120b', 'openai/gpt-oss-20b'] as $ossModel) {
                    $queue[] = [
                        'type' => 'groq',
                        'api_key' => $groqKey,
                        'model' => $ossModel,
                        'web_tool' => true,
                        'label' => "groq:{$ossModel}+browser_search",
                    ];
                }
            }

            // 2. Gemini Google Search grounding (если на тарифе есть квота)
            if ($geminiKey !== '' && $geminiModel !== '') {
                $queue[] = [
                    'type' => 'gemini',
                    'api_key' => $geminiKey,
                    'model' => $geminiModel,
                    'web_tool' => true,
                    'label' => "gemini:{$geminiModel}+search",
                ];
            }
        }

        // 3. Чистый быстрый JSON-режим (основной при Serper/Tavily RAG, либо резерв при отказе web_tool)
        if ($geminiKey !== '' && $geminiModel !== '') {
            $queue[] = [
                'type' => 'gemini',
                'api_key' => $geminiKey,
                'model' => $geminiModel,
                'web_tool' => false,
                'label' => "gemini:{$geminiModel}",
            ];
        }

        if ($groqKey !== '') {
            $groqPlain = [];
            foreach (array_merge(['llama-3.3-70b-versatile', $primaryGroq], $fallbacks) as $m) {
                if ($m !== '' && !in_array($m, $groqPlain, true)) {
                    $groqPlain[] = $m;
                }
            }
            foreach ($groqPlain as $m) {
                $queue[] = [
                    'type' => 'groq',
                    'api_key' => $groqKey,
                    'model' => $m,
                    'web_tool' => false,
                    'label' => "groq:{$m}",
                ];
            }
        }

        return $queue;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function currentSeasonContext(): array
    {
        $date = now()->format('F Y');
        $month = (int) now()->format('n');
        $season = match (true) {
            in_array($month, [12, 1, 2], true) => 'Winter',
            in_array($month, [3, 4, 5], true) => 'Spring',
            in_array($month, [6, 7, 8], true) => 'Summer',
            default => 'Autumn',
        };

        return [$date, $season];
    }

    /**
     * @param array<int, string> $brands
     * @param array<string, string> $evidenceByBrand
     */
    private function buildPrompt(
        array $brands,
        int $perBrand,
        string $dateLabel,
        string $seasonLabel,
        array $evidenceByBrand
    ): string {
        $brandList = implode(', ', $brands);

        $evidenceBlock = '';
        if ($evidenceByBrand !== []) {
            $parts = ["LIVE WEB SEARCH EVIDENCE (prioritize real current retail models mentioned below):"];
            foreach ($evidenceByBrand as $brand => $snippets) {
                $parts[] = "[{$brand}]\n{$snippets}";
            }
            $evidenceBlock = "\n\n" . implode("\n\n", $parts) . "\n";
        }

        return <<<PROMPT
You are a senior European fashion & retail merchandising analyst for a shopping aggregator serving Georgia & Greece (stores like Modivo, Epapoutsia, Notos, Notino, Adidas, Stradivarius, Samsonite).
Current date: {$dateLabel}. Current season: {$seasonLabel}.

Task: Return the top {$perBrand} currently trending, high-demand, seasonal RETAIL products/models for EACH of these brands:
{$brandList}
{$evidenceBlock}
CRITICAL RULES FOR FEED MATCHING:
1. Only include mainstream retail models actually sold in European department/online stores right now. Do NOT include resale-only hype collabs or unreleased drops.
2. "must_tokens" MUST be 1 or 2 short lowercase English keywords/model codes that actually appear in European product titles (e.g. ["spezial"], ["530"], ["pegasus"], ["sauvage"], ["libre"], ["polo"], ["baggy"], ["bottled"], ["noelle"], ["spinner"]). Keep tokens concise!
3. "any_tokens" are 1-3 optional lowercase English keywords for extra relevance.
4. "exclude_tokens" block wrong sub-items (e.g. ["kids", "junior", "infant", "baby"] for adult shoes/clothing, or ["refill", "deodorant", "shower"] for perfumes).
5. "category_l1" MUST be one of: shoes, clothing, accessories, beauty, tech, toys.
6. "rank" is integer 1..{$perBrand} within each brand (1 = hottest right now).
7. Output ONLY a valid raw JSON array. No markdown fences, no commentary, no citations.

JSON schema per element:
{"brand":"Adidas","model":"Handball Spezial","must_tokens":["spezial"],"any_tokens":["handball"],"exclude_tokens":["kids","junior","infant"],"category_l1":"shoes","rank":1,"season_note":"Winter suede retro trend"}
PROMPT;
    }

    private function callGemini(string $apiKey, string $model, string $prompt, bool $grounded): ?string
    {
        $url = sprintf(
            'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent?key=%s',
            rawurlencode($model),
            rawurlencode($apiKey)
        );

        $payload = [
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => [['text' => $prompt]],
                ],
            ],
            'generationConfig' => [
                'temperature' => 0.2,
                'maxOutputTokens' => 8192,
            ],
        ];

        if ($grounded) {
            $payload['tools'] = [
                ['google_search' => new \stdClass()],
            ];
        } else {
            $payload['generationConfig']['responseMimeType'] = 'application/json';
        }

        $response = Http::timeout($grounded ? 80 : 60)
            ->acceptJson()
            ->post($url, $payload);

        if (!$response->successful()) {
            throw new \RuntimeException('HTTP ' . $response->status() . ': ' . mb_substr($response->body(), 0, 220));
        }

        $parts = data_get($response->json(), 'candidates.0.content.parts', []);
        if (!is_array($parts)) {
            return null;
        }

        $chunks = [];
        foreach ($parts as $part) {
            if (is_array($part) && isset($part['text']) && is_string($part['text'])) {
                $chunks[] = $part['text'];
            }
        }

        return implode("\n", $chunks);
    }

    private function callGroq(string $apiKey, string $model, string $prompt, bool $browserSearch): ?string
    {
        $payload = [
            'model' => $model,
            'temperature' => 0.2,
            'max_completion_tokens' => 6144,
            'messages' => [
                [
                    'role' => 'system',
                    'content' => $browserSearch
                        ? 'Use browser_search to verify current seasonal bestselling retail models in Europe, then return ONLY a raw valid JSON array matching the requested schema. No markdown, no citations, no extra text.'
                        : 'Return strictly a raw JSON array matching the requested schema. No markdown, no explanations.',
                ],
                ['role' => 'user', 'content' => $prompt],
            ],
        ];

        if (str_contains(mb_strtolower($model), 'gpt-oss')) {
            $payload['reasoning_effort'] = 'low';
        }

        if ($browserSearch) {
            $payload['tools'] = [
                ['type' => 'browser_search'],
            ];
        }

        $response = Http::timeout($browserSearch ? 95 : 60)
            ->withToken($apiKey)
            ->acceptJson()
            ->post('https://api.groq.com/openai/v1/chat/completions', $payload);

        if (!$response->successful()) {
            throw new \RuntimeException('HTTP ' . $response->status() . ': ' . mb_substr($response->body(), 0, 220));
        }

        $content = data_get($response->json(), 'choices.0.message.content');

        return is_string($content) ? $content : null;
    }

    /**
     * @param array<int, string> $allowedBrands
     * @return array<int, array<string, mixed>>
     */
    private function parseAndValidateRules(string $raw, array $allowedBrands): array
    {
        $clean = trim($raw);
        $clean = preg_replace('/^```(?:json)?\s*/i', '', $clean) ?? $clean;
        $clean = preg_replace('/\s*```\s*$/', '', $clean) ?? $clean;

        $decoded = json_decode($clean, true);
        if (!is_array($decoded)) {
            $firstBracket = strpos($clean, '[');
            $lastBracket = strrpos($clean, ']');
            if ($firstBracket === false || $lastBracket === false || $lastBracket <= $firstBracket) {
                return [];
            }
            $json = substr($clean, $firstBracket, $lastBracket - $firstBracket + 1);
            $decoded = json_decode($json, true);
        }

        if (!is_array($decoded)) {
            return [];
        }

        if (!array_is_list($decoded)) {
            foreach ($decoded as $val) {
                if (is_array($val) && array_is_list($val)) {
                    $decoded = $val;
                    break;
                }
            }
        }

        $canonicalBrands = [];
        foreach ($allowedBrands as $b) {
            $canonicalBrands[mb_strtolower(trim($b))] = trim($b);
        }

        $seen = [];
        $valid = [];

        foreach ($decoded as $item) {
            if (!is_array($item)) {
                continue;
            }

            $brandRaw = trim((string) ($item['brand'] ?? ''));
            $modelRaw = trim((string) ($item['model'] ?? ''));
            if ($brandRaw === '' || $modelRaw === '') {
                continue;
            }

            $brandKey = mb_strtolower($brandRaw);
            $brand = $canonicalBrands[$brandKey] ?? $brandRaw;

            $mustTokens = $this->normalizeTokens($item['must_tokens'] ?? []);
            if ($mustTokens === []) {
                continue;
            }

            $anyTokens = $this->normalizeTokens($item['any_tokens'] ?? []);
            $excludeTokens = $this->normalizeTokens($item['exclude_tokens'] ?? []);

            $catRaw = mb_strtolower(trim((string) ($item['category_l1'] ?? '')));
            $categoryL1 = in_array($catRaw, self::ALLOWED_L1, true) ? $catRaw : null;

            $rank = max(1, min(20, (int) ($item['rank'] ?? 10)));
            $seasonNote = mb_substr(trim((string) ($item['season_note'] ?? '')), 0, 175) ?: null;

            $dedupeKey = mb_strtolower($brand) . '|' . mb_strtolower($modelRaw);
            if (isset($seen[$dedupeKey])) {
                continue;
            }
            $seen[$dedupeKey] = true;

            $valid[] = [
                'brand' => mb_substr($brand, 0, 100),
                'model' => mb_substr($modelRaw, 0, 160),
                'must_tokens' => array_slice($mustTokens, 0, 3),
                'any_tokens' => array_slice($anyTokens, 0, 5),
                'exclude_tokens' => array_slice($excludeTokens, 0, 8),
                'category_l1' => $categoryL1,
                'rank' => $rank,
                'season_note' => $seasonNote,
            ];
        }

        return $valid;
    }

    /**
     * @param mixed $input
     * @return array<int, string>
     */
    private function normalizeTokens(mixed $input): array
    {
        if (!is_array($input)) {
            return [];
        }

        $out = [];
        foreach ($input as $token) {
            if (!is_string($token) && !is_numeric($token)) {
                continue;
            }
            $t = mb_strtolower(trim((string) $token));
            $t = preg_replace('/[\x{2010}-\x{2015}\x{2212}]/u', '-', $t) ?? $t;
            if ($t === '' || mb_strlen($t) < 2 || mb_strlen($t) > 40) {
                continue;
            }
            $out[$t] = $t;
        }

        return array_values($out);
    }
}
