<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A guest sits at one table at most. The row locks already enforce it in code; this makes the database say it too.
 * Duplicates (none in development) are removed first, keeping the oldest row. On PostgreSQL the index is built
 * CONCURRENTLY so writes are never blocked, which needs the migration to run outside a transaction.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const INDEX = 'table_assignments_guest_id_unique';

    public function up(): void
    {
        DB::table('table_assignments')
            ->whereNotIn('id', DB::table('table_assignments')->selectRaw('min(id)')->groupBy('guest_id'))
            ->delete();

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('create unique index' . $this->concurrently() . ' if not exists ' . self::INDEX . ' on table_assignments (guest_id)');

            return;
        }

        Schema::table('table_assignments', fn (Blueprint $table) => $table->unique('guest_id', self::INDEX));
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('drop index' . $this->concurrently() . ' if exists ' . self::INDEX);

            return;
        }

        Schema::table('table_assignments', fn (Blueprint $table) => $table->dropUnique(self::INDEX));
    }

    /** CONCURRENTLY cannot run inside a transaction (the test suite wraps each test in one). */
    private function concurrently(): string
    {
        return DB::transactionLevel() === 0 ? ' concurrently' : '';
    }
};
