<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LegacyActivityLogMigrationTest extends TestCase
{
    public function test_activity_log_migrations_support_custom_connection_table_and_rollback(): void
    {
        require_once database_path('migrations/2026_10_07_091957_create_activity_log_table.php');
        require_once database_path('migrations/2026_10_07_091958_add_event_column_to_activity_log_table.php');
        require_once database_path('migrations/2026_10_07_091959_add_batch_uuid_column_to_activity_log_table.php');

        config([
            'database.connections.archive' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'activitylog.database_connection' => 'archive',
            'activitylog.table_name' => 'archived_events',
        ]);

        $schema = Schema::connection('archive');
        $migrations = [new \CreateActivityLogTable, new \AddEventColumnToActivityLogTable, new \AddBatchUuidColumnToActivityLogTable];

        foreach ($migrations as $migration) {
            $migration->up();
        }

        $this->assertTrue($schema->hasColumns('archived_events', ['id', 'event', 'batch_uuid']));
        $this->assertFalse($schema->hasTable('activity_log'));

        foreach (array_reverse($migrations) as $migration) {
            $migration->down();
        }

        $this->assertFalse($schema->hasTable('archived_events'));
    }
}
