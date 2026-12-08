<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class PruneImageCacheCommand extends Command
{
    protected $signature = 'img-cache:prune {--days=30 : Удалять файлы старше N дней} {--max-mb=4096 : Максимальный размер кэша в МБ}';

    protected $description = 'Очищает устаревшие WebP-файлы кэша Image Proxy и контролирует лимит диска';

    public function handle(): int
    {
        $root = public_path('img-cache');
        if (!is_dir($root)) {
            $this->info('Директория public/img-cache ещё не создана.');
            return self::SUCCESS;
        }

        $cutoff = time() - (max(1, (int) $this->option('days')) * 86400);
        $maxBytes = max(128, (int) $this->option('max-mb')) * 1048576;

        $files = [];
        $totalBytes = 0;
        $deletedOld = 0;

        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($it as $file) {
            /** @var \SplFileInfo $file */
            if (!$file->isFile()) {
                continue;
            }
            $path = $file->getPathname();
            $mtime = $file->getMTime();
            $size = $file->getSize();

            if ($mtime < $cutoff || str_contains($file->getFilename(), '.tmp.')) {
                if (@unlink($path)) {
                    $deletedOld++;
                }
                continue;
            }

            $totalBytes += $size;
            $files[] = ['path' => $path, 'time' => $mtime, 'size' => $size];
        }

        $deletedCap = 0;
        if ($totalBytes > $maxBytes) {
            usort($files, static fn (array $a, array $b): int => $a['time'] <=> $b['time']);
            foreach ($files as $entry) {
                if ($totalBytes <= $maxBytes) {
                    break;
                }
                if (@unlink($entry['path'])) {
                    $totalBytes -= $entry['size'];
                    $deletedCap++;
                }
            }
        }

        $mbLeft = round($totalBytes / 1048576, 1);
        $this->info("Image cache pruned: expired={$deletedOld}, cap={$deletedCap}, remaining={$mbLeft} MB.");

        return self::SUCCESS;
    }
}