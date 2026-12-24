<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The ledgers only grow. The models refuse a change (App\Models\Concerns\AppendOnly) and so does the database, with triggers.
 * Some shared hosts do not let a customer create triggers; then only the first lock is there, and `salon:check` says so.
 */
return new class extends Migration
{
    private const TABLES = ['ledger', 'payments', 'stock_moves', 'refunds', 'advance_moves', 'audits'];

    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        foreach (self::TABLES as $table) {
            foreach (['update', 'delete'] as $what) {
                $stop = $sqlite ? "SELECT RAISE(ABORT, 'append-only');" : "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'append-only';";
                try {
                    DB::unprepared("CREATE TRIGGER {$table}_no_{$what} BEFORE ".strtoupper($what)." ON {$table} FOR EACH ROW BEGIN {$stop} END");
                } catch (QueryException $e) {
                    Log::warning("The trigger {$table}_no_{$what} was not made: ".$e->getMessage());
                }
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            foreach (['update', 'delete'] as $what) {
                DB::unprepared("DROP TRIGGER IF EXISTS {$table}_no_{$what}");
            }
        }
    }
};
