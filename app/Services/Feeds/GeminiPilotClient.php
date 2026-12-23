<?php

namespace App\Services\Feeds;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GeminiPilotClient
{
    public const MODEL = 'gemini-3.1-flash-lite';

    public const GEMMA = 'gemma-4-31b-it';

    public function __construct(private readonly TranslationPilotQuota $quota) {}

    /**
     * @param  list<array{id:int, ...}>  $items
     * @param  array<string, array<string, mixed>>  $fields
     * @return array<int, array<string, mixed>>
     */
    public function generate(array $items, string $prompt, string $instruction, array $fields, #[\SensitiveParameter] string $key, int $attempt, bool $gemma = false): array
    {
        $payload = [];
        foreach ($items as $index => $item) {
            $item['id'] = $index + 1;
            $payload[] = $item;
        }
        $count = count($items);
        if ($count === 0 || count(array_unique(array_column($items, 'id'))) !== $count) {
            throw new RuntimeException('Expected a non-empty batch of unique product IDs.');
        }
        $model = $gemma ? self::GEMMA : self::MODEL;
        $body = [
            'systemInstruction' => ['parts' => [['text' => $prompt]]],
            'contents' => [['role' => 'user', 'parts' => [
                ['text' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
                ['text' => $instruction],
            ]]],
            'generationConfig' => [
                'temperature' => 0, 'responseMimeType' => 'application/json', 'maxOutputTokens' => 8192,
                'responseJsonSchema' => [
                    'type' => 'array', 'minItems' => $count, 'maxItems' => $count,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'integer', 'minimum' => 1, 'maximum' => $count],
                            ...$fields,
                        ],
                        'required' => ['id', ...array_keys($fields)],
                        'additionalProperties' => false,
                    ],
                ],
            ],
        ];
        if ($gemma) {
            $body['contents'][0]['parts'][1]['text'] .= ' Output ONLY a JSON array, no Markdown. Use this schema: '
                .json_encode($body['generationConfig']['responseJsonSchema'], JSON_THROW_ON_ERROR);
            array_unshift($body['contents'][0]['parts'], ['text' => $prompt."\n"]);
            unset($body['systemInstruction'], $body['generationConfig']['responseMimeType'], $body['generationConfig']['responseJsonSchema']);
        }
        $this->quota->reserve($gemma ? 15 : TranslationPilotQuota::INTERVAL_SECONDS);
        try {
            $response = Http::withHeaders(['x-goog-api-key' => $key])->connectTimeout(5)->timeout($gemma ? 180 : 60)
                ->post('https://generativelanguage.googleapis.com/v1beta/models/'.$model.':generateContent', $body);
        } catch (ConnectionException) {
            $this->quota->block(null, $attempt);
        }

        if (in_array($response->status(), [429, 502, 503, 504], true)) {
            $this->quota->block($response, $attempt);
        }
        if (! $response->successful()) {
            throw new RuntimeException($model.' HTTP '.$response->status().'. Stopped without fallback.');
        }

        $text = '';
        foreach ((array) $response->json('candidates.0.content.parts') as $part) {
            if (! ($part['thought'] ?? false) && is_string($part['text'] ?? null)) {
                $text .= $part['text'];
            }
        }
        if ($gemma && preg_match('/^\s*```(?:json)?\s*(\[.*\])\s*```\s*$/is', $text, $match)) {
            $text = $match[1];
        }
        $rows = json_decode($text, true);
        if ($response->json('candidates.0.finishReason') !== 'STOP' || ! is_array($rows) || ! array_is_list($rows)) {
            throw new RuntimeException('Incomplete Gemini response or invalid JSON array.');
        }
        if (count($rows) !== $count) {
            throw new RuntimeException('Gemini returned '.count($rows)." rows, expected {$count}.");
        }

        $results = [];
        foreach ($rows as $index => $row) {
            $slot = $row['id'] ?? null;
            if (! is_int($slot) || $slot < 1 || $slot > $count) {
                throw new RuntimeException('Invalid Gemini ID at row '.($index + 1).'.');
            }
            $input = $items[$slot - 1];
            $id = $input['id'];
            if (isset($results[$id])) {
                throw new RuntimeException("Duplicate Gemini ID {$slot}.");
            }
            $results[$id] = $row;
        }

        return $results;
    }
}
