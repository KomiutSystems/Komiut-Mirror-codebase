<?php

declare(strict_types=1);

namespace Tests\Feature\Super;

use App\Auth\Roles;
use App\Enums\Financier;
use App\Enums\UserType;
use App\Http\Controllers\APIs\Super\CarbonCredits\CarbonCreditAdminController;
use App\Http\Controllers\APIs\Super\Payments\TillsOverviewController;
use App\Http\Controllers\APIs\Super\Saccos\SaccosController;
use App\Http\Controllers\APIs\Super\Users\UsersController;
use App\Models\BankTillRequest;
use App\Models\CarbonCreditAccount;
use App\Models\CarbonCreditRedemption;
use App\Models\CarbonCreditReward;
use App\Models\Mpesa;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Cache\ScopedCache;
use App\Support\PlatformConsole;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Queues\QueueTestCase;

/**
 * The console reads cached through ScopedCache: each one is served from cache
 * until the write that owns it busts it, and no brand ever reads its entry.
 */
final class ConsoleReadCacheTest extends QueueTestCase
{
    private const TILLS_PARTS = ['brand' => null, 'sacco_id' => null, 'q' => null, 'conflict' => null, 'per_page' => null, 'page' => 1];

    private const PAYMENTS_PARTS = ['brand' => null, 'sacco_id' => null, 'from' => null, 'to' => null];

    private const USERS_PARTS = ['q' => null, 'brand' => null, 'type' => null];

    protected function setUp(): void
    {
        parent::setUp();
        Context::add('brand', 'testing');
    }

    protected function tearDown(): void
    {
        Context::flush();
        parent::tearDown();
    }

    private function superAdmin(): User
    {
        $user = $this->makeUser();
        $user->forceFill(['type' => UserType::Superadmin])->save();
        Permission::findOrCreate('View Platform Notifications', 'web');
        $user->givePermissionTo('View Platform Notifications');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user->fresh();
    }

    /**
     * The console's entry exists, and neither a brand user on the same brand
     * nor one on another brand would be handed it.
     *
     * @param  array<string,mixed>|string  $parts
     */
    private function assertNoBrandSharesTheEntry(string $bucket, array|string $parts, User $super): void
    {
        Context::add('brand', 'testing');
        Auth::setUser($super);
        $consoleKey = ScopedCache::key($bucket, $parts);
        $this->assertTrue(Cache::has($consoleKey), 'the console read must be cached');

        Auth::setUser($this->makeUser());
        foreach (['testing', 'other'] as $brand) {
            Context::add('brand', $brand);
            $key = ScopedCache::key($bucket, $parts);
            $this->assertNotSame($consoleKey, $key);
            $this->assertFalse(Cache::has($key), "brand {$brand} must not read the console's entry");
        }

        Context::add('brand', 'testing');
        Auth::setUser($super);
    }

    private function settledPayment(Vehicle $vehicle, string $transId, float $amount): void
    {
        $mpesa = Mpesa::create([
            'TransID' => $transId, 'MSISDN' => '254711111111', 'TransAmount' => $amount,
            'TransTime' => now(), 'BusinessShortCode' => '5557936', 'TransactionType' => 'Pay Bill',
        ]);
        Transaction::create(['mpesa_id' => $mpesa->id, 'vehicle_id' => $vehicle->id, 'amount' => $amount, 'trans_date' => now()]);
    }

    // carbon-credits overview

    #[Test]
    public function carbon_overview_is_cached_until_a_reward_is_saved(): void
    {
        $super = $this->superAdmin();
        Sanctum::actingAs($super);

        $this->getJson('/api/v1/super/carbon-credits')->assertOk()->assertJsonPath('carbon_credits.holders', 0);

        CarbonCreditAccount::create(['user_id' => $this->makeUser()->id, 'credits' => 40, 'progress_cents' => 0, 'lifetime_spend_cents' => 0]);
        $this->getJson('/api/v1/super/carbon-credits')->assertJsonPath('carbon_credits.holders', 0);

        $this->assertNoBrandSharesTheEntry(CarbonCreditAdminController::OVERVIEW_BUCKET, '', $super);

        $this->postJson('/api/v1/super/carbon-credits/rewards/save', [
            'name' => 'KSh 50 airtime', 'partner' => 'safaricom', 'credits_required' => 10,
        ])->assertOk();

        $this->getJson('/api/v1/super/carbon-credits')->assertJsonPath('carbon_credits.holders', 1);
    }

