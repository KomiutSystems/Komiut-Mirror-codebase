<?php

declare(strict_types=1);

namespace Tests\Feature\Boda\Onboarding;

use App\Http\Controllers\APIs\Super\Boda\ApplicationsView;
use App\Models\AuditLog;
use App\Models\Boda\BodaApplication;
use App\Models\Boda\BodaKycView;
use App\Models\User;
use App\Services\Boda\Onboarding\PhotoStore;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Boda\BodaFixtures;
use Tests\Feature\Queues\QueueTestCase;

/** GET /api/boda-kyc/{application}/{key}: signed per staff member, re-checked and logged on every view (spec §11). */
final class KycImageTest extends QueueTestCase
{
    use BodaFixtures;
    use StaffReviewFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpStaffReview();
    }

    private function urlFor(BodaApplication $a, string $key, User $staff): string
    {
        return ApplicationsView::imageUrl($a, $key, (int) $staff->id, 5);
    }

    /** No bearer token, no brand header: what an <img> sends. */
    private function fetch(string $url): TestResponse
    {
        return $this->get($url);
    }

    #[Test]
    public function a_valid_link_streams_the_decrypted_jpeg_with_no_store_headers_and_logs_the_view(): void
    {
        $a = $this->submitted(photos: ['face', 'id_front']);
        $staff = $this->staff();
        $url = $this->urlFor($a, 'id_front', $staff);
        $this->assertStringStartsWith('/api/boda-kyc/', $url);

        $res = $this->withHeader('User-Agent', str_repeat('x', 400))->fetch($url)->assertOk();

        $this->assertSame('image/jpeg', $res->headers->get('Content-Type'));
        $cache = (string) $res->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cache);
        $this->assertStringContainsString('private', $cache);
        $this->assertSame('nosniff', $res->headers->get('X-Content-Type-Options'));
        $this->assertSame('inline', $res->headers->get('Content-Disposition'));
        $this->assertSame('no-referrer', $res->headers->get('Referrer-Policy'));
        $body = $res->getContent();
        $this->assertSame("\xFF\xD8", substr((string) $body, 0, 2));
        $this->assertSame(app(PhotoStore::class)->read($a->fresh('items')->item('id_front')), $body);

        $view = BodaKycView::sole();
        $this->assertSame((int) $staff->id, $view->staff_user_id);
        $this->assertSame((string) $a->id, $view->application_id);
        $this->assertSame('id_front', $view->item_key);
        $this->assertSame(255, strlen((string) $view->user_agent));

        $log = AuditLog::where('action', 'boda.kyc.viewed')->sole();
        $this->assertSame('user', $log->actor_type);
        $this->assertSame((string) $staff->id, $log->actor_id);
        $this->assertSame('boda_application', $log->subject_type);
        $this->assertSame((string) $a->id, $log->subject_id);
        $this->assertSame('testing', $log->brand);
        $this->assertSame('id_front', $log->data['item']);
    }

    #[Test]
    public function every_view_is_logged(): void
    {
        $a = $this->submitted(photos: ['face']);
        $url = $this->urlFor($a, 'face', $this->staff());

        $this->fetch($url)->assertOk();
        $this->fetch($url)->assertOk();

        $this->assertSame(2, BodaKycView::count());
        $this->assertSame(2, AuditLog::where('action', 'boda.kyc.viewed')->count());
    }

    #[Test]
    public function an_expired_link_is_forbidden(): void
    {
        $a = $this->submitted(photos: ['face']);
        $url = $this->urlFor($a, 'face', $this->staff());

        $this->travel(4)->minutes();
        $this->fetch($url)->assertOk();
        $this->travel(2)->minutes();
        $this->fetch($url)->assertForbidden();

        $this->assertSame(1, BodaKycView::count());
    }

    #[Test]
    public function a_tampered_link_is_forbidden(): void
    {
        $a = $this->submitted(photos: ['face', 'id_front']);
        $staff = $this->staff();
        $other = $this->staff();
        $url = $this->urlFor($a, 'face', $staff);

        // Another staff member, another item, another application, no signature, a later expiry.
        $this->fetch(str_replace('staff='.$staff->id, 'staff='.$other->id, $url))->assertForbidden();
        $this->fetch(str_replace('/face?', '/id_front?', $url))->assertForbidden();
        $b = $this->submitted('0722000111', 'KMGB 456C', ['face']);
        $this->fetch(str_replace((string) $a->id, (string) $b->id, $url))->assertForbidden();
        $this->fetch((string) preg_replace('/&?signature=[0-9a-f]+/', '', $url))->assertForbidden();
        $this->fetch((string) preg_replace('/expires=\d+/', 'expires='.(now()->addDay()->getTimestamp()), $url))->assertForbidden();
        $this->fetch('/api/boda-kyc/'.$a->id.'/face?staff='.$staff->id)->assertForbidden();

        $this->assertSame(0, BodaKycView::count());
        $this->assertSame(0, AuditLog::where('action', 'boda.kyc.viewed')->count());
    }

    #[Test]
    public function staff_who_lost_the_permission_or_the_account_are_forbidden(): void
    {
        $a = $this->submitted(photos: ['face']);
        $revoked = $this->staff();
        $url = $this->urlFor($a, 'face', $revoked);
        $this->fetch($url)->assertOk();

        $revoked->revokePermissionTo('Review Boda');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->fetch($url)->assertForbidden();

        $disabled = $this->staff();
        $disabledUrl = $this->urlFor($a, 'face', $disabled);
        $disabled->forceFill(['status' => false])->save();
        $this->fetch($disabledUrl)->assertForbidden();

        $deleted = $this->staff();
        $deletedUrl = $this->urlFor($a, 'face', $deleted);
        $deleted->delete();
        $this->fetch($deletedUrl)->assertForbidden();

        // Holds the permission but is not a console user.
        $plain = $this->makeUser(['Review Boda']);
        $this->fetch($this->urlFor($a, 'face', $plain))->assertForbidden();

        $this->assertSame(1, BodaKycView::count());
    }

    #[Test]
    public function a_missing_file_is_a_404_after_the_signature_and_a_bad_key_never_matches(): void
    {
        $a = $this->submitted(photos: ['face', 'id_front']);
        $staff = $this->staff();

        // No file for this item.
        $this->fetch($this->urlFor($a, 'bike', $staff))->assertNotFound();

        // Deleted after the link was minted.
        $url = $this->urlFor($a, 'id_front', $staff);
        Storage::disk('boda_kyc')->delete((string) $a->fresh('items')->item('id_front')->file_path);
        $this->fetch($url)->assertNotFound();

        // The plate has no image; an unknown key or non-uuid never reaches the controller.
        $this->fetch('/api/boda-kyc/'.$a->id.'/plate')->assertNotFound();
        $this->fetch('/api/boda-kyc/not-a-uuid/face')->assertNotFound();

        $this->assertSame(0, BodaKycView::count());
    }

    #[Test]
    public function the_detail_link_opens_the_image_for_the_staff_member_who_got_it(): void
    {
        $a = $this->submitted(photos: ['face']);
        $staff = $this->actAsStaff();

        $url = $this->getJson('/api/v1/super/boda/applications/'.$a->id)->assertOk()->json('application.items.0.image_url');
        $this->app['auth']->forgetGuards();

        $this->fetch((string) $url)->assertOk();
        $this->assertSame((int) $staff->id, BodaKycView::sole()->staff_user_id);
    }
}
