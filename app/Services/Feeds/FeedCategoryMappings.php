<?php

namespace App\Services\Feeds;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class FeedCategoryMappings
{
    public static function hash(string $feed, string $path): string
    {
        return md5($feed.'|'.mb_strtolower(trim($path)));
    }

    /** @return array<string, object> */
    public function existing(?string $feed): array
    {
        $rows = DB::table('feed_category_mappings')
            ->when($feed !== null, fn ($query) => $query->where('feed', $feed))
            ->orderBy('is_verified')
            ->orderBy('id')
            ->get();

        $mappings = [];
        foreach ($rows as $row) {
            // Старые записи могут использовать другой алгоритм path_hash.
            $mappings[self::hash($row->feed, $row->raw_category_path)] = $row;
        }

        return $mappings;
    }

    /** @param array<string, int> $slugToId */
    public function importVerified(string $path, array $slugToId, ?string $feedFilter): int
    {
        $file = is_file($path) ? $path : base_path($path);
        if (! is_file($file) || ! is_readable($file)) {
            throw new InvalidArgumentException("Файл маппингов недоступен: {$path}");
        }

        $items = json_decode((string) file_get_contents($file), true);
        if (! is_array($items) || ! array_is_list($items) || $items === []) {
            throw new InvalidArgumentException('Ожидается непустой JSON-массив маппингов.');
        }

        $pending = [];
        foreach ($items as $index => $item) {
            $line = $index + 1;
            if (! is_array($item) || ! is_string($item['feed'] ?? null) || trim($item['feed']) === '') {
                throw new InvalidArgumentException("Маппинг №{$line}: не указан фид.");
            }
            $feed = strtolower(trim($item['feed']));
            if ($feedFilter !== null && $feed !== $feedFilter) {
                continue;
            }

            $raw = $item['path'] ?? $item['raw_category_path'] ?? null;
            $rawPath = is_string($raw) ? trim($raw) : '';
            $slug = is_string($item['slug'] ?? null) ? trim($item['slug']) : '';
            if (mb_strlen($feed) > 32 || $rawPath === '' || mb_strlen($rawPath) > 500 || ! isset($slugToId[$slug])) {
                throw new InvalidArgumentException("Маппинг №{$line}: некорректный путь или неизвестная категория.");
            }
            $hash = self::hash($feed, $rawPath);
            if (isset($pending[$hash]) && $pending[$hash]['category_id'] !== $slugToId[$slug]) {
                throw new InvalidArgumentException("Маппинг №{$line}: для одного пути указаны разные категории.");
            }
            $pending[$hash] = [
                'feed' => $feed,
                'path_hash' => $hash,
                'raw_category_path' => $rawPath,
                'category_id' => $slugToId[$slug],
                'is_verified' => true,
            ];
        }

        if ($pending === []) {
            throw new InvalidArgumentException('В файле нет маппингов для выбранного фида.');
        }

        return DB::transaction(function () use ($pending, $feedFilter): int {
            $existing = $this->existing($feedFilter);
            $now = now();
            $rows = [];
            foreach ($pending as $hash => $row) {
                $row['path_hash'] = $existing[$hash]->path_hash ?? $hash;
                $rows[] = $row + ['created_at' => $now, 'updated_at' => $now];
            }
            foreach (array_chunk($rows, 100) as $batch) {
                DB::table('feed_category_mappings')->upsert($batch, ['feed', 'path_hash'], ['category_id', 'is_verified', 'updated_at']);
            }

            return count($rows);
        });
    }
}
