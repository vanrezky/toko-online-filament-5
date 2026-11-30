<?php

return [
    'enabled' => env('BACKUP_ENABLED', false),

    'backup' => [
        'name' => env('APP_NAME', 'laravel-backup'),
        'source' => [
            'files' => [
                'include' => [],
                'exclude' => [],
                'relative_path' => null,
            ],
            'databases' => [env('DB_CONNECTION', 'mysql')],
        ],
        'database_dump_filename_base' => 'database',
        'database_dump_file_extension' => '',
        'destination' => [
            'filename_prefix' => '',
            'disks' => ['r2_backup'],
        ],
        'password' => null,
        'encryption' => 'default',
        'tries' => 1,
        'retry_delay' => 0,
    ],
];
