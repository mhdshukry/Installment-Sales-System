<?php

return [
    'disk' => env('BACKUP_DISK', 'local'),
    'directory' => env('BACKUP_DIRECTORY', 'backups'),
    'retention_days' => (int) env('BACKUP_RETENTION_DAYS', 30),
    'mysql_dump_binary' => env('MYSQLDUMP_BINARY', 'mysqldump'),
];
