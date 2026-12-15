<?php

namespace App\Services\Feeds;

use Generator;
use RuntimeException;

final class FeedCsvReader
{
    private const AWIN = ['aw_deep_link', 'product_name', 'merchant_product_id', 'search_price'];

    private const LINKWISE = ['tracking_url', 'product_name', 'price'];

    /** @return Generator<int, array<string, string|null>> */
    public function rows(string $path, string $network): Generator
    {
        $gzip = file_get_contents($path, false, null, 0, 2) === "\x1f\x8b";
        if ($gzip) {
            $this->verifyGzip($path);
        }

        $stream = @fopen($gzip ? 'compress.zlib://'.$path : $path, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Не удалось открыть файл фида.');
        }

        try {
            [$delimiter, $header] = $this->header($stream, $network);
            $columns = count($header);

            while (($row = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
                if ($row === [null]) {
                    continue;
                }

                if (count($row) !== $columns) {
                    $row = array_pad(array_slice($row, 0, $columns), $columns, '');
                }

                yield array_combine($header, $row);
            }

            if (! feof($stream)) {
                throw new RuntimeException('Чтение фида прервано.');
            }
        } finally {
            fclose($stream);
        }
    }

    /** @param  resource  $stream */
    private function header($stream, string $network): array
    {
        $required = $network === 'linkwise' ? self::LINKWISE : self::AWIN;
        $missing = $required;
        $offset = fread($stream, 3) === "\xEF\xBB\xBF" ? 3 : 0;
        foreach ([',', ';', "\t", '|'] as $delimiter) {
            if (fseek($stream, $offset) !== 0) {
                throw new RuntimeException('Не удалось прочитать заголовок фида.');
            }
            $header = fgetcsv($stream, 0, $delimiter, '"', '');
            if ($header === false) {
                break;
            }
            $header = array_map('trim', $header);
            if (count($header) < 5) {
                continue;
            }

            $absent = array_diff($required, $header);
            if ($absent === []) {
                return [$delimiter, $header];
            }
            if (count($absent) < count($missing)) {
                $missing = $absent;
            }
        }

        throw new RuntimeException('Некорректный заголовок фида. Проверьте разделитель и колонки: '.implode(', ', $missing));
    }

    // The gzip stream wrapper can report EOF on a truncated download. Validate
    // every member in bounded chunks before any database batches are written.
    private function verifyGzip(string $path): void
    {
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Не удалось открыть архив фида.');
        }

        try {
            $decoder = null;
            while (! feof($stream)) {
                $chunk = fread($stream, 8192);
                if ($chunk === false || ($chunk === '' && ! feof($stream))) {
                    throw new RuntimeException('Ошибка чтения архива фида.');
                }

                while ($chunk !== '') {
                    $decoder ??= inflate_init(ZLIB_ENCODING_GZIP);
                    $before = inflate_get_read_len($decoder);
                    if (@inflate_add($decoder, $chunk, ZLIB_NO_FLUSH) === false) {
                        throw new RuntimeException('Повреждён GZIP-фид.');
                    }
                    if (inflate_get_status($decoder) !== ZLIB_STREAM_END) {
                        break;
                    }

                    $chunk = substr($chunk, inflate_get_read_len($decoder) - $before);
                    $decoder = null;
                }
            }

            if ($decoder !== null) {
                throw new RuntimeException('Неполный GZIP-фид.');
            }
        } finally {
            fclose($stream);
        }
    }
}
