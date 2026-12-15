<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RedactAuditCredentials extends Command
{
    protected $signature = 'audit:redact-credentials
        {--apply : Remove credentials from matching user audit events}
        {--expect= : Only apply if exactly this many events match}';

    protected $description = 'Count legacy user audit events containing credentials (read-only by default)';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $expected = $this->option('expect');
        if ($this->input->hasParameterOption('--expect') && (! $apply || ! ctype_digit((string) $expected))) {
            $this->error('Use --expect with --apply and a non-negative integer.');

            return self::INVALID;
        }

        if (! $apply) {
            return $this->redact(false, null);
        }

        return DB::transaction(fn (): int => $this->redact(true, $expected === null ? null : (int) $expected));
    }

    private function redact(bool $apply, ?int $expected): int
    {
        $matched = $updated = $skipped = 0;
        $matches = [];
        $events = DB::table('audit_logs')
            ->where('auditable_type', User::class)
            ->whereNotNull('details');

        $rows = (clone $events)->select('id', 'details');
        if ($apply) {
            $rows->lockForUpdate();
        }

        foreach ($rows->lazyById(250) as $event) {
            $details = json_decode($event->details);
            if (! is_object($details)) {
                $skipped++;

                continue;
            }

            if (property_exists($details, 'password') || property_exists($details, 'remember_token')) {
                $matched++;
                if ($apply) {
                    $matches[] = $event->id;
                }
            }
        }

        if ($expected !== null && $matched !== $expected) {
            $this->error("Aborted: expected={$expected} matched={$matched} updated=0 skipped={$skipped}");

            return self::FAILURE;
        }

        if ($apply) {
            // Keep every other JSON value, the event itself and its original timestamps.
            foreach (array_chunk($matches, 250) as $ids) {
                $updated += (clone $events)->whereIn('id', $ids)
                    ->update(['details' => DB::raw("JSON_REMOVE(details, '$.password', '$.remember_token')")]);
            }
        }

        $mode = $apply ? 'Apply' : 'Preview';
        $this->info("{$mode}: matched={$matched} updated={$updated} skipped={$skipped}");

        return self::SUCCESS;
    }
}
