<?php

declare(strict_types=1);

namespace Tests\Feature\Super;

use App\Enums\UserType;
use App\Models\User;
use Illuminate\Support\Facades\Context;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Queues\QueueTestCase;

/**
 * Every console list moved off ->paginate() onto PaginatesResults::pageOf().
 * The envelopes the dashboard reads must not change by a single key.
 */
final class ConsoleListEnvelopeTest extends QueueTestCase
{
    private const SLIM = ['current_page', 'data', 'last_page', 'per_page', 'total'];

    private const FEED = ['count', 'hasNextPage', 'items', 'pageNumber', 'pageSize', 'totalCount', 'totalPages'];

    protected function tearDown(): void
    {
        Context::flush();
        parent::tearDown();
    }

    private function superAdmin(): User
    {
        $user = $this->makeUser();
        $user->forceFill(['type' => UserType::Superadmin])->save();
        foreach (['View Platform Notifications', 'View Platform Logs', 'View Termini Saccos'] as $name) {
            Permission::findOrCreate($name, 'web');
            $user->givePermissionTo($name);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    /** @return array<string, array{0:string, 1:list<string>, 2?:string}> */
    public static function lists(): array
    {
        $notifications = [...self::FEED, 'unreadCount'];
        sort($notifications);

        return [
            'access/audit' => ['/api/v1/super/access/audit', self::FEED, 'message'],
            'directory' => ['/api/v1/super/directory', self::SLIM],
            'logs/http' => ['/api/v1/super/logs/http', self::FEED, 'message'],
            'logs/application' => ['/api/v1/super/logs/application', self::FEED, 'message'],
            'money/logs' => ['/api/v1/super/money/logs', self::FEED, 'message'],
            'payments settled' => ['/api/v1/super/payments', self::SLIM],
            'payments unreconciled' => ['/api/v1/super/payments?status=unreconciled', self::SLIM],
            'payments pending' => ['/api/v1/super/payments?status=pending', self::SLIM],
            'payments failed' => ['/api/v1/super/payments?status=failed', self::SLIM],
            'tills/changes' => ['/api/v1/super/tills/changes', self::SLIM],
            'notifications' => ['/api/v1/super/notifications', $notifications, 'message'],
            'reference' => ['/api/v1/super/reference/genders', self::SLIM],
            'routes' => ['/api/v1/super/routes', self::SLIM],
            'termini' => ['/api/v1/super/termini', self::SLIM],
            'saccos' => ['/api/v1/super/saccos', self::SLIM],
            'saccos/{id}/termini' => ['/api/v1/super/saccos/{sacco}/termini', self::SLIM],
            'tenant/review-queue' => ['/api/v1/super/tenant/review-queue', self::FEED, 'message'],
            'tenant/audit' => ['/api/v1/super/tenant/audit', self::FEED, 'message'],
            'users' => ['/api/v1/super/users', [...self::SLIM, 'summary']],
            'vehicles' => ['/api/v1/super/vehicles', self::SLIM],
        ];
    }

    #[Test]
    #[DataProvider('lists')]
    public function the_envelope_keeps_every_key(string $uri, array $keys, ?string $wrapper = null): void
    {
        Context::add('brand', 'testing');
        $world = $this->makeWorld();
        Sanctum::actingAs($this->superAdmin());

        $body = $this->getJson(str_replace('{sacco}', (string) $world['sacco']->id, $uri))->assertOk()->json();
        $envelope = $wrapper === null ? $body : $body[$wrapper];

        $actual = array_keys($envelope);
        sort($actual);
        sort($keys);
        $this->assertSame($keys, $actual);
    }

    #[Test]
    public function total_and_last_page_still_describe_the_whole_set(): void
    {
        Context::add('brand', 'testing');
        $this->makeSacco();
        $this->makeSacco();
        $this->makeSacco();
        Sanctum::actingAs($this->superAdmin());

        $page = $this->getJson('/api/v1/super/saccos?per_page=1&page=2')->assertOk()->json();

        $this->assertGreaterThanOrEqual(3, $page['total']);
        $this->assertSame($page['total'], $page['last_page']);
        $this->assertSame(2, $page['current_page']);
        $this->assertSame(1, $page['per_page']);
        $this->assertCount(1, $page['data']);
    }

    #[Test]
    public function a_zero_page_size_is_clamped_rather_than_dividing_by_zero(): void
    {
        Context::add('brand', 'testing');
        $this->makeSacco();
        Sanctum::actingAs($this->superAdmin());

        $page = $this->getJson('/api/v1/super/saccos?per_page=0')->assertOk()->json();

        $this->assertSame(1, $page['per_page']);
    }
}
