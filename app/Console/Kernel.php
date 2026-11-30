<?php

namespace App\Console;

use App\Console\Commands\BackupDatabase;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\Log;

class Kernel extends ConsoleKernel
{
    protected function schedule(Schedule $schedule): void
    {
        // Check expired unpaid orders every minute.
        $schedule->command('orders:check-expiry')
            ->everyMinute()
            ->onOneServer();

        // Mark overdue installment payments daily at 00:01
        $schedule->command('installments:mark-overdue')
            ->dailyAt('00:01')
            ->onOneServer();

        $schedule->command('health:queue-check-heartbeat')
            ->everyMinute()
            ->onOneServer()
            ->withoutOverlapping();

        $schedule->command('health:check --no-notification')
            ->everyFiveMinutes()
            ->onOneServer()
            ->withoutOverlapping();

        $schedule->command('activitylog:clean --force')
            ->dailyAt('02:15')
            ->onOneServer()
            ->withoutOverlapping()
            ->when(fn (): bool => (bool) config('activitylog.pruning_enabled'));

        $schedule->command('integration-logs:prune')
            ->dailyAt('02:30')
            ->onOneServer()
            ->withoutOverlapping();

        $schedule->command(BackupDatabase::class)
            ->dailyAt('03:00')
            ->timezone('Asia/Jakarta')
            ->environments(['production'])
            ->when(fn (): bool => (bool) config('backup.enabled'))
            ->withoutOverlapping()
            ->runInBackground()
            ->onFailure(fn () => Log::channel('daily')
                ->error('Scheduled database backup to r2_backup failed.'));
    }

    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
