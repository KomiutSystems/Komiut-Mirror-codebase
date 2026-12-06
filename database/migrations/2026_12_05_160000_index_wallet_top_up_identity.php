<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Additive lookup optimization; unique(reference) still enforces attempt credit identity. */
return new class extends Migration
{
    public $withinTransaction = false;

    private const INDEX = 'wallet_transactions_top_up_identity_index';

    public function up(): void
    {
        $this->change(function (Connection $connection): void {
            $index = $this->index($connection);
            if ($index !== null) {
                $this->assertOwned($index);
                if ($index->indisvalid) {
                    if (! $index->indisready) {
                        throw new RuntimeException('The valid wallet identity index is unexpectedly not ready.');
                    }

                    return;
                }
                // Only this migration's invalid namesake, while owning its session lock.
                $connection->statement('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
            }
            $connection->statement('CREATE INDEX CONCURRENTLY '.self::INDEX.
                " ON wallet_transactions ((meta->>'top_up_id')) WHERE meta->>'top_up_id' IS NOT NULL");
            $index = $this->index($connection);
            if ($index === null || ! $index->indisvalid || ! $index->indisready) {
                throw new RuntimeException('Wallet top-up identity index is not ready; rerun the migration.');
            }
            $this->assertOwned($index);
        });
    }

    public function down(): void
    {
        $this->change(function (Connection $connection): void {
            $index = $this->index($connection);
            if ($index !== null) {
                $this->assertOwned($index);
                $connection->statement('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
            }
        });
    }

    private function change(Closure $operation): void
    {
        $connection = DB::connection($this->getConnection());
        if ($connection->getDriverName() !== 'pgsql') {
            return;
        }
        if ($connection->transactionLevel() !== 0 || $connection->getPdo()->inTransaction()) {
            throw new LogicException('The wallet identity index migration requires autocommit.');
        }
        $lock = $connection->selectOne('SELECT pg_try_advisory_lock(hashtext(current_schema() || ?)) AS acquired', ['.'.self::INDEX], false);
        if (! $lock->acquired) {
            throw new RuntimeException('The wallet identity index migration is already running.');
        }
        try {
            $previous = $connection->selectOne('SHOW lock_timeout', [], false)->lock_timeout;
            try {
                // No lock_timeout: a concurrent build waits for every older snapshot in the
                // database, so any >5s query would fail the deploy. It blocks no writers.
                $connection->selectOne("SELECT set_config('lock_timeout', '0', false)", [], false);
                $operation($connection);
            } finally {
                $connection->selectOne("SELECT set_config('lock_timeout', ?, false)", [$previous], false);
            }
        } finally {
            $connection->selectOne('SELECT pg_advisory_unlock(hashtext(current_schema() || ?))', ['.'.self::INDEX], false);
        }
    }

    private function index(Connection $connection): ?object
    {
        return $connection->selectOne(<<<'SQL'
            SELECT c.oid, i.indisvalid, i.indisready, i.indisunique,
                   i.indrelid = to_regclass('wallet_transactions') AS correct_table,
                   i.indnatts, i.indnkeyatts,
                   pg_get_expr(i.indexprs, i.indrelid) AS expression,
                   pg_get_expr(i.indpred, i.indrelid) AS predicate
            FROM pg_class c LEFT JOIN pg_index i ON i.indexrelid = c.oid
            WHERE c.relname = ? AND c.relnamespace = current_schema()::regnamespace
        SQL, [self::INDEX], false);
    }

    private function assertOwned(object $index): void
    {
        if (! $index->correct_table) {
            throw new RuntimeException('The wallet identity index name belongs to a different object.');
        }
        // An invalid index retains its definition too: retry only our own shape.
        $normalize = static fn (?string $sql): string => preg_replace('/[\s()]+/', '', str_replace('::text', '', $sql ?? ''));
        if ($index->indisunique || (int) $index->indnatts !== 1 || (int) $index->indnkeyatts !== 1
            || $normalize($index->expression) !== "meta->>'top_up_id'"
            || $normalize($index->predicate) !== "meta->>'top_up_id'ISNOTNULL") {
            throw new RuntimeException('The wallet identity index has an unexpected definition.');
        }
    }
};
