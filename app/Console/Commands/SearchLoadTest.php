<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class SearchLoadTest extends Command
{
    protected $signature = 'search:load-test {users=3 : Number of repetitions}
        {--concurrency=2 : Maximum requests in flight (1-8)}
        {--storefront : Include homepage, brand and category pages}';

    protected $description = 'Measure catalog HTTP latency on APP_URL with bounded concurrency';

    public function handle(): int
    {
        $runs = filter_var($this->argument('users'), FILTER_VALIDATE_INT);
        $limit = filter_var($this->option('concurrency'), FILTER_VALIDATE_INT);
        if ($runs < 1 || $runs > 1000 || $limit < 1 || $limit > 8) {
            $this->error('Expected 1-1000 repetitions and concurrency 1-8.');

            return self::INVALID;
        }

        $base = rtrim((string) config('app.url'), '/');
        $paths = $this->option('storefront')
            ? ['/ka', '/ka/brand/adidas', '/ka/category/sales-offers', '/ka/product-search?q=nike']
            : ['/api/autocomplete?q=ad', '/product-search?q=adidas', '/api/autocomplete?q=ip'];
        $this->line('Host='.parse_url($base, PHP_URL_HOST)." Runs={$runs} Concurrency={$limit}");
        $timings = array_fill_keys($paths, []);
        $failures = array_fill_keys($paths, 0);
        $errors = [];
        $start = hrtime(true);
        for ($offset = 0; $offset < $runs; $offset += $limit) {
            $batch = min($limit, $runs - $offset);
            $responses = Http::pool(static function (Pool $pool) use ($base, $paths, $batch): void {
                for ($i = 0; $i < $batch; $i++) {
                    foreach ($paths as $path) {
                        $pool->as($i.'|'.$path)->connectTimeout(3)->timeout(12)->withoutRedirecting()
                            ->withUserAgent('ExeretoPerformanceBot/1.0')->get($base.$path);
                    }
                }
            }, $limit);
            foreach ($responses as $key => $response) {
                [, $path] = explode('|', $key, 2);
                if (! $response instanceof Response || ! $response->ok()) {
                    $failures[$path]++;
                    $error = $response instanceof Response ? 'HTTP '.$response->status() : 'connection';
                    $errors[$path][$error] = ($errors[$path][$error] ?? 0) + 1;

                    continue;
                }
                $seconds = $response->handlerStats()['total_time'] ?? null;
                if ($seconds !== null) {
                    $timings[$path][] = (int) round($seconds * 1000);
                }
            }
        }

        foreach ($timings as $path => $times) {
            sort($times);
            $count = count($times);
            $this->line(sprintf('%s OK=%d Failed=%d p50=%s p95=%s max=%s (ms)', $path, $runs - $failures[$path], $failures[$path],
                $times[(int) ceil($count * 0.5) - 1] ?? '-', $times[(int) ceil($count * 0.95) - 1] ?? '-', $times[$count - 1] ?? '-'));
            if (isset($errors[$path])) {
                $this->warn('Errors='.json_encode($errors[$path]));
            }
        }
        $this->info(sprintf('Total=%d Failed=%d Duration=%.2fs', $runs * count($paths), array_sum($failures), (hrtime(true) - $start) / 1e9));

        return array_sum($failures) === 0 ? self::SUCCESS : self::FAILURE;
    }
}
