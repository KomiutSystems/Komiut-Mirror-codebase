<?php

declare(strict_types=1);

namespace Tests\Feature\Boda\Onboarding;

use App\Enums\Boda\ApplicationStatus;
use App\Enums\Boda\ItemState;
use App\Enums\UserType;
use App\Models\Boda\BodaApplication;
use App\Models\Boda\BodaApplicationItem;
use App\Services\Boda\Onboarding\Applications;
use App\Services\Boda\Onboarding\ApplicationView;
use App\Services\Boda\Onboarding\Hmac;
use App\Services\Boda\Onboarding\SessionEligibility;
use App\Support\Msisdn;
use App\Support\StaffCapability;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\Feature\Boda\BodaFixtures;
use Tests\Feature\Queues\QueueTestCase;

/** Shared onboarding pieces: Msisdn, applications and items, the applicant view, encrypted IDs, session eligibility. */
final class OnboardingFoundationTest extends QueueTestCase
{
    use BodaFixtures;

    private function apps(): Applications
    {
        return app(Applications::class);
    }

    #[Test]
    public function msisdn_normalises_localises_and_masks(): void
    {
        foreach (['0712345678', '254712345678', '+254 712 345 678', '712345678'] as $in) {
            $this->assertSame('254712345678', Msisdn::normalise($in), $in);
        }
        $this->assertSame('254110123456', Msisdn::normalise('0110123456'));
        $this->assertNull(Msisdn::normalise('0812345678'));
        $this->assertNull(Msisdn::normalise(null));
        $this->assertSame('0712345678', Msisdn::local('254712345678'));
        $this->assertSame('2547****678', Msisdn::mask('254712345678'));
        $this->assertSame(['254712345678', '+254712345678', '0712345678', '712345678'], Msisdn::storedForms('0712345678'));
    }

    #[Test]
    public function an_application_is_one_per_brand_and_phone_with_six_items(): void
    {
        $a = $this->apps()->firstOrCreate('testing', '0712345678');
        $b = $this->apps()->firstOrCreate('testing', '+254712345678');
        $c = $this->apps()->firstOrCreate('safiri', '0712345678');

        $this->assertSame($a->id, $b->id);
        $this->assertNotSame($a->id, $c->id);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', (string) $a->id);
        $this->assertSame(ApplicationStatus::Draft, $a->status);
        $this->assertSame('254712345678', $a->phone);
        $this->assertSame(6, BodaApplicationItem::where('application_id', $a->id)->count());
        $this->assertSame(['missing'], BodaApplicationItem::where('application_id', $a->id)->distinct()->pluck('state')->map(fn ($s) => $s->value)->all());

        // The unique index is what a lost race hits.
        $this->expectException(UniqueConstraintViolationException::class);
        BodaApplication::create(['brand' => 'testing', 'phone' => '254712345678']);
    }

