<?php

namespace App\Console\Commands;

use App\Services\Feeds\GeminiPilotClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;

#[Signature('translations:compare-prompts {--run-free : Request only missing answers under the shared quota}')]
#[Description('Compare two single-description RU to KA prompts with the saved SALOMON batch result')]
class ComparePivotPrompts extends Command
{
    private const DESCRIPTION = 'Мужские белые кроссовки';

    private const PROMPTS = [
        'simple' => 'Переведи с русского на грузинский.',
        'catalog' => 'Ты профессиональный переводчик интернет-магазина. Переведи с русского на естественный грузинский язык для названия товара. Без пояснений.',
    ];

    public function handle(GeminiPilotClient $client): int
    {
        $disk = Storage::disk('local');
        $saved = json_decode($disk->get('translations/pivot/hionidis.json') ?? '', true);
        $reference = collect($saved['rows'] ?? [])->firstWhere('ru', self::DESCRIPTION.' SALOMON ACS PRO Sportstyle');
        $run = $this->option('run-free');
        $lock = Cache::lock('translations:pilot:ka-v2', 600);
        if ($run && ! $lock->get()) {
            $this->error('Another translation pilot is running.');

            return self::FAILURE;
        }
        try {
            $this->info('Model='.GeminiPilotClient::MODEL.' RU='.self::DESCRIPTION);
            $requests = 0;
            foreach (self::PROMPTS as $variant => $prompt) {
                $hash = hash('sha256', serialize([GeminiPilotClient::MODEL, self::DESCRIPTION, $prompt]));
                $path = "translations/pivot/prompts/{$hash}.json";
                $answer = json_decode($disk->get($path) ?? '', true);
                if (! is_string($answer) || trim($answer) === '') {
                    if (! $run) {
                        $this->line("{$variant}=pending");

                        continue;
                    }
                    $key = trim((string) config('services.gemini.api_key'));
                    if ($key === '') {
                        throw new RuntimeException('GEMINI_API_KEY is missing.');
                    }
                    $rows = $client->generate([['id' => 1, 'ru' => self::DESCRIPTION]], $prompt,
                        'Return id and ka.', ['ka' => ['type' => 'string']], $key, 1);
                    $requests++;
                    $answer = $rows[1]['ka'] ?? null;
                    if (! is_string($answer) || trim($answer) === '') {
                        throw new RuntimeException("Invalid {$variant} answer.");
                    }
                    if (! $disk->put($path, json_encode($answer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))) {
                        throw new RuntimeException("Cannot save {$variant} answer.");
                    }
                }
                $this->output->writeln($variant.'='.$answer, OutputInterface::OUTPUT_RAW);
            }
            $this->output->writeln('saved_batch='.($reference['after'] ?? 'unavailable'), OutputInterface::OUTPUT_RAW);
            $this->info("Requests={$requests} Published=0 Queued=0");

            return self::SUCCESS;
        } catch (RuntimeException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        } finally {
            if ($run) {
                $lock->release();
            }
        }
    }
}
