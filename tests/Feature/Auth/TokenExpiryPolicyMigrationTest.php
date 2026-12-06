<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\PersonalAccessToken;
use App\Services\Auth\AccessTokenLifetime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

final class TokenExpiryPolicyMigrationTest extends QueueTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    #[Test]
    public function upgrading_legacy_rows_never_marks_or_revives_them_and_down_up_preserves_existing_fields(): void
    {
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertGreaterThan(0, DB::transactionLevel(), 'DDL must remain inside the isolated test transaction.');
        $this->travelTo(Carbon::parse('2026-12-05 08:00:00', 'UTC'));
        $this->assertSame(10080, config('sanctum.expiration'));
        config(['sanctum.short_expiration' => 1440, 'sanctum.guard' => []]);
        $migration = require database_path('migrations/2026_12_05_100000_add_expiry_policy_to_personal_access_tokens.php');
        $migration->down();
        $migration->down();
        $this->assertFalse(Schema::hasColumn('personal_access_tokens', 'expiry_policy'));
        $user = $this->makeUser();
        $plains = [];
        foreach ([null, now()->addDays(6)] as $expiresAt) {
            $plain = $user->createToken('before-migration', ['*'], $expiresAt)->plainTextToken;
            PersonalAccessToken::findToken($plain)->forceFill(['created_at' => now()->subHours(25)])->save();
            $plains[] = $plain;
        }
        $before = $this->legacyRows();
        $indexes = Schema::getIndexes('personal_access_tokens');
        $migration->up();

        $column = collect(Schema::getColumns('personal_access_tokens'))->firstWhere('name', 'expiry_policy');
        $this->assertTrue($column['nullable']);
        $this->assertNull($column['default']);
        $this->assertSame($indexes, Schema::getIndexes('personal_access_tokens'));
        $this->assertSame($before, $this->legacyRows());
        $this->assertSame(0, DB::table('personal_access_tokens')->whereNotNull('expiry_policy')->count());
        foreach ($plains as $plain) {
            $this->app['auth']->forgetGuards();
            $this->withToken($plain)->postJson('/api/v1/auth/user')->assertUnauthorized();
        }

        DB::table('personal_access_tokens')->update(['expiry_policy' => AccessTokenLifetime::MOBILE_POLICY]);
        $markedRows = DB::table('personal_access_tokens')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();
        $migration->up();
        $migration->up();
        $this->assertSame($markedRows, DB::table('personal_access_tokens')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all());
        $this->assertSame($indexes, Schema::getIndexes('personal_access_tokens'));
        $migration->down();
        $this->assertSame($before, $this->legacyRows());
        $migration->up();
        $migration->up();
        $this->assertSame($before, $this->legacyRows());
        $this->assertSame(0, DB::table('personal_access_tokens')->whereNotNull('expiry_policy')->count());
        foreach ($plains as $plain) {
            $this->app['auth']->forgetGuards();
            $this->withToken($plain)->postJson('/api/v1/auth/user')->assertUnauthorized();
        }
    }

    #[Test]
    public function actual_schema_changes_use_a_local_timeout_which_rollback_does_not_leak(): void
    {
        $this->assertSame('pgsql', DB::getDriverName());
        $level = DB::transactionLevel();
        $this->assertGreaterThan(0, $level);
        $previous = DB::selectOne('SHOW lock_timeout')->lock_timeout;
        $migration = require database_path('migrations/2026_12_05_100000_add_expiry_policy_to_personal_access_tokens.php');
        $this->assertTrue($migration->withinTransaction);

        DB::beginTransaction();
        try {
            DB::statement("SET LOCAL lock_timeout = '13s'");
            $migration->down();
            $this->assertFalse(Schema::hasColumn('personal_access_tokens', 'expiry_policy'));
            $this->assertSame('5s', DB::selectOne('SHOW lock_timeout')->lock_timeout);

            DB::statement("SET LOCAL lock_timeout = '13s'");
            $migration->down();
            $this->assertSame('13s', DB::selectOne('SHOW lock_timeout')->lock_timeout, 'An already absent column must return before changing transaction settings.');
            $migration->up();
            $this->assertTrue(Schema::hasColumn('personal_access_tokens', 'expiry_policy'));
            $this->assertSame('5s', DB::selectOne('SHOW lock_timeout')->lock_timeout);

            DB::statement("SET LOCAL lock_timeout = '13s'");
            $migration->up();
            $this->assertSame('13s', DB::selectOne('SHOW lock_timeout')->lock_timeout, 'An existing column must return before changing transaction settings.');
        } finally {
            DB::rollBack($level);
        }

        $this->assertSame($level, DB::transactionLevel());
        $this->assertTrue(Schema::hasColumn('personal_access_tokens', 'expiry_policy'));
        $this->assertSame($previous, DB::selectOne('SHOW lock_timeout')->lock_timeout);
    }

    private function legacyRows(): array
    {
        return DB::table('personal_access_tokens')->orderBy('id')->get()->map(static function (object $row): array {
            $values = (array) $row;
            unset($values['expiry_policy']);

            return $values;
        })->all();
    }
}
