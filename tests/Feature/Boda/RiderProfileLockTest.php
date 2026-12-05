<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Models\Crew;
use App\Models\Gender;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\Feature\Queues\QueueTestCase;

final class RiderProfileLockTest extends QueueTestCase
{
    use BodaFixtures;

    private const BASE = '/api/v1/auth/profile';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function profileAttributes(User $user): array
    {
        $attributes = $user->getAttributes();
        // Authentication may stamp activity after any response, including 409.
        unset($attributes['last_active_at']);

        return $attributes;
    }

    public static function riderStatuses(): array
    {
        return [['pending'], ['approved'], ['suspended'], ['rejected']];
    }

    #[Test]
    #[DataProvider('riderStatuses')]
    public function rider_records_lock_identity_regardless_of_status_or_request_brand(string $status): void
    {
        $rider = $this->makeRider(status: $status, attrs: ['brand' => 'another-brand']);
        $user = $rider->user;
        $original = $this->profileAttributes($user);
        Sanctum::actingAs($user);

        $this->postJson(self::BASE.'/update', ['firstname' => 'Changed'])
            ->assertStatus(409)
            ->assertExactJson(['error' => 'Rider identity changes require support.', 'reason' => 'rider_profile_locked']);

        $this->assertSame($original, $this->profileAttributes($user->fresh()));
    }

    public static function identityChanges(): array
    {
        return [
            'given name' => [['firstname' => 'Changed']],
            'family name' => [['lastname' => 'Changed']],
            'malformed given name' => [['firstname' => ['John']]],
            'malformed family name' => [['lastname' => ['Mwangi']]],
            'phone' => [['phone' => '0722111222']],
            'clear phone' => [['phone' => null]],
            'malformed phone' => [['phone' => ['0722111222']]],
        ];
    }

    #[Test]
    #[DataProvider('identityChanges')]
    public function every_generic_identity_change_is_refused_without_writing(array $change): void
    {
        $user = $this->makeRider()->user;
        $original = $this->profileAttributes($user);
        Sanctum::actingAs($user);

        $this->postJson(self::BASE.'/update', $change)
            ->assertStatus(409)->assertJsonPath('reason', 'rider_profile_locked');

        $this->assertSame($original, $this->profileAttributes($user->fresh()));
    }

    #[Test]
    public function a_refused_phone_change_does_not_release_a_dormant_passenger_or_write_an_audit(): void
    {
        $holder = $this->makePassenger();
        $holder->forceFill(['phone' => '0722111222', 'provider' => null, 'provider_id' => null])->save();
        $user = $this->makeRider()->user;
        $original = $this->profileAttributes($user);
        Sanctum::actingAs($user);

        $this->postJson(self::BASE.'/update', ['phone' => '+254722111222'])
            ->assertStatus(409)->assertJsonPath('reason', 'rider_profile_locked');

        $this->assertSame('0722111222', $holder->fresh()->phone);
        $this->assertSame($original, $this->profileAttributes($user->fresh()));
        $this->assertDatabaseMissing('audit_logs', ['action' => 'passenger.phone_released']);
    }

    public static function unchangedPhones(): array
    {
        return [
            'local stored' => ['0712345678', '+254712345678'],
            'legacy stored' => ['254712345678', '0712345678'],
            'null stored' => [null, null],
        ];
    }

    #[Test]
    #[DataProvider('unchangedPhones')]
    public function unchanged_identity_is_a_no_op_including_equivalent_phone_spelling(?string $stored, ?string $sent): void
    {
        $user = $this->makeRider()->user;
        $user->forceFill(['phone' => $stored])->save();
        $original = $this->profileAttributes($user);
        Sanctum::actingAs($user);

        $this->postJson(self::BASE.'/update', [
            'firstname' => $user->firstname, 'lastname' => $user->lastname, 'phone' => $sent,
        ])->assertOk()->assertExactJson([
            'success' => 'Profile updated',
            'user' => $user->only(['id', 'firstname', 'lastname', 'email', 'phone']),
        ]);

        $this->assertSame($original, $this->profileAttributes($user->fresh()));
        $this->assertDatabaseMissing('audit_logs', ['action' => 'passenger.phone_released']);
    }

