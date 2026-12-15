<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RedactAuditCredentials extends Command
{
    protected $signature = 'audit:redact-credentials {--apply : Remove credentials from matching user audit events}';

    protected $description = 'Count legacy user audit events containing credentials (read-only by default)';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $matched = $updated = $skipped = 0;
        $events = DB::table('audit_logs')
            ->where('auditable_type', User::class)
            ->whereNotNull('details');

        foreach ((clone $events)->select('id', 'details')->lazyById(250) as $event) {
            $details = json_decode($event->details);
            if (! is_object($details)) {
                $skipped++;

                continue;
            }

            if (! property_exists($details, 'password') && ! property_exists($details, 'remember_token')) {
                continue;
            }

            $matched++;
            if ($apply) {
                // Remove only the two top-level fields, keeping other JSON values and timestamps intact.
                $updated += (clone $events)->where('id', $event->id)
                    ->update(['details' => DB::raw("JSON_REMOVE(details, '$.password', '$.remember_token')")]);
            }
        }

        $mode = $apply ? 'Apply' : 'Preview';
        $this->info("{$mode}: matched={$matched} updated={$updated} skipped={$skipped}");

        return self::SUCCESS;
    }
}