    #[Test]
    public function carbon_overview_is_busted_when_a_claim_is_settled(): void
    {
        $passenger = $this->makeUser();
        $reward = CarbonCreditReward::create(['name' => 'Airtime', 'partner' => 'safaricom', 'credits_required' => 10, 'stock' => 5, 'is_active' => true]);
        CarbonCreditAccount::create(['user_id' => $passenger->id, 'credits' => 0, 'progress_cents' => 0, 'lifetime_spend_cents' => 0]);
        $claim = CarbonCreditRedemption::create([
            'user_id' => $passenger->id, 'carbon_credit_reward_id' => $reward->id, 'credits_spent' => 10, 'status' => 'pending',
        ]);

        Sanctum::actingAs($this->superAdmin());
        $this->getJson('/api/v1/super/carbon-credits')->assertJsonPath('carbon_credits.redemptions_pending', 1);

        $this->postJson('/api/v1/super/carbon-credits/redemptions/settle', [
            'id' => $claim->id, 'action' => 'fulfil', 'reference' => 'SAF-1',
        ])->assertOk();

        $this->getJson('/api/v1/super/carbon-credits')->assertJsonPath('carbon_credits.redemptions_pending', 0);
    }

    // tills

    #[Test]
    public function tills_are_cached_until_a_till_request_is_applied(): void
    {
        $world = $this->makeWorld();
        $vehicle = $world['vehicle'];
        $super = $this->superAdmin();
        $tills = fn () => collect($this->getJson('/api/v1/super/tills')->assertOk()->json('data'))->pluck('till_number')->all();

        Sanctum::actingAs($super);
        $this->assertNotContains('DIRECT-1', $tills());

        // Behind the cache's back: invisible until something busts it.
        DB::table('vehicles')->where('id', $vehicle->id)->update(['till_number' => 'DIRECT-1']);
        $this->assertNotContains('DIRECT-1', $tills());
        $this->assertNoBrandSharesTheEntry(TillsOverviewController::BUCKET, self::TILLS_PARTS, $super);

        $letter = BankTillRequest::withoutGlobalScopes()->create([
            'sacco_id' => $world['sacco']->id, 'brand' => 'testing', 'bank' => 'ncba',
            'subject' => 'Push notification service', 'paybill' => '880100', 'till_numbers' => ['9089491'],
            'endpoint_url' => 'https://example.test/api/confirmation/1', 'status' => BankTillRequest::STATUS_DRAFT,
        ]);
        $letter->issued_tills = [['plate' => $vehicle->plate, 'till' => '5550001']];
        $letter->saveQuietly();

        $finance = $this->makeUser(['Manage Bank Till Requests'], $world['sacco']);
        $finance->forceFill(['type' => UserType::Admin, 'sacco_id' => $world['sacco']->id])->save();
        Sanctum::actingAs($finance->fresh());
        $this->postJson("/api/v1/auth/bank/till-requests/{$letter->id}/apply")->assertOk();

        Sanctum::actingAs($super);
        $this->assertContains('5550001', $tills());
    }

    #[Test]
    public function tills_filtered_by_brand_never_share_an_entry(): void
    {
        $world = $this->makeWorld();
        $world['vehicle']->update(['till_number' => 'BRAND-T-1']);
        Sanctum::actingAs($this->superAdmin());

        $this->assertSame(1, $this->getJson('/api/v1/super/tills?brand=testing')->json('total'));
        $this->assertSame(0, $this->getJson('/api/v1/super/tills?brand=other')->json('total'));
    }

    // payments/summary

    #[Test]
    public function payments_summary_is_held_for_its_ttl_and_never_shared_across_brands(): void
    {
        $world = $this->makeWorld();
        $this->settledPayment($world['vehicle'], 'PAY-CACHE-1', 300);
        $super = $this->superAdmin();
        Sanctum::actingAs($super);

        $this->assertEquals(300.0, $this->getJson('/api/v1/super/payments/summary')->json('gross_volume'));

        // No console write owns this data: the entry holds until the TTL.
        $this->settledPayment($world['vehicle'], 'PAY-CACHE-2', 200);
        $this->assertEquals(300.0, $this->getJson('/api/v1/super/payments/summary')->json('gross_volume'));
        $this->assertNoBrandSharesTheEntry('super:payments-summary', self::PAYMENTS_PARTS, $super);

        $this->assertEquals(500.0, $this->getJson('/api/v1/super/payments/summary?brand=testing')->json('gross_volume'));
        $this->assertEquals(0.0, $this->getJson('/api/v1/super/payments/summary?brand=other')->json('gross_volume'));

        $this->travel(61)->seconds();
        $this->assertEquals(500.0, $this->getJson('/api/v1/super/payments/summary')->json('gross_volume'));
    }

    // users summary

    #[Test]
    public function the_users_summary_is_cached_until_an_admin_action(): void
    {
        $target = $this->makeUser();
        $super = $this->superAdmin();
        Sanctum::actingAs($super);
        $suspended = fn () => $this->getJson('/api/v1/super/users')->assertOk()->json('summary.suspended');

        $this->assertSame(0, $suspended());

        $this->makeUser()->forceFill(['suspended_at' => now()])->save();
        $this->assertSame(0, $suspended());
        $this->assertNoBrandSharesTheEntry(UsersController::SUMMARY_BUCKET, self::USERS_PARTS, $super);

        $this->postJson("/api/v1/super/users/{$target->id}/suspend", ['reason' => 'fraud'])->assertOk();
        $this->assertSame(2, $suspended());

        $this->postJson("/api/v1/super/users/{$target->id}/restore")->assertOk();
        $this->assertSame(1, $suspended());
    }

