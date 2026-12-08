<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Models\Boda\BodaSafetyContact;
use App\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

/** Emergency contacts: one list per user, under boda/passenger/contacts and boda/rider/contacts. */
final class SafetyContactsTest extends QueueTestCase
{
    use BodaFixtures;
    use SafetyFixtures;

    /** @return array<string, array{0: string}> */
    public static function sides(): array
    {
        return ['passenger' => ['passenger'], 'rider' => ['rider']];
    }

    private function base(string $side): string
    {
        return $side === 'rider' ? self::RIDER_API.'/contacts' : self::PASSENGER_API.'/passenger/contacts';
    }

    private function me(string $side): User
    {
        $user = $this->makePassenger();
        if ($side === 'rider') {
            $this->makeRider($user);
        }
        $this->actAsUser($user);

        return $user;
    }

    #[Test]
    #[DataProvider('sides')]
    public function contacts_are_added_listed_changed_and_removed(string $side): void
    {
        $this->me($side);
        $base = $this->base($side);

        $this->getJson($base)->assertOk()->assertExactJson(['contacts' => [], 'max' => 3]);

        $res = $this->postJson($base, ['name' => '  Mama ', 'phone' => '0712345678'])->assertStatus(201);
        $id = (int) $res->json('contact.id');
        $res->assertExactJson(['contact' => ['id' => $id, 'name' => 'Mama', 'phone' => '+254712345678']]);

        $this->getJson($base)->assertOk()->assertExactJson(['contacts' => [['id' => $id, 'name' => 'Mama', 'phone' => '+254712345678']], 'max' => 3]);

        $this->putJson("{$base}/{$id}", ['name' => 'Mum'])->assertOk()
            ->assertExactJson(['contact' => ['id' => $id, 'name' => 'Mum', 'phone' => '+254712345678']]);
        $this->putJson("{$base}/{$id}", ['phone' => '0112345678'])->assertOk()
            ->assertExactJson(['contact' => ['id' => $id, 'name' => 'Mum', 'phone' => '+254112345678']]);
        $this->putJson("{$base}/{$id}", [])->assertStatus(400);

        $this->deleteJson("{$base}/{$id}")->assertOk()->assertExactJson(['deleted' => true]);
        $this->deleteJson("{$base}/{$id}")->assertNotFound()->assertJsonPath('reason', 'not_found');
        $this->getJson($base)->assertOk()->assertJsonPath('contacts', []);
    }

    #[Test]
    public function every_kenyan_form_of_a_number_is_stored_the_same_and_anything_else_is_a_400(): void
    {
        $user = $this->me('passenger');
        $base = $this->base('passenger');

        foreach (['0712345678', '712345678', '254712345678', '+254 712 345 678'] as $i => $form) {
            BodaSafetyContact::where('user_id', $user->id)->delete();
            $this->postJson($base, ['name' => "N{$i}", 'phone' => $form])->assertStatus(201)->assertJsonPath('contact.phone', '+254712345678');
        }

        foreach (['0212345678', '12345', '+15551234567', 'not a phone'] as $bad) {
            $this->postJson($base, ['name' => 'X', 'phone' => $bad])->assertStatus(400)
                ->assertExactJson(['errors' => ['phone' => ['Enter a Kenyan mobile number.']]]);
        }
        $this->postJson($base, ['name' => str_repeat('a', 61), 'phone' => '0712345679'])->assertStatus(400)->assertJsonStructure(['errors' => ['name']]);
        $this->postJson($base, ['name' => '   ', 'phone' => '0712345679'])->assertStatus(400)->assertJsonStructure(['errors' => ['name']]);
    }

