<?php

namespace App\Services;

use App\Services\Feeds\ColorNormalizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Категорийный LLM-граундинг сезонных трендов по всему каталогу (без зашитого списка брендов):
 * - Анализирует 7 направлений (shoes, clothing, accessories, beauty, tech, toys, baby-mom)
 *   через Serper / Tavily / встроенный веб-поиск LLM (модные издания, обзоры, реальный спрос Европы).
 * - Динамически передаёт в контекст живые бренды из feed_products по каждой категории.
 * - Для каждого тренда формирует 2 слоя: точный (brand + must_tokens) и стилевую альтернативу
 *   (alt_tokens + alt_color) на случай, если точного бренда или модели нет в наших магазинах.
 */
class HomeTrendSyncService
{
    private const ALLOWED_L1 = ['shoes', 'clothing', 'accessories', 'beauty', 'tech', 'toys', 'baby-mom'];

    /**
     * @var array<string, array{label: string, count: int, query: string, guidance: string}>
     */
    private const TRACKS = [
        'shoes' => [
            'label' => 'Footwear (sneakers, boots, loafers, flats, running shoes)',
            'count' => 16,
            'query' => 'most popular trending sneakers boots loafers shoes Europe %s %s Vogue GQ Elle bestseller',
            'guidance' => 'Include retro suede sneakers, runner silhouettes, winter/seasonal boots, loafers, and everyday trainers across diverse brands (max 2 items per brand).',
        ],
        'clothing' => [
            'label' => 'Apparel (outerwear, coats, jackets, denim/jeans, knitwear, sportswear, dresses)',
            'count' => 16,
            'query' => 'fashion trends coats jackets jeans knitwear apparel Europe %s %s Vogue Elle Bazaar',
            'guidance' => 'Focus on wearable European seasonal trends (jackets, coats, baggy/wide jeans, wool knitwear, polo/sweatshirts, dresses) across diverse brands (max 2 per brand).',
        ],
        'accessories' => [
            'label' => 'Fashion Accessories (handbags, crossbody bags, sunglasses, watches, scarves, belts)',
            'count' => 14,
            'query' => 'trending handbags tote bags sunglasses watches accessories Europe %s %s Vogue Elle',
            'guidance' => 'Prioritize everyday fashion bags, shoulder/hobo/tote bags, sunglasses, watches, and leather goods. Include at most 1 travel/luggage item; do NOT focus on suitcases.',
        ],
        'beauty' => [
            'label' => 'Beauty & Fragrance (perfumes, skincare serums, lip/cheek makeup, haircare)',
            'count' => 14,
            'query' => 'viral bestselling trending perfumes skincare makeup Europe %s %s Allure Vogue Sephora Notino',
            'guidance' => 'Cover viral fragrances (EDP/Parfum/Elixir), trending dermocosmetics/serums, and viral lip/face makeup across diverse brands (max 2 per brand).',
        ],
        'tech' => [
            'label' => 'Consumer Tech (smartphones, wireless earbuds, headphones, smartwatches, gaming, speakers)',
            'count' => 12,
            'query' => 'bestselling trending smartphones earbuds headphones smartwatches gaming Europe %s %s',
            'guidance' => 'Include mainstream flagship & mid-range consumer electronics actually sold in European retailers (max 2 per brand).',
        ],
        'toys' => [
            'label' => 'Toys & Games (LEGO sets, dolls, collectibles, board games, STEM/RC toys)',
            'count' => 10,
            'query' => 'most popular bestselling toys LEGO dolls board games gifts Europe %s %s',
            'guidance' => 'Focus on top-selling toy lines and giftable sets sold in European toy stores (max 2 per brand).',
        ],
        'baby-mom' => [
            'label' => 'Kids & Baby Fashion (kids sneakers, winter jackets, tracksuits, school backpacks)',
            'count' => 10,
            'query' => 'popular kids sneakers jackets tracksuits school backpacks Europe %s %s',
            'guidance' => 'Focus on popular children apparel, footwear, and everyday gear (max 2 per brand).',
        ],
    ];

