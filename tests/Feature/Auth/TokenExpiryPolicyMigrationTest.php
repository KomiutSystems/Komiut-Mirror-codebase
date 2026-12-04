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
        $migration->down();
        $this->assertSame($before, $this->legacyRows());
        $migration->up();
        $this->assertSame($before, $this->legacyRows());
        $this->assertSame(0, DB::table('personal_access_tokens')->whereNotNull('expiry_policy')->count());
        foreach ($plains as $plain) {
            $this->app['auth']->forgetGuards();
            $this->withToken($plain)->postJson('/api/v1/auth/user')->assertUnauthorized();
        }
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