    #[Test]
    #[DataProvider('sides')]
    public function a_fourth_contact_and_a_duplicate_number_are_refused(string $side): void
    {
        $this->me($side);
        $base = $this->base($side);

        $first = (int) $this->postJson($base, ['name' => 'A', 'phone' => '0711000001'])->assertStatus(201)->json('contact.id');
        $second = (int) $this->postJson($base, ['name' => 'B', 'phone' => '0711000002'])->assertStatus(201)->json('contact.id');

        $this->postJson($base, ['name' => 'A again', 'phone' => '+254711000001'])->assertStatus(409)
            ->assertExactJson(['error' => 'That number is already one of your contacts.', 'reason' => 'contact_exists', 'contact_id' => $first]);
        $this->putJson("{$base}/{$second}", ['phone' => '0711000001'])->assertStatus(409)
            ->assertJsonPath('reason', 'contact_exists')->assertJsonPath('contact_id', $first);

        $this->postJson($base, ['name' => 'C', 'phone' => '0711000003'])->assertStatus(201);
        $this->postJson($base, ['name' => 'D', 'phone' => '0711000004'])->assertStatus(409)
            ->assertJsonPath('reason', 'contacts_full')->assertJsonPath('max', 3);
    }

    #[Test]
    #[DataProvider('sides')]
    public function someone_elses_contact_is_a_404(string $side): void
    {
        $other = $this->makePassenger();
        $theirs = $this->contact($other, 'Theirs', '254711000009');
        $this->me($side);
        $base = $this->base($side);

        $this->putJson("{$base}/{$theirs->id}", ['name' => 'Mine now'])->assertNotFound()->assertJsonPath('reason', 'not_found');
        $this->deleteJson("{$base}/{$theirs->id}")->assertNotFound()->assertJsonPath('reason', 'not_found');
        $this->assertSame('Theirs', $theirs->refresh()->name);
    }

    #[Test]
    public function the_rider_routes_need_a_rider_profile(): void
    {
        $this->actAsUser($this->makePassenger());
        $base = $this->base('rider');

        $this->getJson($base)->assertForbidden()->assertJsonPath('reason', 'not_a_rider');
        $this->postJson($base, ['name' => 'A', 'phone' => '0711000001'])->assertForbidden()->assertJsonPath('reason', 'not_a_rider');
        $this->putJson("{$base}/1", ['name' => 'A'])->assertForbidden()->assertJsonPath('reason', 'not_a_rider');
        $this->deleteJson("{$base}/1")->assertForbidden()->assertJsonPath('reason', 'not_a_rider');
        $this->assertSame(0, BodaSafetyContact::count());
    }

    #[Test]
    public function a_suspended_rider_still_manages_contacts_and_both_routes_share_one_list(): void
    {
        $user = $this->makePassenger();
        $this->makeRider($user, 'suspended');
        $this->actAsUser($user);

        $id = (int) $this->postJson($this->base('rider'), ['name' => 'Mama', 'phone' => '0711000001'])->assertStatus(201)->json('contact.id');
        $this->getJson($this->base('passenger'))->assertOk()->assertJsonPath('contacts.0.id', $id);
    }

    #[Test]
    public function a_retried_add_with_the_same_key_creates_one_contact_and_replays(): void
    {
        $user = $this->me('passenger');
        $base = $this->base('passenger');
        $headers = ['Idempotency-Key' => 'add-mama-1'];

        $first = $this->postJson($base, ['name' => 'Mama', 'phone' => '0711000001'], $headers)->assertStatus(201);
        $again = $this->postJson($base, ['name' => 'Mama', 'phone' => '0711000001'], $headers)->assertStatus(201)
            ->assertHeader('Idempotent-Replayed', 'true');

        $this->assertSame($first->json(), $again->json());
        $this->assertSame(1, BodaSafetyContact::where('user_id', $user->id)->count());
    }

    #[Test]
    public function deleting_the_account_removes_the_contacts(): void
    {
        $user = $this->me('passenger');
        $this->contact($user, 'Mama', '254711000001');
        $keep = $this->contact($this->makePassenger(), 'Other', '254711000002');

        $this->deleteJson('/api/v1/auth/account', ['phone' => $user->phone])->assertOk();

        $this->assertSame(0, BodaSafetyContact::where('user_id', $user->id)->count());
        $this->assertTrue(BodaSafetyContact::whereKey($keep->id)->exists());
    }
}
