<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * EA-4 (P-03, data minimisation): loop_records.user_id held other platforms' own user ids (Dot.Central sends its
     * audit entry's user). Nothing in Memory reads it, and it identifies a person, so it is no longer stored and the
     * ids already held are cleared. In chunks, each a short write, so the loop is not blocked on the shared SQLite file.
     * Not reversible by design: the ids are not kept anywhere.
     */
    public function up(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement('PRAGMA secure_delete = ON');
        }

        do {
            $ids = DB::table('loop_records')->whereNotNull('user_id')->orderBy('id')->limit(1000)->pluck('id');
            if ($ids->isNotEmpty()) {
                DB::table('loop_records')->whereIn('id', $ids)->update(['user_id' => null]);
            }
        } while ($ids->count() === 1000);
    }

    public function down(): void
    {
        // Nothing to restore: the cleared ids were never copied.
    }
};
