<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\OperatorAlert;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schedule;
use Tests\TestCase;

/**
 * Incidents, intelligence records and SLA observations are the ecosystem's only operational memory, so the production SQLite file is copied
 * nightly by the scheduler. The copy uses SQLite's online backup API
 * (consistent even with writers active) and keeps the newest N files.
 */
class BackupSqliteDatabaseTest extends TestCase
{
    public function test_it_copies_a_file_database_and_prunes_old_copies(): void
    {
        $dir = sys_get_temp_dir().'/memory-backup-'.uniqid();
        mkdir($dir);
        $backups = $dir.'/backups';
        mkdir($backups);
        $db = $dir.'/database.sqlite';

        $source = new \SQLite3($db);
        $source->exec('create table t (id integer primary key, name text)');
        $source->exec("insert into t (name) values ('kept')");
        $source->close();

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', $db);
        $this->app->useStoragePath($dir);

        foreach (['2020-01-01', '2020-01-02', '2020-01-03'] as $day) {
            touch($backups."/memory-{$day}.sqlite");
        }

        $this->artisan('memory:backup-database', ['--keep' => 2])
            ->expectsOutputToContain('Backup written to')
            ->assertSuccessful();

        $written = array_values(glob($backups.'/memory-'.now()->format('Y-m-d').'-*.sqlite') ?: []);
        $this->assertCount(1, $written, 'each run writes its own timestamped copy, so a second deploy the same day cannot overwrite the first');
        $today = $written[0];

        $copy = new \SQLite3($today, SQLITE3_OPEN_READONLY);
        $this->assertSame('kept', $copy->querySingle('select name from t'));
        $copy->close();

        $remaining = array_map('basename', glob($backups.'/memory-*.sqlite') ?: []);
        sort($remaining);
        $this->assertSame(['memory-2020-01-03.sqlite', basename($today)], $remaining);
    }

    public function test_a_failed_backup_alerts_the_operators_and_still_fails(): void
    {
        Notification::fake();
        $dir = sys_get_temp_dir().'/memory-backup-'.uniqid();
        mkdir($dir);
        touch($dir.'/backups'); // a file where the backup folder should be: the copy cannot be written
        $db = $dir.'/database.sqlite';
        touch($db);

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', $db);
        DB::purge('sqlite');
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $operator = User::factory()->create();
        $this->app->useStoragePath($dir);

        $this->artisan('memory:backup-database')->assertFailed();

        Notification::assertSentTo($operator, OperatorAlert::class, fn ($n) => $n->kind === 'backup-failed');
    }

    public function test_a_failing_alert_never_hides_the_backup_result(): void
    {
        $dir = sys_get_temp_dir().'/memory-backup-'.uniqid();
        mkdir($dir);
        touch($dir.'/backups');
        $db = $dir.'/database.sqlite';
        touch($db); // no users table at all: the alert cannot even find its recipients

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', $db);
        DB::purge('sqlite');
        $this->app->useStoragePath($dir);

        $this->artisan('memory:backup-database')->assertFailed();
    }

    public function test_it_does_nothing_for_an_in_memory_database(): void
    {
        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');

        $this->artisan('memory:backup-database')
            ->expectsOutputToContain('nothing to back up')
            ->assertSuccessful();
    }

    public function test_it_is_scheduled_nightly(): void
    {
        // routes/console.php is only read once a console command has run.
        $this->artisan('schedule:list')->run();

        $events = collect(Schedule::events())->map(fn ($e) => [$e->command, $e->expression]);

        $this->assertTrue($events->contains(fn ($e) => str_contains((string) $e[0], 'memory:backup-database') && $e[1] === '20 2 * * *'));
    }
}
