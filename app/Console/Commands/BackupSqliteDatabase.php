<?php

namespace App\Console\Commands;

use App\Services\OperatorAlerts;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use SQLite3;

/**
 * Nightly copy of the production SQLite file, same shape as Dot.Central's
 * central:backup-database: the SQLite online backup API gives a consistent
 * copy even with writers active, the newest N dated copies are kept, and
 * the command is a no-op on any other database driver. The copy lands in
 * storage/backups, outside the web root; copying it off the host is a
 * separate step (see the deploy README).
 */
class BackupSqliteDatabase extends Command
{
    protected $signature = 'memory:backup-database {--keep=14 : How many dated copies to keep}';

    protected $description = 'Copy the SQLite database to storage/backups with the SQLite online backup API, keeping the newest N copies.';

    public function handle(): int
    {
        try {
            $result = $this->backup();
        } catch (\Throwable $e) {
            // A target that cannot be opened or a failing copy is a failed backup like any other, and must reach a person (EA-10).
            report($e);
            $this->error('The backup failed: '.$e->getMessage());
            $result = self::FAILURE;
        }

        // EA-7: a failed copy of the ecosystem's memory reaches a person (bell and mail), not just the log.
        if ($result === self::FAILURE) {
            OperatorAlerts::send(
                'backup-failed',
                'The database backup failed',
                'Dot.Memory could not make its on-host copy of the database. The off-host encrypted copies (InfoDot backups) are not affected, but check the host before the next deploy: a deploy refuses to run without this copy.',
                'Open Dot.Memory',
                url('/dashboard'),
            );
        }

        return $result;
    }

    private function backup(): int
    {
        if (config('database.default') !== 'sqlite') {
            $this->warn('Database connection is not sqlite; nothing to back up.');

            return self::SUCCESS;
        }

        $source = (string) config('database.connections.sqlite.database');

        if ($source === ':memory:' || ! is_file($source)) {
            $this->warn("No SQLite file at {$source}; nothing to back up.");

            return self::SUCCESS;
        }

        $directory = storage_path('backups');

        // A warning from mkdir() would surface as an exception and skip the failure alert, so fail plainly instead.
        if (! is_dir($directory) && (file_exists($directory) || ! @mkdir($directory, 0750, true)) && ! is_dir($directory)) {
            $this->error("Cannot create {$directory}.");

            return self::FAILURE;
        }

        $target = $directory.'/memory-'.now()->format('Y-m-d-His').'.sqlite';

        DB::connection('sqlite')->getPdo();

        if (class_exists(SQLite3::class)) {
            $from = new SQLite3($source, SQLITE3_OPEN_READONLY);
            $to = new SQLite3($target);
            $copied = $from->backup($to);
            $to->close();
            $from->close();

            if (! $copied) {
                $this->error('SQLite backup API reported failure.');

                return self::FAILURE;
            }
        } elseif (! copy($source, $target)) {
            $this->error("Could not copy {$source} to {$target}.");

            return self::FAILURE;
        }

        $this->prune($directory, max(1, (int) $this->option('keep')));

        $this->info('Backup written to '.$target.' ('.number_format((float) filesize($target)).' bytes)');

        return self::SUCCESS;
    }

    private function prune(string $directory, int $keep): void
    {
        $files = glob($directory.'/memory-*.sqlite') ?: [];
        rsort($files);

        foreach (array_slice($files, $keep) as $old) {
            @unlink($old);
        }
    }
}
