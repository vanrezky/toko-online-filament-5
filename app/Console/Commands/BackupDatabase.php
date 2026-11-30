<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class BackupDatabase extends Command
{
    protected $signature = 'backup:database';

    protected $description = 'Back up the database to R2 using the current Jakarta date';

    public function handle(): int
    {
        return $this->call('backup:run', [
            '--only-db' => true,
            '--disable-notifications' => true,
            '--filename' => now('Asia/Jakarta')->toDateString().'.zip',
        ]);
    }
}
