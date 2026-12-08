<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Enums\UserType;
use App\Models\AuditLog;
use App\Models\Boda\BodaRideSos;
use App\Models\PlatformNotification;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

/** The SOS queue under /api/v1/super/boda/sos. */
final class SuperBodaSosTest extends QueueTestCase
{
    use BodaFixtures;
    use SafetyFixtures;

    private const BASE = '/api/v1/super/boda/sos';

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeSms();
    }

    /** @param  list<string>  $permissions */
    private function admin(array $permissions): User
    {
        $user = $this->makeUser($permissions);
        $user->forceFill(['type' => UserType::Superadmin])->save();
        Sanctum::actingAs($user);

        return $user;
    }

    /** A passenger SOS on an in-progress ride: [sos id, passenger, rider]. */
    private function raised(): array
    {
        [$passenger, $rider, $ride] = $this->world('in_progress');
        $this->contact($passenger, 'Mama', '254711000001');
        $this->actAsUser($passenger);
        $this->postJson(self::PASSENGER_API."/rides/{$ride->id}/share")->assertOk();
        $id = (int) $this->postJson(self::PASSENGER_API."/rides/{$ride->id}/sos", ['latitude' => -1.28, 'longitude' => 36.82, 'accuracy' => 15])
            ->assertOk()->json('sos.id');

        return [$id, $passenger, $rider, $ride];
    }

    #[Test]
    public function view_boda_lists_manage_boda_resolves_and_others_are_forbidden(): void
    {
        [$id] = $this->raised();

        $this->admin([]);
        $this->getJson(self::BASE)->assertForbidden();
        $this->postJson(self::BASE."/{$id}/resolve")->assertForbidden();

        Sanctum::actingAs($this->makeUser(['View Boda', 'Manage Boda']));
        $this->getJson(self::BASE)->assertForbidden();

        $this->admin(['View Boda']);
        $this->getJson(self::BASE)->assertOk()->assertJsonPath('sos.0.id', $id);
        $this->postJson(self::BASE."/{$id}/resolve")->assertForbidden();
        $this->assertSame('open', BodaRideSos::findOrFail($id)->status);

        $this->admin(['View Boda', 'Manage Boda']);
        $this->postJson(self::BASE."/{$id}/resolve")->assertOk()->assertJsonPath('sos.status', 'resolved');
        $this->postJson(self::BASE.'/999999/resolve')->assertNotFound()
            ->assertExactJson(['error' => 'That SOS was not found.', 'reason' => 'not_found']);
    }

    #[Test]
    public function the_queue_lists_open_resolved_or_all_with_the_location_and_both_people(): void
    {
        [$id, $passenger, $rider, $ride] = $this->raised();
        [$other] = $this->raised();
        BodaRideSos::whereKey($other)->update(['status' => 'resolved', 'resolved_at' => now()]);
        $this->admin(['View Boda']);

        $open = $this->getJson(self::BASE)->assertOk();
        $open->assertJsonPath('total', 1)->assertJsonPath('per_page', 20)->assertJsonPath('current_page', 1)->assertJsonPath('last_page', 1);
        $sos = BodaRideSos::findOrFail($id);
        $this->assertSame([
            'id' => $id,
            'brand' => 'testing',
            'ride_id' => (int) $ride->id,
            'ride_status' => 'in_progress',
            'side' => 'passenger',
            'status' => 'open',
            'raised_count' => 1,
            'location' => ['lat' => -1.28, 'lng' => 36.82, 'accuracy' => 15],
            'raised_by' => ['id' => (int) $passenger->id, 'name' => $passenger->firstname.' User', 'phone' => $passenger->phone],
            'rider' => ['id' => (int) $rider->id, 'plate' => $rider->plate, 'user' => [
                'id' => (int) $rider->user_id, 'name' => $rider->user->firstname.' User', 'phone' => $rider->user->phone,
            ]],
            'share_live' => true,
            'created_at' => $sos->created_at->toIso8601String(),
            'last_raised_at' => $sos->last_raised_at->toIso8601String(),
            'resolved_at' => null,
            'resolved_by' => null,
            'resolution_note' => null,
        ], $open->json('sos.0'));

        $this->getJson(self::BASE.'?status=resolved')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('sos.0.id', $other);
        $this->getJson(self::BASE.'?status=all')->assertOk()->assertJsonPath('total', 2);
        $this->getJson(self::BASE.'?status=all&brand=komiut')->assertOk()->assertJsonPath('total', 0);
        $this->getJson(self::BASE.'?status=closed')->assertStatus(400);
    }

    #[Test]
    public function resolving_is_idempotent_audited_and_closes_the_console_alert(): void
    {
        [$id] = $this->raised();
        $admin = $this->admin(['View Boda', 'Manage Boda']);
        $alert = PlatformNotification::where('event', 'boda.sos')->sole();
        $this->assertNull($alert->resolved_at);

        $this->postJson(self::BASE."/{$id}/resolve", ['note' => str_repeat('x', 501)])->assertStatus(400);
        $res = $this->postJson(self::BASE."/{$id}/resolve", ['note' => 'Called the passenger, all well'])->assertOk();
        $res->assertJsonPath('sos.status', 'resolved')->assertJsonPath('sos.resolved_by', $admin->id)
            ->assertJsonPath('sos.resolution_note', 'Called the passenger, all well')
            ->assertJsonPath('sos.resolved_at', now()->toIso8601String());

        $alert->refresh();
        $this->assertNotNull($alert->resolved_at);
        $this->assertSame((int) $admin->id, (int) $alert->resolved_by);

        $again = $this->postJson(self::BASE."/{$id}/resolve", ['note' => 'Another note'])->assertOk();
        $this->assertSame($res->json(), $again->json());

        $audit = AuditLog::where('action', 'boda.sos.resolved')->sole();
        $this->assertSame(['boda_sos', (string) $id, 'testing'], [$audit->subject_type, $audit->subject_id, $audit->brand]);
    }
}