    #[Test]
    public function the_users_list_total_follows_a_suspend_at_once(): void
    {
        $target = $this->makeUser();
        Sanctum::actingAs($this->superAdmin());
        $this->getJson('/api/v1/super/users?status=suspended')->assertOk()->assertJsonPath('total', 0);

        $this->postJson("/api/v1/super/users/{$target->id}/suspend", ['reason' => 'fraud'])->assertOk();

        $page = $this->getJson('/api/v1/super/users?status=suspended')->assertOk();
        $this->assertCount(1, $page->json('data'));
        $this->assertSame(1, $page->json('total'));
        $this->assertSame(1, $page->json('summary.suspended'));
    }

    #[Test]
    public function granting_bank_access_moves_the_privileged_count(): void
    {
        Role::findOrCreate(Roles::BANK_VIEWER, 'web');
        $target = $this->makeUser();
        Sanctum::actingAs($this->superAdmin());
        $privileged = fn () => $this->getJson('/api/v1/super/users')->assertOk()->json('summary.privileged');

        $before = $privileged();
        $this->postJson("/api/v1/super/users/{$target->id}/bank-access", ['financier' => Financier::Ncba->value])->assertOk();

        $this->assertSame($before + 1, $privileged());
    }

    #[Test]
    public function the_users_summary_filtered_by_brand_never_shares_an_entry(): void
    {
        $sacco = $this->makeSacco();
        $this->makeUser([], $sacco);
        Sanctum::actingAs($this->superAdmin());

        $this->assertGreaterThan(0, $this->getJson('/api/v1/super/users?brand=testing')->json('summary.total'));
        $this->assertSame(0, $this->getJson('/api/v1/super/users?brand=other')->json('summary.total'));
    }

    // per-SACCO counts

    #[Test]
    public function sacco_counts_are_cached_until_a_directory_merge(): void
    {
        $world = $this->makeWorld();
        $sacco = $world['sacco'];
        $super = $this->superAdmin();
        Sanctum::actingAs($super);
        $vehicles = fn () => collect($this->getJson('/api/v1/super/saccos')->assertOk()->json('data'))->firstWhere('id', $sacco->id)['vehicles'];

        $this->assertSame(1, $vehicles());

        $this->makeVehicle($sacco, $world['owner'], $world['seat']);
        $this->assertSame(1, $vehicles());
        $this->assertNoBrandSharesTheEntry(SaccosController::COUNTS_BUCKET, ['sacco' => $sacco->id], $super);

        $loser = $this->makeSacco();
        $loser->forceFill(['claim_status' => 'directory'])->save();
        $this->makeVehicle($loser, $this->makeUser([], $loser), $world['seat']);
        $this->postJson("/api/v1/super/directory/{$loser->id}/merge", ['into_sacco_id' => $sacco->id])->assertOk();

        $this->assertSame(3, $vehicles());
    }

    #[Test]
    public function the_saccos_list_total_follows_a_directory_merge_at_once(): void
    {
        $into = $this->makeSacco();
        $loser = $this->makeSacco();
        $loser->forceFill(['claim_status' => 'directory'])->save();
        Sanctum::actingAs($this->superAdmin());
        $inactive = fn () => $this->getJson('/api/v1/super/saccos?status=0')->assertOk();
        $before = $inactive()->json('total');

        $this->postJson("/api/v1/super/directory/{$loser->id}/merge", ['into_sacco_id' => $into->id])->assertOk();

        $page = $inactive();
        $this->assertSame($before + 1, $page->json('total'));
        $this->assertCount($before + 1, $page->json('data'));
    }

    #[Test]
    public function staff_and_super_admins_never_share_the_counts_entry(): void
    {
        $sacco = $this->makeSacco();
        $super = $this->superAdmin();
        Sanctum::actingAs($super);
        $this->getJson('/api/v1/super/saccos')->assertOk();
        $superKey = ScopedCache::key(SaccosController::COUNTS_BUCKET, ['sacco' => $sacco->id]);
        $this->assertTrue(Cache::has($superKey));

        $staff = $this->makeUser();
        $staff->forceFill(['type' => UserType::Admin->value, 'sacco_id' => null])->save();
        $staff->assignRole(Roles::SAFETEK_STAFF);
        Auth::setUser($staff->fresh());
        PlatformConsole::enterAsStaff();

        $staffKey = ScopedCache::key(SaccosController::COUNTS_BUCKET, ['sacco' => $sacco->id]);
        $this->assertNotSame($superKey, $staffKey);
        $this->assertFalse(Cache::has($staffKey));
    }
}