    #[Test]
    public function an_equivalent_legacy_phone_does_not_release_another_canonical_holder(): void
    {
        $holder = $this->makePassenger();
        $holder->forceFill(['phone' => '0712345678'])->save();
        $user = $this->makeRider()->user;
        $user->forceFill(['phone' => '254712345678'])->save();
        Sanctum::actingAs($user);

        $this->postJson(self::BASE.'/update', ['phone' => '+254712345678'])->assertOk();

        $this->assertSame('0712345678', $holder->fresh()->phone);
        $this->assertSame('254712345678', $user->fresh()->phone);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'passenger.phone_released']);
    }

    public static function boundaryWhitespaceNames(): array
    {
        return [
            'given name trailing space' => [['firstname' => 'John ', 'lastname' => 'Mwangi']],
            'family name boundary whitespace' => [['firstname' => 'John', 'lastname' => ' Mwangi ']],
        ];
    }

    #[Test]
    #[DataProvider('boundaryWhitespaceNames')]
    public function trimmed_resubmissions_preserve_reviewed_names_in_the_update_endpoint(array $names): void
    {
        $user = $this->makeRider()->user;
        $user->forceFill($names)->save();
        $original = $this->profileAttributes($user->fresh());
        Sanctum::actingAs($user);

        $this->postJson(self::BASE.'/update', array_map('trim', $names))
            ->assertOk()->assertExactJson([
                'success' => 'Profile updated',
                'user' => $user->only(['id', 'firstname', 'lastname', 'email', 'phone']),
            ]);

        $this->assertSame($original, $this->profileAttributes($user->fresh()));
        $this->assertDatabaseMissing('audit_logs', ['action' => 'passenger.phone_released']);
    }

    #[Test]
    #[DataProvider('boundaryWhitespaceNames')]
    public function trimmed_resubmissions_allow_other_edits_without_rewriting_reviewed_names(array $names): void
    {
        $female = Gender::firstOrCreate(['name' => 'Female'], ['status' => true]);
        $user = $this->makeRider()->user;
        $user->forceFill($names)->save();
        $originalPhone = $user->phone;
        Sanctum::actingAs($user);

        $this->postJson(self::BASE.'/edit', array_replace($this->legacyBody($user), array_map('trim', $names)))
            ->assertOk()->assertExactJson(['success' => 'Profile Update successfully!']);

        $fresh = $user->fresh();
        $this->assertSame('1992-02-02', $fresh->dob);
        $this->assertSame((int) $female->id, (int) $fresh->gender_id);
        $this->assertSame($names['firstname'], $fresh->firstname);
        $this->assertSame($names['lastname'], $fresh->lastname);
        $this->assertSame($originalPhone, $fresh->phone);
    }

    public static function internalWhitespaceChanges(): array
    {
        return [
            'update given name' => ['update', 'firstname'],
            'update family name' => ['update', 'lastname'],
            'edit given name' => ['edit', 'firstname'],
            'edit family name' => ['edit', 'lastname'],
        ];
    }

    #[Test]
    public function null_resubmissions_of_empty_reviewed_names_are_no_ops(): void
    {
        $user = $this->makeRider()->user;
        $user->forceFill(['firstname' => '', 'lastname' => ''])->save();
        $original = $this->profileAttributes($user->fresh());
        Sanctum::actingAs($user);

        $this->postJson(self::BASE.'/update', ['firstname' => null, 'lastname' => null])
            ->assertOk()->assertJsonPath('user.firstname', '')->assertJsonPath('user.lastname', '');

        $this->assertSame($original, $this->profileAttributes($user->fresh()));
    }

    #[Test]
    #[DataProvider('internalWhitespaceChanges')]
    public function internal_name_whitespace_is_still_an_identity_change(string $endpoint, string $field): void
    {
        $user = $this->makeRider()->user;
        $user->forceFill([$field => 'John Paul'])->save();
        $original = $this->profileAttributes($user->fresh());
        Sanctum::actingAs($user);
        $body = $endpoint === 'edit' ? $this->legacyBody($user) : [];
        $body[$field] = 'John  Paul';

        $this->postJson(self::BASE.'/'.$endpoint, $body)
            ->assertStatus(409)->assertJsonPath('reason', 'rider_profile_locked');

        $this->assertSame($original, $this->profileAttributes($user->fresh()));
    }

    #[Test]
    public function the_generic_user_role_does_not_lock_a_passenger_profile(): void
    {
        $user = $this->makePassenger();
        $user->assignRole(Role::findOrCreate('User', 'web'));
        Sanctum::actingAs($user);

        $this->postJson(self::BASE.'/update', ['firstname' => 'Changed', 'phone' => '0722111222'])
            ->assertOk()->assertJsonPath('user.firstname', 'Changed')->assertJsonPath('user.phone', '0722111222');
    }

    private function legacyBody(User $user): array
    {
        return [
            'id' => $user->id, 'crew_id' => 0,
            'firstname' => $user->firstname, 'lastname' => $user->lastname,
            'dob' => '1992-02-02', 'gender' => 'Female',
        ];
    }

    public static function legacyIdentityChanges(): array
    {
        return [
            'given name' => [['firstname' => 'Changed']],
            'family name' => [['lastname' => 'Changed']],
            'phone' => [['phone' => '0722111222']],
        ];
    }

    #[Test]
    #[DataProvider('legacyIdentityChanges')]
    public function legacy_edits_cannot_bypass_the_lock_or_partially_change_other_fields(array $change): void
    {
        $user = $this->makeRider()->user;
        $original = $this->profileAttributes($user);
        Sanctum::actingAs($user);

        $this->postJson(self::BASE.'/edit', array_replace($this->legacyBody($user), $change))
            ->assertStatus(409)->assertJsonPath('reason', 'rider_profile_locked');

        $this->assertSame($original, $this->profileAttributes($user->fresh()));
    }

    #[Test]
    public function riders_can_change_unrelated_authorized_profile_fields_with_unchanged_identity(): void
    {
        $female = Gender::firstOrCreate(['name' => 'Female'], ['status' => true]);
        $user = $this->makeRider()->user;
        $originalName = $user->firstname;
        $originalPhone = $user->phone;
        Sanctum::actingAs($user);

        $this->postJson(self::BASE.'/edit', $this->legacyBody($user) + ['phone' => $originalPhone])
            ->assertOk()->assertExactJson(['success' => 'Profile Update successfully!']);

        $fresh = $user->fresh();
        $this->assertSame('1992-02-02', $fresh->dob);
        $this->assertSame((int) $female->id, (int) $fresh->gender_id);
        $this->assertSame($originalName, $fresh->firstname);
        $this->assertSame($originalPhone, $fresh->phone);
    }

    private function crewFor(User $user): Crew
    {
        $n = $this->nextSequence();

        return Crew::create([
            'firstname' => 'Original', 'lastname' => 'Crew', 'phone' => '254711'.str_pad((string) $n, 6, '0', STR_PAD_LEFT),
            'id_number' => '10000'.$n, 'badge_number' => 'B-'.$n, 'password' => 'password',
            'user_id' => $user->id, 'created_by' => $user->id, 'status' => true,
        ]);
    }

    #[Test]
    public function a_riders_separate_owned_crew_record_remains_editable_without_changing_rider_identity(): void
    {
        $user = $this->makeRider()->user;
        $original = $this->profileAttributes($user);
        $crew = $this->crewFor($user);
        Sanctum::actingAs($user);

        $this->postJson(self::BASE.'/edit', [
            'id' => 0, 'crew_id' => $crew->id, 'firstname' => 'Changed', 'lastname' => 'Crew',
        ])->assertOk();

        $this->assertSame('Changed', $crew->fresh()->firstname);
        $this->assertSame($original, $this->profileAttributes($user->fresh()));
    }

    #[Test]
    public function a_rider_still_cannot_edit_another_accounts_crew(): void
    {
        $user = $this->makeRider()->user;
        $crew = $this->crewFor($this->makePassenger());
        Sanctum::actingAs($user);

        $this->postJson(self::BASE.'/edit', [
            'id' => 0, 'crew_id' => $crew->id, 'firstname' => 'Changed', 'lastname' => 'Crew',
        ])->assertStatus(401);

        $this->assertSame('Original', $crew->fresh()->firstname);
    }

    private function isolatePublicImages(): string
    {
        $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'boda-profile-'.bin2hex(random_bytes(8));
        File::makeDirectory($root.DIRECTORY_SEPARATOR.'images'.DIRECTORY_SEPARATOR.'profiles', 0755, true);
        $this->app->usePublicPath($root);
        $this->beforeApplicationDestroyed(static fn () => File::deleteDirectory($root));

        return $root.DIRECTORY_SEPARATOR.'images'.DIRECTORY_SEPARATOR.'profiles';
    }

    #[Test]
    public function rider_picture_upload_is_refused_before_validation_or_old_file_deletion(): void
    {
        $directory = $this->isolatePublicImages();
        $user = $this->makeRider(status: 'suspended', attrs: ['brand' => 'another-brand'])->user;
        $user->forceFill(['image' => 'reviewed.jpg'])->save();
        file_put_contents($directory.DIRECTORY_SEPARATOR.'reviewed.jpg', 'reviewed image bytes');
        Sanctum::actingAs($user);

        $this->postJson(self::BASE.'/upload_picture', [])
            ->assertStatus(409)->assertJsonPath('reason', 'rider_profile_locked');
        $this->post(self::BASE.'/upload_picture', ['image' => UploadedFile::fake()->image('replacement.jpg')])
            ->assertStatus(409)->assertExactJson(['error' => 'Rider photo changes require review.', 'reason' => 'rider_profile_locked']);

        $this->assertSame('reviewed image bytes', file_get_contents($directory.DIRECTORY_SEPARATOR.'reviewed.jpg'));
        $this->assertSame('reviewed.jpg', $user->fresh()->image);
        $this->assertCount(1, File::files($directory));
    }

    #[Test]
    public function passenger_picture_upload_keeps_its_existing_success_shape_and_file_behavior(): void
    {
        $directory = $this->isolatePublicImages();
        $user = $this->makePassenger();
        $user->forceFill(['image' => 'old.jpg'])->save();
        file_put_contents($directory.DIRECTORY_SEPARATOR.'old.jpg', 'old image bytes');
        Sanctum::actingAs($user);

        $image = $user->id.'.jpg';
        $this->post(self::BASE.'/upload_picture', ['image' => UploadedFile::fake()->image('replacement.jpg')])
            ->assertOk()->assertExactJson(['success' => 'Profile Picture updated successfully!', 'image' => $image]);

        $this->assertFileDoesNotExist($directory.DIRECTORY_SEPARATOR.'old.jpg');
        $this->assertFileExists($directory.DIRECTORY_SEPARATOR.$image);
        $this->assertSame($image, $user->fresh()->image);
    }

    public static function profileEndpoints(): array
    {
        return [['update'], ['edit'], ['upload_picture']];
    }

    #[Test]
    #[DataProvider('profileEndpoints')]
    public function profile_mutations_still_require_authentication(string $endpoint): void
    {
        $this->postJson(self::BASE.'/'.$endpoint, [])->assertUnauthorized();
    }
}
