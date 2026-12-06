<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The dispatch-order reads, built without blocking writers. */
return new class extends Migration
{
    public $withinTransaction = false;

    private const INDEXES = [
        // The missed-offer streak: answered offers since coming online, newest first, bounded by online_since.
        'boda_ride_offers_rider_answered' => "ON boda_ride_offers (rider_id, offered_at, id) INCLUDE (status) WHERE status IN ('accepted','declined','expired')",
        // Completed-ride count (up to the new-rider threshold) and the last completion.
        'boda_rides_completed_by_rider' => "ON boda_rides (rider_id, completed_at) WHERE status = 'completed'",
    ];

    public function up(): void
    {
        $this->change(function (Connection $connection): void {
            foreach (self::INDEXES as $name => $definition) {
                $valid = $connection->selectOne('SELECT i.indisvalid AND i.indisready AS ok FROM pg_class c JOIN pg_index i ON i.indexrelid = c.oid WHERE c.relname = ? AND c.relnamespace = current_schema()::regnamespace', [$name], false);
                if ($valid?->ok) {
                    continue;
                }
                // An interrupted concurrent build leaves an invalid index of the same name.
                $connection->statement('DROP INDEX CONCURRENTLY IF EXISTS '.$name);
                $connection->statement('CREATE INDEX CONCURRENTLY '.$name.' '.$definition);
            }
        });
    }

    public function down(): void
    {
        $this->change(function (Connection $connection): void {
            foreach (array_keys(self::INDEXES) as $name) {
                $connection->statement('DROP INDEX CONCURRENTLY IF EXISTS '.$name);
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
            throw new LogicException('The dispatch-order index migration requires autocommit.');
        }
        $previous = $connection->selectOne('SHOW lock_timeout', [], false)->lock_timeout;
        try {
            // A concurrent build waits for older snapshots; it blocks no writers.
            $connection->selectOne("SELECT set_config('lock_timeout', '0', false)", [], false);
            $operation($connection);
        } finally {
            $connection->selectOne("SELECT set_config('lock_timeout', ?, false)", [$previous], false);
        }
    }
};
