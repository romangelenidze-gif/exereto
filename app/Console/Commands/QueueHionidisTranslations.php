<?php

namespace App\Console\Commands;

use App\Services\Feeds\CatalogTitleReviewQueue;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\OutputInterface;

#[Signature('translations:hionidis {--apply-terms : Run the KA/RU post-sync glossary pass without calling Gemini}')]
#[Description('Inspect the Hionidis review queue, read-only by default')]
class QueueHionidisTranslations extends Command
{
    public function handle(CatalogTitleReviewQueue $queue): int
    {
        $published = $this->option('apply-terms') ? $queue->afterSync(['hionidis']) : 0;
        $pending = DB::table('catalog_title_memories as m')
            ->where('m.feed', 'hionidis')->whereIn('m.locale', ['ka', 'ru'])
            ->whereNotNull('m.current_key')->where('m.status', 'review');

        $this->info("Published={$published} pending=".$pending->count());
        $sample = $pending->join('feed_products as p', function (JoinClause $join): void {
            $join->on('p.feed', '=', 'm.feed')->on('p.sku', '=', 'm.sku');
        })->orderBy('m.id')->limit(3)->get(['m.source', 'm.title', 'm.reasons', 'm.locale', 'p.name']);

        foreach ($sample as $row) {
            $this->line(json_encode([
                'current' => $row->source === $row->name,
                'locale' => $row->locale,
                'source' => mb_substr($row->source, 0, 120),
                'title' => mb_substr($row->title, 0, 120),
                'reasons' => json_decode($row->reasons, true, flags: JSON_THROW_ON_ERROR),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), null, OutputInterface::OUTPUT_RAW);
        }

        return self::SUCCESS;
    }
}
