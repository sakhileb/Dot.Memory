<?php

namespace App\Console\Commands;

use App\Services\Memory\LoopRecordAccess;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * EA-4 (P-03): delete what is older than its retention window (config/retention.php). Participation rows are never
 * touched here; participation:prune owns them. Deletes go in small chunks, each its own short write, and on SQLite
 * with secure_delete on, so removed bytes do not linger in free pages.
 */
class ApplyRetention extends Command
{
    protected $signature = 'memory:retention {--dry-run : Count what would go, delete nothing}';

    protected $description = 'Delete loop records, incidents, revisions and recall events older than their retention window';

    public function handle(): int
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement('PRAGMA secure_delete = ON');
        }

        $plan = [
            'loop_records' => ['occurred_at', (int) config('retention.loop_records_days'), function (Builder $q): void {
                // Participation rows belong to participation:prune and its own window.
                $q->whereRaw("lower(coalesce(source, '')) not like ?", [LoopRecordAccess::RESERVED_PREFIX.'%'])
                    ->whereRaw("lower(coalesce(event_id, '')) not like ?", [LoopRecordAccess::RESERVED_PREFIX.'%']);
            }],
            'ops_incidents' => ['detected_at', (int) config('retention.ops_incidents_days'), null],
            'record_revisions' => ['created_at', (int) config('retention.record_revisions_days'), null],
            'ops_recall_events' => ['created_at', (int) config('retention.recall_events_days'), null],
        ];

        $chunk = max(1, (int) config('retention.chunk', 500));

        foreach ($plan as $table => [$column, $days, $scope]) {
            if ($days <= 0) {
                $this->line("{$table}: kept forever (retention 0)");

                continue;
            }

            $cutoff = now()->subDays($days);
            $query = fn (): Builder => DB::table($table)->where($column, '<', $cutoff)->when($scope, fn (Builder $q) => tap($q, $scope));

            if ($this->option('dry-run')) {
                $this->line("{$table}: ".$query()->count()." older than {$days} days");

                continue;
            }

            $deleted = 0;
            do {
                $ids = $query()->orderBy('id')->limit($chunk)->pluck('id');
                if ($ids->isNotEmpty()) {
                    $deleted += DB::table($table)->whereIn('id', $ids)->delete();
                }
            } while ($ids->count() === $chunk);

            $this->line("{$table}: {$deleted} deleted (older than {$days} days)");
        }

        return self::SUCCESS;
    }
}
