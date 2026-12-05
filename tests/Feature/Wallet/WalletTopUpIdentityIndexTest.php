<?php

declare(strict_types=1);

namespace Tests\Feature\Wallet;

use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/** Real autocommit DDL in an isolated schema; no application ledger is changed. */
final class WalletTopUpIdentityIndexTest extends TestCase
{
    private const INDEX = 'wallet_transactions_top_up_identity_index';

    private Connection $database;

    private Connection $peer;

    private string $schema;

    private string $originalConnection;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->originalConnection = DB::getDefaultConnection();
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $config = config('database.connections.'.$this->originalConnection);
        $config['url'] = null;
        config(['database.connections.wallet_index' => $config, 'database.connections.wallet_index_peer' => $config]);
        $this->database = DB::connection('wallet_index');
        $this->peer = DB::connection('wallet_index_peer');
        $this->assertSame(0, $this->database->transactionLevel());
        $this->assertFalse($this->database->getPdo()->inTransaction());
        $this->schema = 'wallet_index_'.bin2hex(random_bytes(8));
        $this->database->statement('CREATE SCHEMA '.$this->schema);
        foreach ([$this->database, $this->peer] as $connection) {
            $connection->statement('SET search_path TO '.$this->schema.', public');
        }
        $this->database->statement('CREATE TABLE wallet_transactions (id bigserial PRIMARY KEY, reference text UNIQUE, meta json, amount_cents bigint)');
        $this->database->table('wallet_transactions')->insert([
            ['reference' => 'one', 'meta' => '{"top_up_id":7}', 'amount_cents' => 50000],
            ['reference' => 'two', 'meta' => '{"top_up_id":7}', 'amount_cents' => 50000],
            ['reference' => 'manual', 'meta' => null, 'amount_cents' => 30000],
        ]);
        $this->database->selectOne("SELECT set_config('lock_timeout', '13s', false)");
        DB::setDefaultConnection('wallet_index');
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            DB::setDefaultConnection($this->originalConnection);
            DB::purge('wallet_index_peer');
            if (isset($this->schema)) {
                $this->database->statement('SET search_path TO public');
                $this->database->statement('DROP SCHEMA IF EXISTS '.$this->schema.' CASCADE');
            }
            DB::purge('wallet_index');
        }
        parent::tearDown();
    }

    #[Test]
    public function concurrent_round_trips_preserve_rows_and_restore_the_session_timeout(): void
    {
        $migration = $this->migration();
        $this->assertFalse($migration->withinTransaction);
        $before = $this->rows();
        $ddl = [];
        DB::listen(function (QueryExecuted $query) use (&$ddl): void {
            if (preg_match('/^(CREATE|DROP) INDEX/', $query->sql)) {
                $ddl[] = $query->sql;
                $this->assertStringContainsString('INDEX CONCURRENTLY', $query->sql);
                $this->assertSame('5s', $this->timeout());
                $this->assertSame(0, $this->database->transactionLevel());
                $this->assertFalse($this->database->getPdo()->inTransaction());
            }
        });
        $migration->up();
        $first = $this->index();
        $this->assertUsable($first);
        $this->assertSame('13s', $this->timeout());
        $migration->up();
        $this->assertSame($first->oid, $this->index()->oid, 'An idempotent rerun must keep a valid index.');
        $migration->down();
        $this->assertNull($this->index());
        $migration->down();
        $migration->up();
        $this->assertUsable($this->index());
        $this->assertSame('13s', $this->timeout());
        $this->assertSame($before, $this->rows());
        $this->assertCount(3, $ddl);
        $this->assertSessionLockReleased();
    }

    #[Test]
    public function both_directions_refuse_an_outer_transaction_without_changing_timeout_or_schema(): void
    {
        $migration = $this->migration();
        $migration->up();
        $oid = $this->index()->oid;
        $this->database->beginTransaction();
        foreach (['up', 'down'] as $direction) {
            try {
                $migration->{$direction}();
                $this->fail('Concurrent DDL must reject an outer transaction.');
            } catch (LogicException $error) {
                $this->assertStringContainsString('requires autocommit', $error->getMessage());
            }
            $this->assertSame('13s', $this->timeout());
            $this->assertSame($oid, $this->index()->oid);
        }
        $this->database->rollBack();
        $this->assertSessionLockReleased();
    }

    #[Test]
    public function another_session_owning_the_migration_lock_prevents_build_and_drop(): void
    {
        $migration = $this->migration();
        $migration->up();
        $oid = $this->index()->oid;
        $this->assertNotSame($this->database->selectOne('SELECT pg_backend_pid() AS pid')->pid, $this->peer->selectOne('SELECT pg_backend_pid() AS pid')->pid);
        $this->assertTrue($this->peer->selectOne('SELECT pg_try_advisory_lock(hashtext(current_schema() || ?)) AS acquired', ['.'.self::INDEX])->acquired);
        try {
            foreach (['up', 'down'] as $direction) {
                try {
                    $migration->{$direction}();
                    $this->fail('A competing migration must fail immediately on its session guard.');
                } catch (RuntimeException $error) {
                    $this->assertStringContainsString('already running', $error->getMessage());
                }
                $this->assertSame($oid, $this->index()->oid);
                $this->assertSame('13s', $this->timeout());
            }
        } finally {
            $this->peer->selectOne('SELECT pg_advisory_unlock(hashtext(current_schema() || ?))', ['.'.self::INDEX]);
        }
        $migration->up();
        $this->assertSessionLockReleased();
    }

    #[Test]
    #[DataProvider('unexpectedNamesakes')]
    public function an_unexpected_namesake_is_preserved_and_timeout_restores_on_failure(bool $invalid): void
    {
        if ($invalid) {
            try {
                $this->database->statement('CREATE UNIQUE INDEX CONCURRENTLY '.self::INDEX.
                    " ON wallet_transactions ((meta->>'top_up_id')) WHERE meta->>'top_up_id' IS NOT NULL");
                $this->fail('The conflicting unique fixture must fail on duplicate identities.');
            } catch (QueryException $error) {
                $this->assertSame('23505', (string) $error->getCode());
            }
            $this->assertFalse($this->index()->indisvalid);
        } else {
            $this->database->statement('CREATE INDEX '.self::INDEX.' ON wallet_transactions (reference)');
        }
        $oid = $this->index()->oid;
        foreach (['up', 'down'] as $direction) {
            try {
                $this->migration()->{$direction}();
                $this->fail('An index with a different definition must not be replaced.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('unexpected definition', $error->getMessage());
            }
            $this->assertSame($oid, $this->index()->oid);
            $this->assertSame('13s', $this->timeout());
            $this->assertSessionLockReleased();
        }
    }

    public static function unexpectedNamesakes(): array
    {
        return ['valid different expression' => [false], 'invalid different uniqueness' => [true]];
    }

    #[Test]
    public function a_failed_concurrent_build_is_repaired_without_touching_other_indexes_or_history(): void
    {
        $before = $this->rows();
        $this->database->statement('CREATE INDEX unrelated_wallet_index ON wallet_transactions (amount_cents)');
        $unrelated = $this->database->selectOne("SELECT oid FROM pg_class WHERE relname = 'unrelated_wallet_index' AND relnamespace = current_schema()::regnamespace")->oid;
        $this->peer->beginTransaction();
        $this->peer->statement('UPDATE wallet_transactions SET amount_cents = amount_cents WHERE id = 1');
        $this->database->selectOne("SELECT set_config('lock_timeout', '50ms', false)");
        try {
            // The catalog entry commits before the concurrent build waits for old writers.
            $this->database->statement('CREATE INDEX CONCURRENTLY '.self::INDEX.
                " ON wallet_transactions ((meta->>'top_up_id')) WHERE meta->>'top_up_id' IS NOT NULL");
            $this->fail('The fixture writer must prevent this concurrent build from completing.');
        } catch (QueryException $error) {
            $this->assertSame('55P03', (string) $error->getCode());
        } finally {
            $this->peer->rollBack();
            $this->database->selectOne("SELECT set_config('lock_timeout', '13s', false)");
        }
        $invalid = $this->index();
        $this->assertNotNull($invalid);
        $this->assertFalse($invalid->indisvalid);
        $this->migration()->up();
        $this->assertUsable($this->index());
        $this->assertNotSame($invalid->oid, $this->index()->oid);
        $this->assertSame($unrelated, $this->database->selectOne("SELECT oid FROM pg_class WHERE relname = 'unrelated_wallet_index' AND relnamespace = current_schema()::regnamespace")->oid);
        $this->assertSame($before, $this->rows());
        $this->assertSame('13s', $this->timeout());
        $this->assertSessionLockReleased();
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_05_160000_index_wallet_top_up_identity.php');
    }

    private function index(): ?object
    {
        return $this->database->selectOne(<<<'SQL'
            SELECT c.oid, i.indisvalid, i.indisready, i.indisunique,
                   pg_get_expr(i.indexprs, i.indrelid) AS expression,
                   pg_get_expr(i.indpred, i.indrelid) AS predicate
            FROM pg_class c JOIN pg_index i ON i.indexrelid = c.oid
            WHERE c.relname = ? AND c.relnamespace = current_schema()::regnamespace
        SQL, [self::INDEX]);
    }

    private function assertUsable(?object $index): void
    {
        $this->assertNotNull($index);
        $this->assertTrue($index->indisvalid);
        $this->assertTrue($index->indisready);
        $this->assertFalse($index->indisunique);
        $this->assertStringContainsString("meta ->> 'top_up_id'::text", $index->expression);
        $this->assertStringContainsString('IS NOT NULL', $index->predicate);
    }

    private function assertSessionLockReleased(): void
    {
        $this->assertTrue($this->peer->selectOne('SELECT pg_try_advisory_lock(hashtext(current_schema() || ?)) AS acquired', ['.'.self::INDEX])->acquired);
        $this->peer->selectOne('SELECT pg_advisory_unlock(hashtext(current_schema() || ?))', ['.'.self::INDEX]);
    }

    private function timeout(): string
    {
        return $this->database->selectOne('SHOW lock_timeout')->lock_timeout;
    }

    private function rows(): string
    {
        return json_encode($this->database->table('wallet_transactions')->orderBy('id')->get(), JSON_THROW_ON_ERROR);
    }
}