    #[Test]
    public function the_applicant_view_is_ordered_localised_and_holds_no_secrets(): void
    {
        Storage::fake('boda_kyc');
        $a = $this->apps()->firstOrCreate('testing', '0712345678');
        $this->apps()->setPlateAndColour($a, ' kmfa123a ', 'red');
        $a->forceFill(['national_id' => '30123456', 'national_id_hmac' => Hmac::nationalId('30123456')])->save();
        $bike = $a->item('bike');
        $bike->forceFill(['file_path' => 'applications/x/y.bin', 'state' => 'in_review'])->save();
        $this->apps()->review($a->item('face'), ItemState::Fix, 'Face not clear', 'Uso hauonekani', 1);
        $this->apps()->review($a->item('id_front'), ItemState::Fix, 'Too dark', null, 1);

        $en = ApplicationView::forApplicant($a->fresh(), 'en');
        $sw = ApplicationView::forApplicant($a->fresh(), 'sw');

        $this->assertSame([
            'id', 'status', 'phone', 'plate', 'colour', 'items', 'ready_to_ride',
            'terms_accepted', 'safety_gear', 'terms_version', 'terms_url', 'accepted_terms_version',
        ], array_keys($en));
        $this->assertFalse($en['terms_accepted']);
        $this->assertFalse($en['safety_gear']);
        $this->assertNull($en['terms_version']);
        $this->assertNull($en['terms_url']);
        $this->assertNull($en['accepted_terms_version']);
        $this->assertSame('0712345678', $en['phone']);
        $this->assertSame('KMFA 123A', $en['plate']);
        $this->assertSame(['face', 'plate', 'bike', 'id_front', 'licence', 'insurance'], array_column($en['items'], 'key'));
        $this->assertSame(['key' => 'face', 'state' => 'fix', 'reason' => 'Face not clear'], $en['items'][0]);
        $this->assertSame(['key' => 'plate', 'state' => 'in_review'], $en['items'][1]);
        $this->assertSame('Uso hauonekani', $sw['items'][0]['reason']);
        $this->assertSame('Too dark', $sw['items'][3]['reason'], 'sw falls back to en');
        $this->assertFalse($en['ready_to_ride']);

        $json = json_encode([$en, $sw]);
        $this->assertStringNotContainsString('30123456', $json);
        $this->assertStringNotContainsString('applications/', $json);
        $this->assertStringNotContainsString('http', $json);

        $req = Request::create('/', 'GET', server: ['HTTP_ACCEPT_LANGUAGE' => 'sw-KE,sw;q=0.9,en;q=0.5']);
        $this->assertSame('sw', ApplicationView::localeFrom($req));
        $this->assertSame('en', ApplicationView::localeFrom(Request::create('/', 'GET', server: ['HTTP_ACCEPT_LANGUAGE' => 'fr'])));
    }

    #[Test]
    public function applicant_edits_move_item_states(): void
    {
        $this->assertSame(ItemState::InReview, Applications::stateAfterApplicantChange(ItemState::Missing));
        $this->assertSame(ItemState::Updated, Applications::stateAfterApplicantChange(ItemState::Fix));
        $this->assertSame(ItemState::InReview, Applications::stateAfterApplicantChange(ItemState::InReview));
        $this->assertSame(ItemState::Updated, Applications::stateAfterApplicantChange(ItemState::Updated));

        $a = $this->apps()->firstOrCreate('testing', '0712345678');
        $this->assertSame(['plate', 'colour', 'face', 'bike', 'id_front'], $this->apps()->missingForSubmit($a));
        $this->assertTrue($this->apps()->photoEditable($a, 'face'));
        $this->assertTrue($this->apps()->photoEditable($a, 'licence'));
        $this->assertFalse($this->apps()->photoEditable($a, 'plate'));

        $a->forceFill(['status' => 'needs_fix'])->save();
        $this->assertFalse($this->apps()->photoEditable($a->fresh(), 'face'), 'face is not in fix');
        $a->item('face')->forceFill(['state' => 'fix'])->save();
        $this->assertTrue($this->apps()->photoEditable($a->fresh(), 'face'));

        $a->forceFill(['status' => 'approved', 'licence_verified_at' => now()])->save();
        $this->assertFalse($this->apps()->photoEditable($a->fresh(), 'licence'));
        $this->assertTrue($this->apps()->photoEditable($a->fresh(), 'insurance'));
        $a->forceFill(['status' => 'rejected'])->save();
        $this->assertFalse($this->apps()->photoEditable($a->fresh(), 'insurance'));
    }

    #[Test]
    public function national_ids_are_encrypted_at_rest_and_one_active_rider_holds_an_id(): void
    {
        $hmac = Hmac::nationalId('30 123 456');
        $this->assertSame(hash_hmac('sha256', '30123456', (string) config('app.key')), $hmac);

        $rider = $this->makeRider(null, 'approved', ['national_id' => '30123456', 'national_id_hmac' => $hmac]);
        $raw = DB::table('boda_riders')->where('id', $rider->id)->value('national_id');
        $this->assertStringNotContainsString('30123456', (string) $raw);
        $this->assertSame('30123456', $rider->fresh()->national_id);

        // A rejected rider with the same ID does not block; a second active one does.
        $this->makeRider(null, 'rejected', ['national_id_hmac' => $hmac]);
        $this->expectException(UniqueConstraintViolationException::class);
        $this->makeRider(null, 'pending', ['national_id_hmac' => $hmac]);
    }

