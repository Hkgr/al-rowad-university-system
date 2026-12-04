<?php

namespace App\Support;

use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use WeakMap;

/** Opt-in batch optimization: verified definitions under MySQL transaction-held metadata locks.
 * Row ownership, permissions, revisions and outcome evidence are NEVER cached here.
 */
final class TransactionSchemaProof
{
    private static ?WeakMap $scopes = null;

    public static function within(callable $work): mixed
    {
        $root = self::root();
        if ($root === null || DB::getDriverName() !== 'mysql' || ! DB::getPdo()->inTransaction()) {
            return $work();
        }
        self::$scopes ??= new WeakMap;
        $old = self::$scopes[$root] ?? null;
        self::$scopes[$root] = $old ?? ['pdo' => DB::getPdo(), 'verified' => []];
        try {
            return $work();
        } finally {
            if ($old === null) {
                unset(self::$scopes[$root]);
            } else {
                self::$scopes[$root] = $old;
            }
        }
    }

    public static function check(string $contract, array $tables, callable $validate): bool
    {
        if (self::$scopes === null || count(self::$scopes) === 0) {
            return $validate();
        }
        $root = self::root();
        $proof = $root ? (self::$scopes[$root] ?? null) : null;
        // A commit/rollback/reconnect or an implicit DDL commit invalidates the proof immediately.
        if ($proof === null || $proof['pdo'] !== DB::getPdo() || ! DB::getPdo()->inTransaction()) {
            return $validate();
        }
        if (isset($proof['verified'][$contract])) {
            return true;
        }
        // Warm at the root, never establish a proof inside a rollback-able savepoint.
        if (DB::transactionLevel() !== 1) {
            return $validate();
        }
        foreach ($tables as $table) {
            if (! Schema::hasTable($table)) {
                return $validate();
            }
            // MDL is acquired BEFORE validation and retained through the root transaction.
            // Concurrent ALTER / DROP TRIGGER on these objects must wait; no SQL bypass flag.
            DB::table($table)->selectRaw('1')->limit(1)->get();
        }
        $valid = $validate();
        if ($valid) {
            $proof['verified'][$contract] = true;
            self::$scopes[$root] = $proof;
        }

        return $valid;
    }

    private static function root(): ?DatabaseTransactionRecord
    {
        if (DB::transactionLevel() < 1 || ! app()->bound('db.transactions')) {
            return null;
        }
        $connection = DB::connection()->getName();

        return app('db.transactions')->getPendingTransactions()->first(fn ($r) => $r->connection === $connection && $r->level === 1);
    }
}
