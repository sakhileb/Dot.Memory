<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * EA-3. infodot_user_uuid: the InfoDot identity a Memory account is linked to (dot-sso-client). is_operator: who may
     * see the knowledge pages (gate view-memory). Every existing person account keeps its access (they were all granted
     * by the owner; public sign-up has been closed since R-54); service accounts (@service.dot) never get it.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'infodot_user_uuid')) {
                $table->string('infodot_user_uuid', 64)->nullable()->unique();
            }
            if (! Schema::hasColumn('users', 'is_operator')) {
                $table->boolean('is_operator')->default(false);
            }
        });

        DB::table('users')->where('email', 'not like', '%@service.dot')->update(['is_operator' => true]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'infodot_user_uuid')) {
                $table->dropUnique(['infodot_user_uuid']);
                $table->dropColumn('infodot_user_uuid');
            }
            if (Schema::hasColumn('users', 'is_operator')) {
                $table->dropColumn('is_operator');
            }
        });
    }
};
