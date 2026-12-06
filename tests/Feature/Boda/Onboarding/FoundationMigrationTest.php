<?php

declare(strict_types=1);

namespace Tests\Feature\Boda\Onboarding;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

/** PostgreSQL DDL stays inside RefreshDatabase's transaction, including on assertion failure. */
final class FoundationMigrationTest extends QueueTestCase
{
    private const MIGRATIONS = [
        '2026_12_04_100300_add_intro_seen_at_to_boda_riders.php',
        '2026_12_04_120000_add_declarations_to_boda_applications.php',
    ];

    private const COLUMNS = [
        'boda_applications' => ['terms_accepted_at', 'terms_version', 'safety_gear_declared_at'],
        'boda_riders' => ['intro_seen_at'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertGreaterThan(0, DB::transactionLevel(), 'Schema changes must remain inside the isolated test transaction.');
    }

    #[Test]
    public function declaration_and_intro_columns_are_nullable_and_never_default_to_acceptance(): void
    {
        foreach (self::COLUMNS as $table => $names) {
            $columns = collect(Schema::getColumns($table))->keyBy('name');
            foreach ($names as $name) {
                $this->assertTrue($columns->has($name), $table.'.'.$name);
                $this->assertTrue($columns[$name]['nullable'], $table.'.'.$name.' must represent unknown history.');
                $this->assertNull($columns[$name]['default'], $table.'.'.$name.' must not invent evidence.');
            }
        }
    }

    #[Test]
    public function upgrading_old_rows_preserves_all_existing_fields_without_backfilling_consent_or_intro(): void
    {
        $migrations = $this->migrations();
        $unrelatedSchema = $this->unrelatedSchema();
        foreach (array_reverse($migrations) as $migration) {
            $migration->down();
        }
        $this->assertFoundationColumnsAbsent();
        $this->seedLegacyRows();
        $applications = $this->rows('boda_applications');
        $riders = $this->rows('boda_riders');
        $items = $this->rows('boda_application_items');
        $users = $this->rows('users');
        $oldSchema = $this->legacyColumnSchema();

        foreach ($migrations as $migration) {
            $migration->up();
        }

        $this->assertSame($applications, $this->rows('boda_applications', self::COLUMNS['boda_applications']));
        $this->assertSame($riders, $this->rows('boda_riders', self::COLUMNS['boda_riders']));
        $this->assertSame($items, $this->rows('boda_application_items'));
        $this->assertSame($users, $this->rows('users'));
        $this->assertSame($oldSchema, $this->legacyColumnSchema());
        $this->assertSame($unrelatedSchema, $this->unrelatedSchema());
        $this->assertAllFoundationValuesNull();
    }

    #[Test]
    public function schema_rollback_and_reapply_preserve_legacy_data_and_touch_only_foundation_columns(): void
    {
        $this->seedLegacyRows();
        $applications = $this->rows('boda_applications', self::COLUMNS['boda_applications']);
        $riders = $this->rows('boda_riders', self::COLUMNS['boda_riders']);
        $items = $this->rows('boda_application_items');
        $users = $this->rows('users');
        $unrelatedSchema = $this->unrelatedSchema();
        $oldSchema = $this->legacyColumnSchema();
        DB::table('boda_applications')->where('status', 'approved')->update([
            'terms_accepted_at' => '2026-12-04 09:00:00',
            'terms_version' => 'test-policy-v1',
            'safety_gear_declared_at' => '2026-12-04 09:01:00',
        ]);
        DB::table('boda_riders')->where('status', 'approved')->update(['intro_seen_at' => '2026-12-04 09:02:00']);
        $this->assertGreaterThan(0, DB::table('boda_applications')->whereNotNull('terms_accepted_at')->count());
        $this->assertGreaterThan(0, DB::table('boda_riders')->whereNotNull('intro_seen_at')->count());

        $migrations = $this->migrations();
        foreach (array_reverse($migrations) as $migration) {
            $migration->down();
        }

        $this->assertFoundationColumnsAbsent();
        $this->assertSame($applications, $this->rows('boda_applications'));
        $this->assertSame($riders, $this->rows('boda_riders'));
        $this->assertSame($oldSchema, $this->legacyColumnSchema());
        $this->assertSame($unrelatedSchema, $this->unrelatedSchema());
        foreach ($migrations as $migration) {
            $migration->up();
        }

        $this->assertSame($applications, $this->rows('boda_applications', self::COLUMNS['boda_applications']));
        $this->assertSame($riders, $this->rows('boda_riders', self::COLUMNS['boda_riders']));
        $this->assertSame($items, $this->rows('boda_application_items'));
        $this->assertSame($users, $this->rows('users'));
        $this->assertSame($unrelatedSchema, $this->unrelatedSchema());
        // Down intentionally loses the new evidence; production rollback after collection must use flags.
        $this->assertAllFoundationValuesNull();
    }

    /** @return list<Migration> */
    private function migrations(): array
    {
        return array_map(static fn (string $name): Migration => require database_path('migrations/'.$name), self::MIGRATIONS);
    }

    private function assertFoundationColumnsAbsent(): void
    {
        foreach (self::COLUMNS as $table => $names) {
            foreach ($names as $name) {
                $this->assertFalse(Schema::hasColumn($table, $name), $table.'.'.$name);
            }
        }
    }

    private function assertAllFoundationValuesNull(): void
    {
        foreach (self::COLUMNS as $table => $names) {
            $this->assertGreaterThan(0, DB::table($table)->count());
            foreach ($names as $name) {
                $this->assertSame(0, DB::table($table)->whereNotNull($name)->count(), $table.'.'.$name.' must stay unknown until explicit acknowledgement/backfill.');
            }
        }
    }

    /** Seed only pre-P1B fields, including history that must not be interpreted as consent. */
    private function seedLegacyRows(): void
    {
        foreach (['draft', 'under_review', 'needs_fix', 'rejected', 'approved'] as $offset => $status) {
            $id = (string) Str::uuid();
            DB::table('boda_applications')->insert([
                'id' => $id, 'brand' => $offset % 2 === 0 ? 'testing' : 'other',
                'phone' => '25479876543'.$offset, 'status' => $status,
                'plate' => 'KMFA 12'.$offset.'A', 'colour' => 'blue', 'reapply_count' => $offset,
                'submitted_at' => $status === 'draft' ? null : '2026-11-01 08:00:00',
                'decided_at' => in_array($status, ['rejected', 'approved'], true) ? '2026-11-03 09:00:00' : null,
                'decision_reason' => $status === 'rejected' ? 'Fixture review' : null,
                'flags' => '{"legacy_flag":true}', 'last_activity_at' => '2026-11-04 10:00:00',
                'created_at' => '2026-11-01 07:00:00', 'updated_at' => '2026-11-04 10:00:00',
            ]);
            DB::table('boda_application_items')->insert([
                'application_id' => $id, 'key' => 'face', 'state' => 'in_review',
                'file_path' => 'applications/'.$id.'/legacy-photo.bin',
                'uploaded_at' => '2026-11-01 07:30:00',
                'created_at' => '2026-11-01 07:00:00', 'updated_at' => '2026-11-01 07:30:00',
            ]);
        }
        foreach ([
            ['approved', '2026-11-02 11:22:33'],
            ['approved', null],
            ['suspended', '2026-11-02 12:23:34'],
            ['pending', null],
            ['rejected', null],
        ] as $offset => [$status, $approvedAt]) {
            $user = $this->makeUser();
            DB::table('boda_riders')->insert([
                'user_id' => $user->id, 'brand' => $offset % 2 === 0 ? 'testing' : 'other',
                'class' => 'boda', 'plate' => 'KMFB12'.$offset.'A', 'bike_make' => 'Honda',
                'bike_model' => 'Ace 125', 'bike_color' => 'Blue', 'status' => $status,
                'status_reason' => $status === 'suspended' ? 'Fixture suspension' : null,
                'approved_at' => $approvedAt, 'rating_sum' => 9, 'rating_count' => 2,
                'created_at' => '2026-11-01 07:00:00', 'updated_at' => '2026-11-04 10:00:00',
            ]);
        }
    }

    private function rows(string $table, array $exclude = []): array
    {
        return DB::table($table)->orderBy('id')->get()->map(static function (object $row) use ($exclude): array {
            $data = (array) $row;
            foreach ($exclude as $column) {
                unset($data[$column]);
            }

            return $data;
        })->all();
    }

    /** Existing column definitions in both altered tables must survive up and down. */
    private function legacyColumnSchema(): array
    {
        $schema = [];
        foreach (self::COLUMNS as $table => $exclude) {
            $schema[$table] = array_values(array_filter(Schema::getColumns($table), static fn (array $column): bool => ! in_array($column['name'], $exclude, true)));
        }

        return $schema;
    }

    /** Compare all other table columns and every existing index, without touching other migrations. */
    private function unrelatedSchema(): array
    {
        return [
            'columns' => array_map(static fn (object $row): array => (array) $row, DB::select(
                "select table_name, column_name, data_type, is_nullable, column_default from information_schema.columns where table_schema = current_schema() and table_name not in ('boda_applications', 'boda_riders') order by table_name, ordinal_position"
            )),
            'indexes' => array_map(static fn (object $row): array => (array) $row, DB::select(
                'select tablename, indexname, indexdef from pg_indexes where schemaname = current_schema() order by tablename, indexname'
            )),
        ];
    }
}
