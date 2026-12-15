<?php

namespace App\Services\Feeds;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class FeedSource
{
    /** Keep downloaded files alive only while the importer is consuming them. */
    public function withFile(string $source, callable $consume): array
    {
        if (! preg_match('#^https?://#i', $source)) {
            if (! is_file($source)) {
                throw new RuntimeException("Файл не найден: {$source}");
            }

            return $consume($source);
        }

        $path = tempnam(sys_get_temp_dir(), 'feed_');
        if ($path === false) {
            throw new RuntimeException('Не удалось создать временный файл фида.');
        }

        try {
            $this->download($source, $path);

            return $consume($path);
        } finally {
            @unlink($path);
        }
    }

    private function download(string $url, string $path): void
    {
        try {
            $response = Http::timeout(300)
                ->withHeaders(['Accept-Encoding' => 'gzip'])
                ->withOptions(['decode_content' => false])
                ->sink($path)
                ->get($url);
        } catch (ConnectionException) {
            throw new RuntimeException('Не удалось скачать фид: нет соединения с сервером.');
        }

        // A 206 response can be a valid CSV prefix but is unsafe for a full import.
        if (! $response->ok()) {
            throw new RuntimeException('Не удалось скачать фид: HTTP '.$response->status());
        }
    }
}
