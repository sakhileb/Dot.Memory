<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * EA-2 (S-02): which service wrote a record, and the history of every change to one. Additive and guarded, so a
     * re-run is safe and no existing row is rewritten (existing rows keep writer = null until their writer next
     * touches them).
     */
    public function up(): void
    {
        foreach (['loop_records', 'ops_incidents'] as $table) {
            if (! Schema::hasColumn($table, 'writer')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->string('writer', 100)->nullable()->index();
                });
            }
        }

        if (! Schema::hasTable('record_revisions')) {
            Schema::create('record_revisions', function (Blueprint $table) {
                $table->id();
                $table->string('record_type', 32);
                $table->string('record_key');
                $table->string('writer', 100);
                $table->longText('previous'); // encrypted JSON of the row before the change
                $table->timestamp('created_at')->nullable()->index();
                $table->index(['record_type', 'record_key']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('record_revisions');

        foreach (['loop_records', 'ops_incidents'] as $table) {
            if (Schema::hasColumn($table, 'writer')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->dropIndex(['writer']);
                    $blueprint->dropColumn('writer');
                });
            }
        }
    }
};
