<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Автоматический синк сезонных трендов по ключевым брендам через Gemini (с Google Search grounding)
 * с резервным фолбэком на Groq. Вызывается строго по крону / CLI (showcase:sync-trends).
 */
class HomeTrendSyncService
{
    private const ALLOWED_L1 = ['shoes', 'clothing', 'accessories', 'beauty', 'tech', 'toys', 'baby-mom'];

    /**
     * @return array{ok: bool, provider: ?string, count: int, rules: array<int, array<string, mixed>>, error: ?string}
     */
    public function sync(bool $dryRun = false): array
    {
        $brands = (array) config('home_showcase.anchor_brands', []);
        $perBrand = max(4, (int) config('home_showcase.items_per_brand', 7));
        $minValid = max(10, (int) config('home_showcase.min_valid_rules', 25));

        $prompt = $this->buildPrompt($brands, $perBrand);

        $rawText = null;
        $providerUsed = null;
        $errors = [];

        foreach ($this->buildProviderQueue() as $attempt) {
            try {
                $text = $attempt['type'] === 'gemini'
                    ? $this->callGemini($attempt['api_key'], $attempt['model'], $prompt, $attempt['grounded'])
                    : $this->callGroq($attempt['api_key'], $attempt['model'], $prompt);

                if (is_string($text) && trim($text) !== '') {
                    $parsed = $this->parseAndValidateRules($text, $brands);
                    if (count($parsed) >= $minValid) {
                        $rawText = $text;
                        $providerUsed = $attempt['label'];
                        break;
                    }
                    $errors[] = "{$attempt['label']}: too few valid rules (" . count($parsed) . ")";
                } else {
                    $errors[] = "{$attempt['label']}: empty response";
                }
            } catch (\Throwable $e) {
                $errors[] = "{$attempt['label']}: " . $e->getMessage();
                Log::warning('HomeTrendSync: provider attempt failed', [
                    'provider' => $attempt['label'],
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($rawText === null) {
            $errMsg = implode(' | ', $errors) ?: 'No configured LLM providers';
            Log::error('HomeTrendSync: all providers failed, keeping existing rules', ['errors' => $errMsg]);

            return [
                'ok' => false,
                'provider' => null,
                'count' => 0,
                'rules' => [],
                'error' => $errMsg,
            ];
        }

        $rules = $this->parseAndValidateRules($rawText, $brands);

        if (!$dryRun && Schema::hasTable('showcase_trend_rules')) {
            $now = now();
            DB::transaction(function () use ($rules, $now): void {
                DB::table('showcase_trend_rules')
                    ->where('source', 'llm')
                    ->delete();

                $rows = [];
                foreach ($rules as $rule) {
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
            'provider' => $providerUsed,
            'count' => count($rules),
            'rules' => $rules,
            'error' => null,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function buildProviderQueue(): array
    {
        $queue = [];
        $geminiKey = trim((string) config('services.gemini.api_key', ''));
        $geminiModel = trim((string) config('services.gemini.model', 'gemini-3.5-flash-lite'));

        if ($geminiKey !== '') {
            if ($geminiModel !== '') {
                $queue[] = [
                    'type' => 'gemini',
                    'api_key' => $geminiKey,
                    'model' => $geminiModel,
                    'grounded' => true,
                    'label' => "gemini:{$geminiModel}+search",
                ];
            }
            if ($geminiModel !== 'gemini-2.5-flash') {
                $queue[] = [
                    'type' => 'gemini',
                    'api_key' => $geminiKey,
                    'model' => 'gemini-2.5-flash',
                    'grounded' => true,
                    'label' => 'gemini:gemini-2.5-flash+search',
                ];
            }
            if ($geminiModel !== '') {
                $queue[] = [
                    'type' => 'gemini',
                    'api_key' => $geminiKey,
                    'model' => $geminiModel,
                    'grounded' => false,
                    'label' => "gemini:{$geminiModel}",
                ];
            }
        }

        $groqKey = trim((string) config('services.groq.api_key', ''));
        $groqModel = trim((string) config('services.groq.model', 'openai/gpt-oss-20b'));
        if ($groqKey !== '' && $groqModel !== '') {
            $queue[] = [
                'type' => 'groq',
                'api_key' => $groqKey,
                'model' => $groqModel,
                'grounded' => false,
                'label' => "groq:{$groqModel}",
            ];
        }

        return $queue;
    }

    private function buildPrompt(array $brands, int $perBrand): string
    {
        $date = now()->format('F Y');
        $month = (int) now()->format('n');
        $season = match (true) {
            in_array($month, [12, 1, 2], true) => 'Winter / Holiday gifting',
            in_array($month, [3, 4, 5], true) => 'Spring',
            in_array($month, [6, 7, 8], true) => 'Summer',
            default => 'Autumn / Back-to-city',
        };

        $brandList = implode(', ', $brands);

        return <<<PROMPT
You are a senior European fashion & retail merchandising analyst for a shopping aggregator serving Georgia & Greece (stores like Modivo, Epapoutsia, Notos, Notino, Adidas, Stradivarius, Samsonite).
Current date: {$date}. Current season: {$season}.

Task: Return the top {$perBrand} currently trending, high-demand, seasonal RETAIL products/models for EACH of these brands:
{$brandList}

CRITICAL RULES FOR FEED MATCHING:
1. Only include mainstream retail models actually sold in European department/online stores right now. Do NOT include resale-only hype collabs or unreleased drops (no StockX-only limited editions).
2. "must_tokens" MUST be 1 or 2 short lowercase English keywords/model codes that actually appear in European product titles (e.g. ["spezial"], ["530"], ["pegasus"], ["sauvage"], ["libre"], ["l.12.12"], ["baggy", "jeans"], ["bottled"], ["noelle"], ["spinner"]). Keep tokens concise so they match real store product titles!
3. "any_tokens" are 1-3 optional lowercase English keywords for extra relevance (e.g. ["gtx", "gore-tex", "og", "down", "parfum"]).
4. "exclude_tokens" should block wrong sub-items (e.g. ["kids", "junior", "infant", "baby"] for adult sneakers/apparel, or ["refill", "deodorant", "shower"] for flagship perfumes).
5. "category_l1" MUST be one of: shoes, clothing, accessories, beauty, tech, toys.
6. "rank" is integer 1..{$perBrand} within each brand (1 = hottest right now).
7. Output ONLY a valid JSON array. No markdown fences, no commentary, no citations.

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

        $response = Http::timeout(75)
            ->acceptJson()
            ->post($url, $payload);

        if (!$response->successful()) {
            throw new \RuntimeException('HTTP ' . $response->status() . ': ' . mb_substr($response->body(), 0, 240));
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

    private function callGroq(string $apiKey, string $model, string $prompt): ?string
    {
        $response = Http::timeout(60)
            ->withToken($apiKey)
            ->acceptJson()
            ->post('https://api.groq.com/openai/v1/chat/completions', [
                'model' => $model,
                'temperature' => 0.2,
                'max_tokens' => 4096,
                'messages' => [
                    ['role' => 'system', 'content' => 'You return strictly valid JSON arrays without markdown or extra text.'],
                    ['role' => 'user', 'content' => $prompt],
                ],
            ]);

        if (!$response->successful()) {
            throw new \RuntimeException('HTTP ' . $response->status() . ': ' . mb_substr($response->body(), 0, 240));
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

        $firstBracket = strpos($clean, '[');
        $lastBracket = strrpos($clean, ']');
        if ($firstBracket === false || $lastBracket === false || $lastBracket <= $firstBracket) {
            return [];
        }

        $json = substr($clean, $firstBracket, $lastBracket - $firstBracket + 1);
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [];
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
            if ($t === '' || mb_strlen($t) < 2 || mb_strlen($t) > 40) {
                continue;
            }
            $out[$t] = $t;
        }

        return array_values($out);
    }
}