    /**
     * @return array{ok: bool, search_source: string, provider: ?string, count: int, rules: array<int, array<string, mixed>>, error: ?string}
     */
    public function sync(bool $dryRun = false): array
    {
        $minValid = max(15, (int) config('home_showcase.min_valid_rules', 25));
        [$dateLabel, $seasonLabel] = $this->currentSeasonContext();

        $catalogBrandsByL1 = $this->loadCatalogBrandsByL1();

        // Шаг 1: живой веб-контекст по каждой категории через Serper.dev или Tavily
        $webContextByTrack = [];
        $searchSource = 'llm_builtin_search';

        $serperKey = trim((string) config('services.serper.api_key', ''));
        $tavilyKey = trim((string) config('services.tavily.api_key', ''));

        if ($serperKey !== '') {
            $webContextByTrack = $this->fetchSerperEvidence($serperKey, $seasonLabel);
            if ($webContextByTrack !== []) {
                $searchSource = 'serper_google_serp';
            }
        } elseif ($tavilyKey !== '') {
            $webContextByTrack = $this->fetchTavilyEvidence($tavilyKey, $seasonLabel);
            if ($webContextByTrack !== []) {
                $searchSource = 'tavily_web_search';
            }
        }

        $hasExternalEvidence = $webContextByTrack !== [];
        $allRules = [];
        $providersUsed = [];
        $errors = [];
        $disabledProviders = [];
        $trackIndex = 0;

        foreach (self::TRACKS as $l1 => $trackCfg) {
            if ($trackIndex > 0) {
                sleep(22);
            }
            $trackIndex++;

            $availableBrands = $catalogBrandsByL1[$l1] ?? [];
            $evidence = $webContextByTrack[$l1] ?? '';
            $prompt = $this->buildCategoryPrompt(
                $l1,
                $trackCfg,
                $availableBrands,
                $dateLabel,
                $seasonLabel,
                $evidence
            );

            $batchRules = [];
            $batchMin = max(4, (int) floor($trackCfg['count'] * 0.4));

            foreach ($this->buildProviderQueue($hasExternalEvidence) as $attempt) {
                $label = $attempt['label'];
                if (isset($disabledProviders[$label])) {
                    continue;
                }

                $maxRetries = 3;

                for ($try = 1; $try <= $maxRetries; $try++) {
                    try {
                        $text = $attempt['type'] === 'gemini'
                            ? $this->callGemini($attempt['api_key'], $attempt['model'], $prompt, $attempt['web_tool'])
                            : $this->callGroq($attempt['api_key'], $attempt['model'], $prompt, $attempt['web_tool']);

                        if (is_string($text) && trim($text) !== '') {
                            $parsed = $this->parseAndValidateRules($text, $l1, $availableBrands);
                            if (count($parsed) >= $batchMin) {
                                $batchRules = $parsed;
                                $providersUsed[$label] = true;
                                break 2;
                            }
                            $errors[] = "{$l1} {$label}: low rules (" . count($parsed) . ")";
                            break;
                        }

                        $errors[] = "{$l1} {$label}: empty response";
                        break;
                    } catch (\Throwable $e) {
                        $msg = $e->getMessage();
                        $retryAfter = 0;
                        if (preg_match('/\[retry_after=(\d+)\]/', $msg, $m)) {
                            $retryAfter = (int) $m[1];
                        }

                        $isHardQuota = preg_match('/exceeded your current quota|billing|per\s*day|tokens per day|requests per day|\bTPD\b|\bRPD\b/i', $msg) === 1;

                        if (
                            str_contains($msg, 'HTTP 404')
                            || str_contains($msg, 'HTTP 400')
                            || $isHardQuota
                            || $retryAfter > 120
                        ) {
                            $disabledProviders[$label] = true;
                            $errors[] = "{$l1} {$label}: " . mb_substr($msg, 0, 140);
                            break;
                        }

                        if ($try < $maxRetries && (str_contains($msg, 'HTTP 503') || str_contains($msg, 'HTTP 429'))) {
                            $wait = $retryAfter > 0
                                ? max(10, min(65, $retryAfter + 2))
                                : min(60, $try * 18);
                            sleep($wait);
                            continue;
                        }

                        $errors[] = "{$l1} {$label}: " . mb_substr($msg, 0, 140);
                        Log::warning('HomeTrendSync: provider attempt failed', [
                            'track' => $l1,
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

        // Дедупликация по brand|model и ограничение на доминирование одного бренда
        $deduped = [];
        $seen = [];
        $brandTrackCount = [];
        foreach ($allRules as $rule) {
            $key = mb_strtolower($rule['brand'] . '|' . $rule['model']);
            if (isset($seen[$key])) {
                continue;
            }
            $btKey = mb_strtolower($rule['brand']) . '|' . ($rule['category_l1'] ?? 'other');
            $brandTrackCount[$btKey] = ($brandTrackCount[$btKey] ?? 0) + 1;
            if ($brandTrackCount[$btKey] > 3) {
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
            $hasAltCols = Schema::hasColumn('showcase_trend_rules', 'alt_tokens');
            $now = now();

            DB::transaction(function () use ($deduped, $now, $hasAltCols): void {
                DB::table('showcase_trend_rules')
                    ->where('source', 'llm')
                    ->delete();

                $rows = [];
                foreach ($deduped as $rule) {
                    $row = [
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

                    if ($hasAltCols) {
                        $row['alt_tokens'] = json_encode($rule['alt_tokens'], JSON_UNESCAPED_UNICODE);
                        $row['alt_color'] = $rule['alt_color'];
                        $row['alt_matched_count'] = 0;
                    }

                    $rows[] = $row;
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
     * Динамически собирает топ-50 реально доступных брендов в каждой L1-категории из feed_products.
     *
     * @return array<string, array<int, string>>
     */
    private function loadCatalogBrandsByL1(): array
    {
        if (!Schema::hasTable('categories') || !Schema::hasTable('feed_products')) {
            return [];
        }

        $cats = DB::table('categories')->select(['id', 'parent_id', 'slug'])->get();
        $parentMap = [];
        $slugMap = [];
        foreach ($cats as $c) {
            $id = (int) $c->id;
            $parentMap[$id] = $c->parent_id !== null ? (int) $c->parent_id : null;
            $slugMap[$id] = (string) $c->slug;
        }

        $catToL1 = [];
        foreach ($slugMap as $id => $slug) {
            $cur = $id;
            $guard = 0;
            while ($parentMap[$cur] !== null && isset($slugMap[$parentMap[$cur]]) && $guard < 10) {
                $cur = $parentMap[$cur];
                $guard++;
            }
            $catToL1[$id] = $slugMap[$cur];
        }

        $rows = DB::table('feed_products')
            ->where('is_active', 1)
            ->where('in_stock', 1)
            ->where('cascade_hidden', 0)
            ->whereNotNull('category_id')
            ->whereNotNull('brand')
            ->where('brand', '>', '')
            ->selectRaw('category_id, brand, COUNT(*) as cnt')
            ->groupBy('category_id', 'brand')
            ->get();

        $counts = [];
        $canonicalNames = [];
        foreach ($rows as $r) {
            $l1 = $catToL1[(int) $r->category_id] ?? null;
            if ($l1 === null || !isset(self::TRACKS[$l1])) {
                continue;
            }
            $name = trim((string) $r->brand);
            if ($name === '' || mb_strlen($name) < 2) {
                continue;
            }
            $key = mb_strtolower($name);
            $counts[$l1][$key] = ($counts[$l1][$key] ?? 0) + (int) $r->cnt;
            $canonicalNames[$key] = $canonicalNames[$key] ?? $name;
        }

        $result = [];
        foreach ($counts as $l1 => $brandMap) {
            arsort($brandMap);
            $top = [];
            foreach (array_slice(array_keys($brandMap), 0, 50) as $bKey) {
                $top[] = $canonicalNames[$bKey];
            }
            $result[$l1] = $top;
        }

        return $result;
    }

    /**
     * @return array<string, string>
     */
    private function fetchSerperEvidence(string $apiKey, string $seasonLabel): array
    {
        $year = now()->format('Y');
        $evidence = [];

        foreach (self::TRACKS as $l1 => $cfg) {
            try {
                $response = Http::timeout(12)
                    ->withHeaders(['X-API-KEY' => $apiKey])
                    ->acceptJson()
                    ->post('https://google.serper.dev/search', [
                        'q' => sprintf($cfg['query'], $seasonLabel, $year),
                        'gl' => 'gr',
                        'hl' => 'en',
                        'num' => 6,
                    ]);

                if (!$response->successful()) {
                    Log::warning('HomeTrendSync: Serper failed', ['track' => $l1, 'status' => $response->status()]);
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

                foreach (array_slice((array) data_get($json, 'organic', []), 0, 6) as $hit) {
                    $title = trim((string) ($hit['title'] ?? ''));
                    $snippet = trim((string) ($hit['snippet'] ?? ''));
                    if ($title !== '' || $snippet !== '') {
                        $lines[] = '- ' . mb_substr(trim($title . ': ' . $snippet), 0, 240);
                    }
                }

                if ($lines !== []) {
                    $evidence[$l1] = implode("\n", $lines);
                }
            } catch (\Throwable $e) {
                Log::warning('HomeTrendSync: Serper exception', ['track' => $l1, 'error' => $e->getMessage()]);
            }
        }

        return $evidence;
    }

    /**
     * @return array<string, string>
     */
    private function fetchTavilyEvidence(string $apiKey, string $seasonLabel): array
    {
        $year = now()->format('Y');
        $evidence = [];

        foreach (self::TRACKS as $l1 => $cfg) {
            try {
                $response = Http::timeout(15)
                    ->withToken($apiKey)
                    ->acceptJson()
                    ->post('https://api.tavily.com/search', [
                        'query' => sprintf($cfg['query'], $seasonLabel, $year),
                        'search_depth' => 'basic',
                        'max_results' => 5,
                    ]);

                if (!$response->successful()) {
                    Log::warning('HomeTrendSync: Tavily failed', ['track' => $l1, 'status' => $response->status()]);
                    if (in_array($response->status(), [401, 403, 429], true)) {
                        break;
                    }
                    continue;
                }

                $lines = [];
                foreach (array_slice((array) data_get($response->json(), 'results', []), 0, 5) as $hit) {
                    $title = trim((string) ($hit['title'] ?? ''));
                    $content = trim((string) ($hit['content'] ?? ''));
                    if ($title !== '' || $content !== '') {
                        $lines[] = '- ' . mb_substr(trim($title . ': ' . $content), 0, 250);
                    }
                }

                if ($lines !== []) {
                    $evidence[$l1] = implode("\n", $lines);
                }
            } catch (\Throwable $e) {
                Log::warning('HomeTrendSync: Tavily exception', ['track' => $l1, 'error' => $e->getMessage()]);
            }
        }

        return $evidence;
    }

    /**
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
            foreach (array_merge([$primaryGroq], $fallbacks) as $m) {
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
     * @param array{label: string, count: int, query: string, guidance: string} $trackCfg
     * @param array<int, string> $availableBrands
     */
    private function buildCategoryPrompt(
        string $l1,
        array $trackCfg,
        array $availableBrands,
        string $dateLabel,
        string $seasonLabel,
        string $evidence
    ): string {
        $count = $trackCfg['count'];
        $paletteKeys = implode(', ', array_keys(ColorNormalizer::PALETTE));

        $brandsBlock = '';
        if ($availableBrands !== []) {
            $brandsBlock = "\nLIVE BRANDS AVAILABLE IN OUR CATALOG FOR THIS CATEGORY (prefer matching real trends across many of these brands, plus top global editorial trends with style alternatives):\n"
                . implode(', ', $availableBrands) . "\n";
        }

        $evidenceBlock = $evidence !== ''
            ? "\nLIVE WEB SEARCH & EDITORIAL EVIDENCE:\n{$evidence}\n"
            : '';

        return <<<PROMPT
You are a senior European fashion, beauty, lifestyle & retail trend editor (Vogue, GQ, Elle, Allure, retail demand) curating a multi-store shopping aggregator in Greece & Georgia.
Current date: {$dateLabel}. Current season: {$seasonLabel}.
Target department: {$l1} — {$trackCfg['label']}.

Task: Return the top {$count} GENUINELY TRENDING products/models/silhouettes right now in Europe for department "{$l1}".
Guidance: {$trackCfg['guidance']}
{$brandsBlock}{$evidenceBlock}
CRITICAL RULES FOR TWO-LAYER CATALOG MATCHING:
1. Do NOT fixate on 4-5 brands. Spread across AT LEAST 8-12 different brands (maximum 2 items per brand).
2. Include both hot retail hits from brands in our catalog AND major viral/editorial trends of the season.
3. Exact layer:
   - "brand": brand name.
   - "model": human-readable model/trend name.
   - "must_tokens": 1-2 short lowercase English keywords/model codes that appear in European product titles (e.g. ["spezial"], ["1906"], ["palermo"], ["sauvage"], ["trench"], ["baggy"]).
   - "any_tokens": 1-3 optional lowercase English keywords for extra precision.
   - "exclude_tokens": block irrelevant sub-items (e.g. ["kids","junior","infant"] for adult items, ["refill","deodorant","shower","sample"] for perfumes).
4. Style-Alternative layer (REQUIRED for every item — automatically matches stylish lookalikes across other brands if the exact brand/model is out of stock in our catalog):
   - "alt_tokens": 2-3 lowercase English silhouette/material/item keywords that describe this exact trend look (e.g. ["suede","sneakers"], ["wool","coat"], ["hobo","bag"], ["chelsea","boots"], ["wide","jeans"], ["parfum","vanilla"]).
   - "alt_color": optional single canonical trend color from [{$paletteKeys}], or null if color doesn't define the trend.
5. "category_l1" MUST be "{$l1}".
6. "rank" is integer 1..{$count} (1 = hottest right now).
7. Output ONLY a valid raw JSON array. No markdown fences, no commentary, no citations.

Example element:
{"brand":"Puma","model":"Speedcat Suede","must_tokens":["speedcat"],"any_tokens":["suede","og"],"exclude_tokens":["kids","junior","infant"],"alt_tokens":["suede","sneakers","low"],"alt_color":"burgundy","category_l1":"{$l1}","rank":1,"season_note":"Viral low-profile suede motorsport sneaker"}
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
                'temperature' => 0.25,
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

        $response = Http::timeout($grounded ? 85 : 60)
            ->acceptJson()
            ->post($url, $payload);

        if (!$response->successful()) {
            $body = $response->body();
            $retrySec = 0;
            $retryHdr = $response->header('Retry-After');
            if (is_string($retryHdr) && is_numeric(trim($retryHdr))) {
                $retrySec = (int) ceil((float) trim($retryHdr));
            } elseif (preg_match('/try again in\s+(\d+(?:\.\d+)?)\s*s/i', $body, $rm)) {
                $retrySec = (int) ceil((float) $rm[1]);
            }
            $tag = $retrySec > 0 ? "[retry_after={$retrySec}] " : '';
            throw new \RuntimeException($tag . 'HTTP ' . $response->status() . ': ' . mb_substr($body, 0, 220));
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
            'temperature' => 0.25,
            'max_completion_tokens' => 3072,
            'messages' => [
                [
                    'role' => 'system',
                    'content' => $browserSearch
                        ? 'Use browser_search to verify current seasonal editorial & retail trends in Europe, then return ONLY a raw valid JSON array matching the requested schema. No markdown, no citations, no extra text.'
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
            $body = $response->body();
            $retrySec = 0;
            $retryHdr = $response->header('Retry-After');
            if (is_string($retryHdr) && is_numeric(trim($retryHdr))) {
                $retrySec = (int) ceil((float) trim($retryHdr));
            } elseif (preg_match('/try again in\s+(\d+(?:\.\d+)?)\s*s/i', $body, $rm)) {
                $retrySec = (int) ceil((float) $rm[1]);
            }
            $tag = $retrySec > 0 ? "[retry_after={$retrySec}] " : '';
            throw new \RuntimeException($tag . 'HTTP ' . $response->status() . ': ' . mb_substr($body, 0, 220));
        }

        $content = data_get($response->json(), 'choices.0.message.content');

        return is_string($content) ? $content : null;
    }

    /**
     * @param array<int, string> $catalogBrands
     * @return array<int, array<string, mixed>>
     */
    private function parseAndValidateRules(string $raw, string $defaultL1, array $catalogBrands): array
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
        foreach ($catalogBrands as $b) {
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
            $altTokens = $this->normalizeTokens($item['alt_tokens'] ?? []);

            $altColorRaw = is_string($item['alt_color'] ?? null) ? trim($item['alt_color']) : '';
            $altColor = $altColorRaw !== '' ? ColorNormalizer::normalize($altColorRaw) : null;

            $catRaw = mb_strtolower(trim((string) ($item['category_l1'] ?? $defaultL1)));
            $categoryL1 = in_array($catRaw, self::ALLOWED_L1, true) ? $catRaw : $defaultL1;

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
                'alt_tokens' => array_slice($altTokens, 0, 4),
                'alt_color' => $altColor,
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