    #[Test]
    public function only_a_plain_active_passenger_is_session_eligible(): void
    {
        $e = app(SessionEligibility::class);

        $passenger = $this->makePassenger();
        $this->assertTrue($e->isEligible($passenger));
        $this->assertSame($passenger->id, $e->eligibleUserForPhone(Msisdn::local((string) $passenger->phone))?->id);

        // The role registration hands every app passenger is not staff capability.
        $passenger->assignRole(Role::findOrCreate(StaffCapability::PASSENGER_ROLE, 'web'));
        $this->assertTrue($e->isEligible($passenger->fresh()));
        $this->assertTrue(StaffCapability::has($passenger->fresh()), 'the SMS-reset rule is unchanged');

        $driver = $this->makePassenger();
        $driver->forceFill(['type' => UserType::Driver])->save();
        $this->assertSame('not_passenger', $e->ineligibleReason($driver));

        $staff = $this->makeUser(['View Boda']);
        $staff->forceFill(['type' => UserType::Passenger])->save();
        $this->assertSame('staff', $e->ineligibleReason($staff->fresh()));

        $admin = $this->makePassenger();
        $admin->assignRole(Role::findOrCreate('Sacco Admin', 'web'));
        $this->assertSame('staff', $e->ineligibleReason($admin->fresh()));

        $tied = $this->makePassenger();
        $tied->forceFill(['sacco_id' => $this->makeSacco()->id])->save();
        $this->assertSame('crew', $e->ineligibleReason($tied));

        $off = $this->makePassenger();
        $off->forceFill(['status' => false])->save();
        $this->assertSame('inactive', $e->ineligibleReason($off));

        $none = $e->lookup('0799999999');
        $this->assertNull($none->user);
        $this->assertTrue($none->eligible);

        $owner = $e->lookup((string) $staff->phone);
        $this->assertSame($staff->id, $owner->user?->id);
        $this->assertFalse($owner->eligible);
        $this->assertNull($e->eligibleUserForPhone((string) $staff->phone));
    }

    #[Test]
    public function the_phone_flag_marks_staff_and_crew_numbers(): void
    {
        $staff = $this->makeUser(['View Boda']);
        $a = $this->apps()->firstOrCreate('testing', (string) $staff->phone);
        $this->assertTrue($this->apps()->refreshPhoneFlag($a));
        $this->assertTrue($a->fresh()->flag('phone_is_staff_or_crew'));

        $b = $this->apps()->firstOrCreate('testing', '0799999999');
        $this->assertFalse($this->apps()->refreshPhoneFlag($b));
        $this->assertFalse($b->fresh()->flag('phone_is_staff_or_crew'));

        // Empty flags stay a JSON object.
        $this->assertSame('{}', DB::table('boda_applications')->where('id', $b->id)->value('flags'));
        $this->apps()->setFlag($a, 'phone_is_staff_or_crew', false);
        $this->assertSame('{}', DB::table('boda_applications')->where('id', $a->id)->value('flags'));
    }

    #[Test]
    public function one_number_in_two_shapes_is_ineligible_if_either_account_is(): void
    {
        $passenger = $this->makePassenger();
        $passenger->forceFill(['phone' => '0733333333'])->save();
        $staff = $this->makeUser(['View Boda']);
        $staff->forceFill(['phone' => '254733333333', 'type' => UserType::Passenger])->save();

        $owner = app(SessionEligibility::class)->lookup('+254 733 333 333');
        $this->assertFalse($owner->eligible);
        $this->assertSame($staff->id, $owner->user?->id);
        $this->assertSame('staff', $owner->reason);
    }
}
