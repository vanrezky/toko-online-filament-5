<?php

namespace Tests\Feature\Platform;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToWriteFile;
use Mockery;
use PDO;
use Spatie\Backup\Exceptions\BackupFailed;
use Tests\TestCase;
use ZipArchive;

class DatabaseBackupTest extends TestCase
{
    public function test_backup_is_due_at_three_in_jakarta_when_enabled_in_production(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn (Event $event): bool => str_contains($event->command ?? '', 'backup:run'));

        $this->assertInstanceOf(Event::class, $event);
        $this->assertStringContainsString('--only-db', $event->command);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->runInBackground);

        $this->travelTo(now('UTC')->setDate(2026, 11, 29)->setTime(20, 0));
        $this->assertFalse($event->isDue($this->app));

        $this->app->instance('env', 'production');
        $this->assertTrue($event->isDue($this->app));
        config(['backup.enabled' => false]);
        $this->assertFalse($event->filtersPass($this->app));
        config(['backup.enabled' => true]);
        $this->assertTrue($event->filtersPass($this->app));

        $this->travel(1)->minute();
        $this->assertFalse($event->isDue($this->app));

        Log::shouldReceive('channel')->once()->with('daily')->andReturnSelf();
        Log::shouldReceive('error')->once()->with('Scheduled database backup to r2_backup failed.');
        $event->finish($this->app, 1);
    }

    public function test_backup_writes_only_the_database_dump_to_the_backup_disk(): void
    {
        $disk = Storage::fake('r2_backup');
        $database = $this->createDummyDatabase();

        try {
            $this->artisan('backup:run', ['--disable-notifications' => true])->assertSuccessful();

            $archives = $disk->allFiles();
            $this->assertCount(1, $archives);
            $archive = new ZipArchive;
            $this->assertTrue($archive->open($disk->path($archives[0])));

            try {
                $this->assertSame(1, $archive->numFiles);
                $this->assertStringEndsWith('.sql', $archive->getNameIndex(0));
                $this->assertStringContainsString('backup-marker', $archive->getFromIndex(0));
            } finally {
                $archive->close();
            }
        } finally {
            unlink($database);
        }
    }

    public function test_backup_fails_and_reports_when_the_destination_rejects_writes(): void
    {
        Exceptions::fake();
        $disk = Storage::fake('r2_backup');
        $driver = Mockery::mock($disk->getDriver());
        $driver->shouldReceive('writeStream')->once()->andThrow(UnableToWriteFile::atLocation('backup.zip', 'Access denied'));
        Storage::set('r2_backup', new FilesystemAdapter($driver, $disk->getAdapter()));
        $database = $this->createDummyDatabase();

        try {
            $this->artisan('backup:run', ['--only-db' => true, '--disable-notifications' => true])
                ->assertFailed();
            Exceptions::assertReported(BackupFailed::class);
            $this->assertSame([], $disk->allFiles());
        } finally {
            unlink($database);
        }
    }

    private function createDummyDatabase(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'backup-test-');
        $connection = new PDO('sqlite:'.$path);
        $connection->exec("CREATE TABLE backup_probe (value TEXT); INSERT INTO backup_probe VALUES ('backup-marker')");

        config([
            'database.connections.backup_test' => ['driver' => 'sqlite', 'database' => $path],
            'backup.backup.source.databases' => ['backup_test'],
        ]);

        return $path;
    }
}
