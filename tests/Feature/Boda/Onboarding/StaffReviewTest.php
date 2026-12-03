<?php

declare(strict_types=1);

namespace Tests\Feature\Boda\Onboarding;

use App\Enums\Boda\ApplicationStatus;
use App\Enums\Boda\ItemState;
use App\Enums\Boda\RiderStatus;
use App\Enums\UserType;
use App\Models\AuditLog;
use App\Models\Boda\BodaApplication;
use App\Models\Boda\BodaRider;
use App\Models\User;
use App\Notifications\PlatformNotification;
use App\Services\Boda\Onboarding\ApplicationView;
use App\Services\Boda\Onboarding\Hmac;
use App\Services\Boda\Onboarding\SessionEligibility;
use App\Services\Notifications\SmsSender;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Boda\BodaFixtures;
use Tests\Feature\Queues\QueueTestCase;

/** Staff review of rider applications under /api/v1/super/boda/applications (spec §9-10). */
final class StaffReviewTest extends QueueTestCase
{
    use BodaFixtures;
    use StaffReviewFixtures;

    private const BASE = '/api/v1/super/boda/applications';

    private const SMS = 'Your Testing rider application has been updated. Open the app to see it.';

    /** @var list<array{0: string, 1: string}> */
    private array $sms = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpStaffReview();
        Notification::fake();
        $this->sms = [];
        $this->mock(SmsSender::class, function ($m): void {
            $m->shouldReceive('send')->andReturnUsing(function (?string $phone, string $message): bool {
                $this->sms[] = [(string) $phone, $message];

                return true;
            });
        });
    }

    private function url(BodaApplication $a, string $suffix = ''): string
    {
        return self::BASE.'/'.$a->id.$suffix;
    }

    private function audits(BodaApplication $a, string $action)
    {
        return AuditLog::where('subject_type', 'boda_application')->where('subject_id', (string) $a->id)->where('action', $action)->get();
    }

    // ---- access ---------------------------------------------------------

    #[Test]
    public function every_route_needs_review_boda(): void
    {
        $a = $this->submitted();
        $this->actAsStaff(['View Boda', 'Manage Boda']);

        $this->getJson(self::BASE)->assertForbidden();
        $this->getJson($this->url($a))->assertForbidden();
        $this->postJson($this->url($a, '/items/face'), ['state' => 'ok'])->assertForbidden();
        $this->putJson($this->url($a, '/identity'), ['national_id' => '30123456', 'id_name' => 'Jane Doe'])->assertForbidden();
        $this->putJson($this->url($a, '/documents'), ['insurer' => 'Jubilee'])->assertForbidden();
        $this->postJson($this->url($a, '/verify-documents'), ['licence' => true])->assertForbidden();
        $this->postJson($this->url($a, '/decision'), ['decision' => 'reject', 'reason' => 'x'])->assertForbidden();

        $this->assertSame(ItemState::InReview, $a->fresh('items')->item('face')->state);
        $this->assertSame(ApplicationStatus::UnderReview, $a->fresh()->status);
    }

    #[Test]
    public function a_non_console_user_holding_review_boda_is_forbidden(): void
    {
        $a = $this->submitted();
        $user = $this->makeUser(['Review Boda']);
        Sanctum::actingAs($user);

        $this->getJson($this->url($a))->assertForbidden();
    }

    #[Test]
    public function a_bad_uuid_is_a_404_not_a_database_error(): void
    {
        $this->actAsStaff();

        $this->getJson(self::BASE.'/not-a-uuid')->assertNotFound();
        $this->getJson(self::BASE.'/9f0c1d2e-0000-4000-8000-000000000000')->assertNotFound()->assertJsonPath('reason', 'not_found');
        $this->postJson(self::BASE.'/9f0c1d2e-0000-4000-8000-000000000000/decision', ['decision' => 'reject', 'reason' => 'x'])
            ->assertNotFound()->assertJsonPath('reason', 'not_found');
    }

    // ---- list and detail ------------------------------------------------

    #[Test]
    public function the_list_filters_by_status_and_finds_by_phone_or_plate(): void
    {
        $a = $this->submitted('0712345678', 'KMFA 123A');
        $b = $this->submitted('0722000111', 'KMGB 456C');
        $draft = $this->apps()->firstOrCreate('testing', '0733000222');
        $this->actAsStaff();

        $res = $this->getJson(self::BASE.'?status=under_review')->assertOk();
        $this->assertEqualsCanonicalizing([$a->id, $b->id], array_column($res->json('applications'), 'id'));
        $this->assertSame(2, $res->json('total'));

        $row = collect($this->getJson(self::BASE.'?q=%2B254712345678')->assertOk()->json('applications'));
        $this->assertSame([$a->id], $row->pluck('id')->all());
        $this->assertSame('0712345678', $row[0]['phone']);
        $this->assertSame('KMFA 123A', $row[0]['plate']);
        $this->assertSame(['face', 'plate', 'bike', 'id_front', 'licence', 'insurance'], array_column($row[0]['items'], 'key'));
        $this->assertSame('in_review', $row[0]['items'][0]['state']);
        $this->assertArrayHasKey('flags', $row[0]);
        $this->assertArrayNotHasKey('national_id', $row[0]);

        $this->assertSame([$b->id], array_column($this->getJson(self::BASE.'?q=kmgb456c')->json('applications'), 'id'));
        $this->assertSame([$draft->id], array_column($this->getJson(self::BASE.'?status=draft')->json('applications'), 'id'));
        $this->getJson(self::BASE.'?status=bogus')->assertStatus(400)->assertJsonStructure(['errors' => ['status']]);
    }

    #[Test]
    public function the_detail_has_signed_relative_image_urls_the_id_number_and_the_history(): void
    {
        $a = $this->submitted(photos: ['face', 'bike', 'id_front']);
        $staff = $this->actAsStaff();
        $this->putJson($this->url($a, '/identity'), ['national_id' => '30 123 456', 'id_name' => 'Jane  Wanjiru'])->assertOk();

        $app = $this->getJson($this->url($a))->assertOk()->json('application');

        $items = collect($app['items'])->keyBy('key');
        $face = (string) $items['face']['image_url'];
        $this->assertStringStartsWith('/api/boda-kyc/'.$a->id.'/face?', $face);
        $this->assertStringContainsString('staff='.$staff->id, $face);
        $this->assertStringContainsString('signature=', $face);
        $this->assertStringContainsString('expires=', $face);
        $this->assertNull($items['plate']['image_url']);
        $this->assertNull($items['licence']['image_url']);
        $this->assertSame('30123456', $app['identity']['national_id']);
        $this->assertSame('Jane Wanjiru', $app['identity']['id_name']);
        $this->assertSame('boda.application.identity_set', $app['history'][0]['action']);
        $this->assertSame((int) $staff->id, $app['history'][0]['actor_id']);
        // The ID number is encrypted at rest and never in the audit.
        $raw = DB::table('boda_applications')->where('id', $a->id)->value('national_id');
        $this->assertStringNotContainsString('30123456', (string) $raw);
        $this->assertStringNotContainsString('30123456', json_encode(AuditLog::all()->toArray()));
    }

    // ---- items ------------------------------------------------------------

    #[Test]
    public function item_verdicts_carry_reasons_in_both_languages_and_are_audited(): void
    {
        $a = $this->submitted();
        $staff = $this->actAsStaff();

        $this->postJson($this->url($a, '/items/face'), ['state' => 'fix'])->assertStatus(400)->assertJsonStructure(['errors' => ['reason_en']]);
        $this->postJson($this->url($a, '/items/face'), ['state' => 'maybe'])->assertStatus(400);
        $this->postJson($this->url($a, '/items/nose'), ['state' => 'ok'])->assertNotFound();

        $res = $this->postJson($this->url($a, '/items/face'), [
            'state' => 'fix', 'reason_en' => 'Your face is not clear.', 'reason_sw' => 'Uso wako hauonekani.',
        ])->assertOk();
        $face = collect($res->json('application.items'))->firstWhere('key', 'face');
        $this->assertSame('fix', $face['state']);
        $this->assertSame('Your face is not clear.', $face['reason_en']);
        $this->assertSame((int) $staff->id, $face['reviewed_by']);

        $this->postJson($this->url($a, '/items/bike'), ['state' => 'fix', 'reason_en' => 'Show the whole bike.'])->assertOk();
        $this->postJson($this->url($a, '/items/plate'), ['state' => 'ok'])->assertOk();

        $fresh = $a->fresh('items');
        $sw = collect(ApplicationView::forApplicant($fresh, 'sw')['items'])->keyBy('key');
        $en = collect(ApplicationView::forApplicant($fresh, 'en')['items'])->keyBy('key');
        $this->assertSame('Uso wako hauonekani.', $sw['face']['reason']);
        $this->assertSame('Your face is not clear.', $en['face']['reason']);
        $this->assertSame('Show the whole bike.', $sw['bike']['reason']); // no Swahili: English
        $this->assertSame('ok', $en['plate']['state']);
        $this->assertArrayNotHasKey('reason', $en['plate']);

        $log = $this->audits($a, 'boda.application.item_reviewed')->first();
        $this->assertSame((string) $staff->id, $log->actor_id);
        $this->assertSame('testing', $log->brand);
        $this->assertSame(['item' => 'face', 'before' => 'in_review', 'after' => 'fix', 'reason' => 'Your face is not clear.'], array_intersect_key($log->data, array_flip(['item', 'before', 'after', 'reason'])));
        $this->assertSame((int) $staff->id, $log->data['staff_id']);

        // ok clears the reasons.
        $this->postJson($this->url($a, '/items/face'), ['state' => 'ok'])->assertOk();
        $this->assertNull($a->fresh('items')->item('face')->reason_en);
    }

    #[Test]
    public function an_item_with_nothing_sent_cannot_be_ok_and_a_draft_or_decided_application_is_closed(): void
    {
        $a = $this->submitted(photos: ['face', 'bike', 'id_front']);
        $this->actAsStaff();

        $this->postJson($this->url($a, '/items/licence'), ['state' => 'ok'])->assertStatus(422)->assertJsonPath('reason', 'nothing_to_review');
        $this->postJson($this->url($a, '/items/licence'), ['state' => 'fix', 'reason_en' => 'Upload your licence.'])->assertOk();

        $draft = $this->apps()->firstOrCreate('testing', '0733000222');
        $this->postJson($this->url($draft, '/items/face'), ['state' => 'fix', 'reason_en' => 'x'])
            ->assertStatus(409)->assertJsonPath('reason', 'invalid_status')->assertJsonPath('status', 'draft');

        // Approved: only the documents stay open.
        $a->forceFill(['status' => ApplicationStatus::Approved])->save();
        $this->postJson($this->url($a, '/items/face'), ['state' => 'ok'])->assertStatus(409);
        $this->postJson($this->url($a, '/items/insurance'), ['state' => 'fix', 'reason_en' => 'Upload your insurance.'])->assertOk();
    }

    // ---- identity, documents, flags -----------------------------------------

    #[Test]
    public function identity_sets_the_hmac_and_flags_a_duplicate_id_on_both_applications(): void
    {
        $a = $this->submitted('0712345678', 'KMFA 123A');
        $b = $this->submitted('0722000111', 'KMGB 456C');
        $this->actAsStaff();

        $this->putJson($this->url($a, '/identity'), ['national_id' => '12AB', 'id_name' => 'Jane'])->assertStatus(400)->assertJsonStructure(['errors' => ['national_id']]);
        $this->putJson($this->url($a, '/identity'), ['national_id' => '1234567890', 'id_name' => 'Jane'])->assertStatus(400);
        $this->putJson($this->url($a, '/identity'), ['national_id' => '30123456'])->assertStatus(400)->assertJsonStructure(['errors' => ['id_name']]);

        $this->putJson($this->url($a, '/identity'), ['national_id' => '30123456', 'id_name' => 'Jane Doe'])
            ->assertOk()->assertJsonPath('application.flags', []);
        $this->assertSame(Hmac::nationalId('30123456'), $a->fresh()->national_id_hmac);

        $this->putJson($this->url($b, '/identity'), ['national_id' => '30123456', 'id_name' => 'John Doe'])
            ->assertOk()->assertJsonPath('application.flags.duplicate_id_number', true);
        $this->assertTrue($a->fresh()->flag('duplicate_id_number'));

        // Fixed: the flag clears on that application.
        $this->putJson($this->url($b, '/identity'), ['national_id' => '30999999', 'id_name' => 'John Doe'])->assertOk();
        $this->assertFalse($b->fresh()->flag('duplicate_id_number'));
        $log = $this->audits($b, 'boda.application.identity_set')->last();
        $this->assertTrue($log->data['changed']['national_id']);
        $this->assertFalse($log->data['changed']['id_name']);
    }

    #[Test]
    public function identity_flags_a_rider_holding_the_id_an_active_plate_and_a_staff_phone(): void
    {
        $staffPhone = $this->makeUser(['Manage Boda']);
        $staffPhone->forceFill(['phone' => '0744555666'])->save();
        $a = $this->submitted('0744555666', 'KMFA 123A');
        $this->makeRider(attrs: ['plate' => 'KMFA123A', 'national_id' => '30123456', 'national_id_hmac' => Hmac::nationalId('30123456')]);
        $this->actAsStaff();

        $flags = $this->putJson($this->url($a, '/identity'), ['national_id' => '30123456', 'id_name' => 'Jane Doe'])->assertOk()->json('application.flags');

        $this->assertEquals(['duplicate_id_number' => true, 'phone_is_staff_or_crew' => true, 'plate_on_active_rider' => true], array_intersect_key($flags, array_flip(['duplicate_id_number', 'phone_is_staff_or_crew', 'plate_on_active_rider'])));
        $this->assertArrayNotHasKey('frequent_reapply', $flags);
    }

    #[Test]
    public function documents_set_only_what_is_sent_and_a_verified_document_is_fixed(): void
    {
        $a = $this->submitted();
        $this->actAsStaff();

        $this->putJson($this->url($a, '/documents'), [])->assertStatus(400);
        $this->putJson($this->url($a, '/documents'), ['licence_expires_on' => '30/06/2027'])->assertStatus(400);

        $this->putJson($this->url($a, '/documents'), ['licence_number' => ' DL123 ', 'licence_expires_on' => '2027-06-30'])
            ->assertOk()
            ->assertJsonPath('application.documents.licence_number', 'DL123')
            ->assertJsonPath('application.documents.licence_expires_on', '2027-06-30')
            ->assertJsonPath('application.documents.insurer', null);
        $this->putJson($this->url($a, '/documents'), ['insurer' => 'Jubilee'])->assertOk()
            ->assertJsonPath('application.documents.licence_number', 'DL123');

        $log = $this->audits($a, 'boda.application.documents_set')->first();
        $this->assertSame(['licence_number' => true, 'licence_expires_on' => '2027-06-30'], $log->data['after']);

        $this->postJson($this->url($a, '/verify-documents'), ['licence' => true])->assertOk();
        $this->putJson($this->url($a, '/documents'), ['licence_number' => 'DL999'])->assertStatus(409)->assertJsonPath('reason', 'document_verified');
        $this->putJson($this->url($a, '/documents'), ['insurance_number' => 'INS1'])->assertOk();
    }

    // ---- verify documents -------------------------------------------------

    #[Test]
    public function verifying_needs_image_number_and_a_current_expiry(): void
    {
        $a = $this->submitted(photos: ['face', 'bike', 'id_front', 'insurance']);
        $this->actAsStaff();

        $this->postJson($this->url($a, '/verify-documents'), [])->assertStatus(400);
        $this->postJson($this->url($a, '/verify-documents'), ['licence' => true])
            ->assertStatus(422)->assertJsonPath('reason', 'document_incomplete')
            ->assertJsonPath('missing', ['image', 'number', 'expiry']);

        $this->putJson($this->url($a, '/documents'), ['insurance_number' => 'INS1', 'insurance_expires_on' => now('Africa/Nairobi')->subDay()->toDateString()])->assertOk();
        $this->postJson($this->url($a, '/verify-documents'), ['insurance' => true])->assertStatus(422)->assertJsonPath('missing', ['expired']);

        // All or nothing: a bad licence keeps the insurance unverified.
        $this->putJson($this->url($a, '/documents'), ['insurance_expires_on' => now('Africa/Nairobi')->toDateString()])->assertOk();
        $this->postJson($this->url($a, '/verify-documents'), ['insurance' => true, 'licence' => true])->assertStatus(422);
        $this->assertNull($a->fresh()->insurance_verified_at);

        $draft = $this->apps()->firstOrCreate('testing', '0733000222');
        $this->postJson($this->url($draft, '/verify-documents'), ['insurance' => true])->assertStatus(409);
    }

    #[Test]
    public function verifying_documents_after_approval_makes_the_rider_ready_to_ride(): void
    {
        $a = $this->reviewed(phone: '0799888701');
        $staff = $this->actAsStaff();

        $this->postJson($this->url($a, '/decision'), ['decision' => 'approve'])->assertOk();
        $passenger = User::findOrFail($a->fresh()->user_id);
        $rider = BodaRider::findOrFail($a->fresh()->rider_id);
        $this->assertFalse($rider->readyToRide());
        $this->assertSame(['licence', 'insurance'], $rider->missingForRide());
        $licencePath = $this->filePath($a, 'licence');
        $this->assertNotNull($licencePath, 'a document pending verification keeps its image');

        $this->putJson($this->url($a, '/documents'), [
            'licence_number' => 'DL555', 'licence_expires_on' => now()->addYears(2)->toDateString(),
            'insurer' => 'Jubilee', 'insurance_number' => 'INS777', 'insurance_expires_on' => now()->addYear()->toDateString(),
        ])->assertOk();
        Notification::fake();
        $this->sms = [];

        $res = $this->postJson($this->url($a, '/verify-documents'), ['licence' => true, 'insurance' => true])->assertOk();

        $items = collect($res->json('application.items'))->keyBy('key');
        $this->assertSame('ok', $items['licence']['state']);
        $this->assertNull($items['licence']['image_url']);
        $this->assertNotNull($res->json('application.documents.licence_verified_at'));
        Storage::disk('boda_kyc')->assertMissing($licencePath);
        $this->assertNull($this->filePath($a, 'insurance'));

        $rider->refresh();
        $this->assertTrue($rider->readyToRide());
        $this->assertSame('DL555', $rider->licence_number);
        $this->assertSame('INS777', $rider->insurance_number);
        $this->assertSame('Jubilee', $rider->insurer);
        $this->assertSame([['254'.substr((string) $passenger->phone, -9), self::SMS]], $this->sms);
        Notification::assertSentTo($passenger, PlatformNotification::class, fn (PlatformNotification $n): bool => $n->referenceId === (string) $a->id && $n->title === 'Rider licence and insurance verified');
        $this->assertCount(2, $this->audits($a, 'boda.application.document_verified'));
        $this->assertSame((int) $staff->id, (int) $this->audits($a, 'boda.application.document_verified')->first()->actor_id);

        $this->postJson($this->url($a, '/verify-documents'), ['licence' => true])->assertStatus(409)->assertJsonPath('reason', 'document_verified');
    }

    // ---- decisions ----------------------------------------------------------

    #[Test]
    public function needs_fix_needs_an_item_in_fix_and_tells_the_applicant(): void
    {
        $a = $this->submitted();
        $this->actAsStaff();

        $this->postJson($this->url($a, '/decision'), ['decision' => 'needs_fix'])->assertStatus(422)->assertJsonPath('reason', 'no_fix_items');
        $this->postJson($this->url($a, '/decision'), ['decision' => 'maybe'])->assertStatus(400);
        $this->assertSame([], $this->sms);

        $this->postJson($this->url($a, '/items/bike'), ['state' => 'fix', 'reason_en' => 'Show the whole bike.'])->assertOk();
        $this->postJson($this->url($a, '/decision'), ['decision' => 'needs_fix', 'reason' => 'One photo'])
            ->assertOk()->assertJsonPath('application.status', 'needs_fix');

        $this->assertSame([['254712345678', self::SMS]], $this->sms);
        Notification::assertNothingSent(); // no linked user yet
        $log = $this->audits($a, 'boda.application.needs_fix')->first();
        $this->assertSame(['bike'], $log->data['items']);
        $this->assertSame('under_review', $log->data['before']['status']);
    }

    #[Test]
    public function rejecting_needs_a_reason_and_deletes_the_id_and_document_images(): void
    {
        $a = $this->submitted();
        $staff = $this->actAsStaff();
        $paths = collect(['face', 'bike', 'id_front', 'licence', 'insurance'])->mapWithKeys(fn ($k) => [$k => $this->filePath($a, $k)]);

        $this->postJson($this->url($a, '/decision'), ['decision' => 'reject'])->assertStatus(400)->assertJsonStructure(['errors' => ['reason']]);

        $this->postJson($this->url($a, '/decision'), ['decision' => 'reject', 'reason' => 'Not a motorbike.'])
            ->assertOk()->assertJsonPath('application.status', 'rejected')->assertJsonPath('application.decision_reason', 'Not a motorbike.');

        $fresh = $a->fresh('items');
        $this->assertSame((int) $staff->id, $fresh->decided_by);
        $this->assertNotNull($fresh->decided_at);
        foreach (['id_front', 'licence', 'insurance'] as $k) {
            Storage::disk('boda_kyc')->assertMissing($paths[$k]);
            $this->assertNull($fresh->item($k)->file_path);
        }
        Storage::disk('boda_kyc')->assertExists($paths['face']);
        Storage::disk('boda_kyc')->assertExists($paths['bike']);
        $this->assertSame([['254712345678', self::SMS]], $this->sms);
        $this->assertSame('Not a motorbike.', $this->audits($a, 'boda.application.rejected')->first()->data['reason']);

        $this->postJson($this->url($a, '/decision'), ['decision' => 'approve'])->assertStatus(409)->assertJsonPath('reason', 'invalid_status');
        $this->postJson($this->url($a, '/decision'), ['decision' => 'reject', 'reason' => 'again'])->assertStatus(409);
    }

    #[Test]
    public function approval_needs_the_core_items_ok_and_the_identity(): void
    {
        $a = $this->submitted();
        $this->actAsStaff();

        $this->postJson($this->url($a, '/decision'), ['decision' => 'approve'])
            ->assertStatus(422)->assertJsonPath('reason', 'items_not_ok')->assertJsonPath('items', ['face', 'plate', 'bike', 'id_front']);

        foreach (['face', 'plate', 'bike', 'id_front'] as $k) {
            $this->postJson($this->url($a, '/items/'.$k), ['state' => 'ok'])->assertOk();
        }
        $this->postJson($this->url($a, '/decision'), ['decision' => 'approve'])->assertStatus(422)->assertJsonPath('reason', 'identity_missing');

        $draft = $this->apps()->firstOrCreate('testing', '0733000222');
        $this->postJson($this->url($draft, '/decision'), ['decision' => 'approve'])->assertStatus(409)->assertJsonPath('reason', 'invalid_status');
        $this->assertSame(0, BodaRider::count());
        $this->assertSame([], $this->sms);
    }

    #[Test]
    public function approving_creates_the_rider_from_the_application(): void
    {
        $a = $this->reviewed('+254712345678');
        $a->forceFill(['licence_number' => 'DL1', 'licence_expires_on' => '2027-01-01'])->save();
        $idFront = $this->filePath($a, 'id_front');
        $licence = $this->filePath($a, 'licence');
        $staff = $this->actAsStaff();
        $users = User::count();

        $res = $this->postJson($this->url($a, '/decision'), ['decision' => 'approve', 'reason' => 'All good'])->assertOk();

        $this->assertSame('approved', $res->json('application.status'));
        $this->assertSame($users + 1, User::count());
        $fresh = $a->fresh('items');
        $passenger = User::where('phone', '0712345678')->sole();
        $this->assertSame((int) $passenger->id, $fresh->user_id);
        $rider = BodaRider::findOrFail($fresh->rider_id);
        $this->assertSame((int) $passenger->id, $rider->user_id);
        $this->assertSame(RiderStatus::Approved, $rider->status);
        $this->assertSame('KMFA123A', $rider->plate);
        $this->assertSame('red', $rider->colour);
        $this->assertSame('30123456', $rider->national_id);
        $this->assertSame(Hmac::nationalId('30123456'), $rider->national_id_hmac);
        $this->assertSame('DL1', $rider->licence_number);
        $this->assertSame('2027-01-01', $rider->licence_expires_on->toDateString());
        $this->assertSame((string) $a->id, $rider->application_id);
        $this->assertSame((int) $staff->id, $rider->approved_by);
        $this->assertSame('testing', $rider->brand);
        $this->assertSame((int) $staff->id, $fresh->decided_by);

        // id_front goes; the unverified licence waits for verification.
        Storage::disk('boda_kyc')->assertMissing($idFront);
        Storage::disk('boda_kyc')->assertExists($licence);
        $this->assertNotNull($this->filePath($a, 'face'));

        $this->assertSame([['254712345678', self::SMS]], $this->sms);
        Notification::assertSentTo($passenger, PlatformNotification::class, fn (PlatformNotification $n): bool => $n->type->value === 'boda_application_updated' && $n->referenceId === (string) $a->id);
        $log = $this->audits($a, 'boda.application.approved')->first();
        $this->assertTrue($log->data['user_created']);
        $this->assertSame('All good', $log->data['reason']);
        $this->assertSame((string) $staff->id, $log->actor_id);

        // The applicant now sees an approved rider who is not yet ready (documents).
        $view = ApplicationView::forApplicant($fresh);
        $this->assertSame('approved', $view['status']);
        $this->assertFalse($view['ready_to_ride']);
    }

    #[Test]
    public function an_account_that_only_claims_the_phone_is_never_linked(): void
    {
        // Eve registers the victim's number (registration never proves it).
        $this->postJson('/api/v1/auth/register', [
            'firstname' => 'Eve', 'lastname' => 'Attacker', 'email' => 'eve@example.com',
            'phone' => '0712345678', 'password' => 'Secret123!', 'password_confirmation' => 'Secret123!',
        ])->assertSuccessful();
        $eve = User::where('email', 'eve@example.com')->sole();
        $this->assertTrue(app(SessionEligibility::class)->isEligible($eve));

        // The victim proves the number by OTP and applies.
        $a = $this->reviewed('0712345678');
        $this->app['auth']->forgetGuards();
        $this->actAsStaff();
        $users = User::count();

        $this->postJson($this->url($a, '/decision'), ['decision' => 'approve'])
            ->assertStatus(409)->assertJsonPath('reason', 'phone_unverified_account');

        $fresh = $a->fresh();
        $this->assertSame(ApplicationStatus::UnderReview, $fresh->status);
        $this->assertNull($fresh->user_id);
        $this->assertTrue($fresh->flag('phone_has_unverified_account'));
        $this->assertSame(0, BodaRider::count());
        $this->assertSame($users, User::count());
        $this->assertSame([], $this->sms);

        // Eve's password sign-in has no rider.
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($eve);
        $this->getJson('/api/v1/auth/boda/rider/me')->assertOk()->assertJsonPath('rider', null);
    }

    #[Test]
    public function an_account_made_by_an_earlier_approval_is_proven_and_linked(): void
    {
        // Approved for one brand: Approval created the account, so it holds the phone.
        $first = $this->reviewed('0712345678');
        $this->actAsStaff();
        $this->postJson($this->url($first, '/decision'), ['decision' => 'approve'])->assertOk();
        $user = User::findOrFail($first->fresh()->user_id);
        $this->assertTrue(app(SessionEligibility::class)->phoneProven($user, '0712345678'));
        // The same user on a fresh number is not proven by that link.
        $this->assertFalse(app(SessionEligibility::class)->phoneProven($user, '0712345679'));

        // The rider is suspended and rejected later; a new application for the phone (another brand) links back.
        BodaRider::whereKey($first->fresh()->rider_id)->update(['status' => 'rejected', 'plate' => 'DEL-1', 'national_id_hmac' => null]);
        $second = $this->apps()->firstOrCreate('safiri', '0712345678');
        $this->apps()->setPlateAndColour($second, 'KMFB 456B', 'blue');
        foreach (['face', 'bike', 'id_front'] as $kind) {
            $this->apps()->attachPhoto($second, $kind, $this->jpegUpload());
        }
        foreach (['face', 'plate', 'bike', 'id_front'] as $k) {
            $this->apps()->review($second->fresh('items')->item($k), ItemState::Ok, null, null, 1);
        }
        $second->forceFill(['status' => ApplicationStatus::UnderReview, 'national_id' => '30123456', 'national_id_hmac' => Hmac::nationalId('30123456'), 'id_name' => 'Jane Kamau'])->save();
        $users = User::count();

        $this->postJson($this->url($second, '/decision'), ['decision' => 'approve'])->assertOk();
        $this->assertSame($users, User::count());
        $this->assertSame((int) $user->id, $second->fresh()->user_id);
    }

    #[Test]
    public function approving_a_staff_or_crew_phone_is_refused(): void
    {
        $staffAccount = $this->makeUser(['Manage Saccos']);
        $staffAccount->forceFill(['phone' => '254712345678'])->save();
        $a = $this->reviewed('0712345678');
        $idFront = $this->filePath($a, 'id_front');
        $this->actAsStaff();
        $users = User::count();

        $this->postJson($this->url($a, '/decision'), ['decision' => 'approve'])
            ->assertStatus(409)->assertJsonPath('reason', 'phone_not_eligible');

        $fresh = $a->fresh();
        $this->assertSame(ApplicationStatus::UnderReview, $fresh->status);
        $this->assertTrue($fresh->flag('phone_is_staff_or_crew'));
        $this->assertNull($fresh->user_id);
        $this->assertSame(0, BodaRider::count());
        $this->assertSame($users, User::count());
        Storage::disk('boda_kyc')->assertExists($idFront);
        $this->assertSame([], $this->sms);
        $this->assertCount(0, $this->audits($a, 'boda.application.approved'));
    }

    #[Test]
    public function approving_an_unknown_phone_creates_an_eligible_passenger(): void
    {
        $a = $this->reviewed('0799888777');
        $this->actAsStaff();

        $this->postJson($this->url($a, '/decision'), ['decision' => 'approve'])->assertOk();

        $user = User::where('phone', '0799888777')->firstOrFail();
        $this->assertSame((int) $user->id, $a->fresh()->user_id);
        $this->assertSame('Jane', $user->firstname);
        $this->assertSame('Wanjiru Kamau', $user->lastname);
        $this->assertSame(UserType::Passenger, $user->type);
        $this->assertTrue((bool) $user->status);
        $this->assertNull($user->email);
        $this->assertTrue($user->hasRole('User'));
        $this->assertTrue(app(SessionEligibility::class)->isEligible($user));
        $this->assertSame((int) $user->id, BodaRider::where('application_id', $a->id)->value('user_id'));
        $this->assertTrue($this->audits($a, 'boda.application.approved')->first()->data['user_created']);
        Notification::assertSentTo($user, PlatformNotification::class);
    }

    #[Test]
    public function an_id_number_held_by_an_active_rider_is_refused_and_nothing_changes(): void
    {
        $this->makeRider(attrs: ['national_id' => '30123456', 'national_id_hmac' => Hmac::nationalId('30123456')]);
        $a = $this->reviewed('0799888777', 'KMFA 123A', '30123456');
        $idFront = $this->filePath($a, 'id_front');
        $this->actAsStaff();
        $users = User::count();

        $this->postJson($this->url($a, '/decision'), ['decision' => 'approve'])
            ->assertStatus(409)->assertJsonPath('reason', 'id_number_in_use');

        $this->assertSame($users, User::count());
        $this->assertSame(ApplicationStatus::UnderReview, $a->fresh()->status);
        $this->assertSame(1, BodaRider::count());
        Storage::disk('boda_kyc')->assertExists($idFront);
        $this->assertSame([], $this->sms);
    }

    #[Test]
    public function the_unique_index_is_the_last_word_on_a_duplicate_id_number(): void
    {
        // A racing approval: the other rider is inactive at the pre-check and active
        // by the insert (a trigger plays the race), so the partial index refuses.
        $this->makeRider(status: 'rejected', attrs: ['national_id' => '30123456', 'national_id_hmac' => Hmac::nationalId('30123456')]);
        $a = $this->reviewed('0799888777', 'KMFA 123A', '30123456');
        DB::statement("CREATE OR REPLACE FUNCTION boda_test_revive() RETURNS trigger AS \$\$ BEGIN UPDATE boda_riders SET status = 'approved' WHERE id <> NEW.id AND national_id_hmac = NEW.national_id_hmac; RETURN NEW; END \$\$ LANGUAGE plpgsql");
        DB::statement('CREATE TRIGGER boda_test_revive BEFORE INSERT ON boda_riders FOR EACH ROW EXECUTE FUNCTION boda_test_revive()');
        $this->actAsStaff();
        $users = User::count();

        $this->postJson($this->url($a, '/decision'), ['decision' => 'approve'])
            ->assertStatus(409)->assertJsonPath('reason', 'id_number_in_use');

        $this->assertSame($users, User::count(), 'the created user rolled back');
        $this->assertSame(['rejected'], DB::table('boda_riders')->pluck('status')->all(), 'the race rolled back too');
        $this->assertSame(ApplicationStatus::UnderReview, $a->fresh()->status);
        $this->assertNotNull($this->filePath($a, 'id_front'));
    }

    #[Test]
    public function a_plate_already_on_a_rider_is_refused_and_rolled_back(): void
    {
        $this->makeRider(status: 'rejected', attrs: ['plate' => 'KMFA123A']);
        $a = $this->reviewed('0799888777', 'KMFA 123A', '30999999');
        $this->actAsStaff();
        $users = User::count();

        $this->postJson($this->url($a, '/decision'), ['decision' => 'approve'])
            ->assertStatus(409)->assertJsonPath('reason', 'plate_in_use');

        $this->assertSame($users, User::count());
        $this->assertSame(ApplicationStatus::UnderReview, $a->fresh()->status);
        $this->assertCount(0, $this->audits($a, 'boda.application.approved'));
    }

    #[Test]
    public function a_passenger_who_already_rides_cannot_be_approved_twice(): void
    {
        $passenger = $this->makePassenger();
        $rider = $this->makeRider($passenger);
        // Proven: an earlier approval (another brand) linked this account to the phone.
        $earlier = $this->apps()->firstOrCreate('safiri', (string) $passenger->phone);
        $earlier->forceFill(['status' => ApplicationStatus::Approved, 'user_id' => $passenger->id, 'rider_id' => $rider->id])->save();
        $a = $this->reviewed((string) $passenger->phone, 'KMFA 123A', '30999999');
        $this->actAsStaff();

        $this->postJson($this->url($a, '/decision'), ['decision' => 'approve'])
            ->assertStatus(409)->assertJsonPath('reason', 'already_a_rider');
    }

    /** Approved via the API (a new passenger), documents set: returns [application, user]. */
    private function approvedWithDocuments(string $licenceExpiry, string $insuranceExpiry): array
    {
        $a = $this->reviewed('0799888703');
        $this->actAsStaff();
        $this->postJson($this->url($a, '/decision'), ['decision' => 'approve'])->assertOk();
        $this->putJson($this->url($a, '/documents'), [
            'licence_number' => 'DL1', 'licence_expires_on' => $licenceExpiry,
            'insurer' => 'Jubilee', 'insurance_number' => 'INS1', 'insurance_expires_on' => $insuranceExpiry,
        ])->assertOk();

        return [$a, User::findOrFail($a->fresh()->user_id)];
    }

    #[Test]
    public function each_document_verification_gets_its_own_in_app_notice(): void
    {
        [$a, $user] = $this->approvedWithDocuments(now()->addYear()->toDateString(), now()->addYear()->toDateString());

        $this->postJson($this->url($a, '/verify-documents'), ['licence' => true])->assertOk();
        $first = Notification::sent($user, PlatformNotification::class)->last();
        $this->assertSame('Rider licence verified', $first->title);
        // What the database channel stored for it: NotificationService dedupes on (reference, title) for 30 minutes.
        $user->notifications()->create(['id' => (string) Str::uuid(), 'type' => 'boda_application_updated', 'data' => ['title' => $first->title, 'referenceId' => $first->referenceId]]);

        $this->postJson($this->url($a, '/verify-documents'), ['insurance' => true])->assertOk();
        Notification::assertSentTo($user, PlatformNotification::class, fn (PlatformNotification $n): bool => $n->title === 'Rider insurance verified' && $n->referenceId === (string) $a->id);
    }

    #[Test]
    public function an_expired_verified_document_can_be_renewed(): void
    {
        [$a, $user] = $this->approvedWithDocuments(now('Africa/Nairobi')->addDays(10)->toDateString(), now()->addYears(2)->toDateString());
        $this->postJson($this->url($a, '/verify-documents'), ['licence' => true, 'insurance' => true])->assertOk();
        $rider = BodaRider::findOrFail($a->fresh()->rider_id);
        $this->assertTrue($rider->readyToRide());

        $this->travel(11)->days();
        $this->assertSame(['licence_expired'], $rider->fresh()->missingForRide());
        $this->assertTrue($this->apps()->photoEditable($a->fresh('items'), 'licence'));
        $this->assertFalse($this->apps()->photoEditable($a->fresh('items'), 'insurance'));

        // The rider sends the new licence; staff record and verify it.
        $this->apps()->attachPhoto($a->fresh(), 'licence', $this->jpegUpload());
        $fresh = $a->fresh('items');
        $this->assertNull($fresh->licence_verified_at);
        $this->assertSame(ItemState::InReview, $fresh->item('licence')->state);
        $this->assertNotNull($fresh->insurance_verified_at);
        $this->assertCount(1, $this->audits($a, 'boda.application.document_lapsed'));
        // Still not ready until the renewal is verified.
        $this->assertSame(['licence_expired'], $rider->fresh()->missingForRide());

        $newExpiry = now('Africa/Nairobi')->addYears(3)->toDateString();
        $this->putJson($this->url($a, '/documents'), ['licence_number' => 'DL2', 'licence_expires_on' => $newExpiry])->assertOk();
        $this->postJson($this->url($a, '/verify-documents'), ['licence' => true])->assertOk();

        $rider->refresh();
        $this->assertTrue($rider->readyToRide());
        $this->assertSame('DL2', $rider->licence_number);
        $this->assertSame($newExpiry, $rider->licence_expires_on->toDateString());
        $this->assertNull($this->filePath($a, 'licence'));
    }

    #[Test]
    public function staff_can_renew_an_expired_document_without_the_applicant_uploading_first(): void
    {
        [$a] = $this->approvedWithDocuments(now('Africa/Nairobi')->addDays(10)->toDateString(), now()->addYears(2)->toDateString());
        $this->postJson($this->url($a, '/verify-documents'), ['licence' => true])->assertOk();
        $this->putJson($this->url($a, '/documents'), ['licence_number' => 'X'])->assertStatus(409)->assertJsonPath('reason', 'document_verified');

        $this->travel(11)->days();
        $this->putJson($this->url($a, '/documents'), ['licence_number' => 'DL9'])->assertOk();
        $this->assertNull($a->fresh()->licence_verified_at);
        $this->assertSame('missing', $a->fresh('items')->item('licence')->state->value);
        // No image yet: verification waits for the upload.
        $this->postJson($this->url($a, '/verify-documents'), ['licence' => true])
            ->assertStatus(422)->assertJsonPath('missing', ['image', 'expired']);
    }
}
