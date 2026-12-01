<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * EA-6: the daily retention sweep and the knowledge timeline select by time. Without these, each retention chunk
     * scanned the whole table (loop_records 85k rows, ops_recall_events 100k on 2026-12-01). Additive, guarded.
     *
     * @var array<string, list<string>>
     */
    private array $indexes = [
        'loop_records' => ['occurred_at'],
        'ops_recall_events' => ['created_at'],
        'ops_incidents' => ['detected_at', 'updated_at'],
    ];

    public function up(): void
    {
        foreach ($this->indexes as $table => $columns) {
            foreach ($columns as $column) {
                if (! Schema::hasIndex($table, [$column])) {
                    Schema::table($table, fn (Blueprint $t) => $t->index($column));
                }
            }
        }
    }

    public function down(): void
    {
        foreach ($this->indexes as $table => $columns) {
            foreach ($columns as $column) {
                if (Schema::hasIndex($table, [$column])) {
                    Schema::table($table, fn (Blueprint $t) => $t->dropIndex([$column]));
                }
            }
        }
    }
};
