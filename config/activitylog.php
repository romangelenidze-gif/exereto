<?php

return [
    // Historical migrations still use these settings when creating or rolling back activity_log.
    'table_name' => env('ACTIVITY_LOGGER_TABLE_NAME', 'activity_log'),
    'database_connection' => env('ACTIVITY_LOGGER_DB_CONNECTION'),
];
