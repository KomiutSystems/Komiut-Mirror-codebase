<?php

declare(strict_types=1);

namespace Tests\Feature\Boda\Onboarding;

use App\Models\AuditLog;
use App\Models\Boda\BodaApplicantToken;
use App\Models\Boda\BodaApplication;
use App\Models\Boda\BodaApplicationItem;
use App\Models\Boda\BodaOtpChallenge;
use App\Services\Boda\Onboarding\ApplicantTokens;
use App\Services\Boda\Onboarding\Applications;
use App\Services\Boda\Onboarding\Hmac;
use App\Services\Boda\Onboarding\PhotoStore;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Feature\Boda\BodaFixtures;
use Tests\Feature\Queues\QueueTestCase;

/** boda:purge-applications and the boda side of account deletion. */
final class RetentionTest extends QueueTestCase
{
    use BodaFixtures;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        // Storage::fake's shared directory is wiped by any other test run in parallel; the orphan sweep needs its own.
        $this->root = storage_path('framework/testing/disks/boda_kyc_retention_'.getmypid());
        (new Filesystem)->ensureDirectoryExists($this->root);
        (new Filesystem)->cleanDirectory($this->root);
        Storage::set('boda_kyc', Storage::createLocalDriver(['root' => $this->root]));
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->root);
        parent::tearDown();
    }

    private function disk(): \Illuminate\Contracts\Filesystem\Filesystem
    {
        return Storage::disk('boda_kyc');
    }

    /** An application in $status, idle $days, with a file on every photo item. */
    private function application(string $phone, string $status = 'draft', int $days = 0, string $brand = 'testing', array $attrs = []): BodaApplication
    {
        $app = app(Applications::class)->firstOrCreate($brand, $phone);
        foreach (BodaApplication::PHOTO_KEYS as $key) {
            $path = 'applications/'.$app->id.'/'.Str::uuid().'.bin';
            $this->disk()->put($path, 'encrypted-bytes');
            BodaApplicationItem::where('application_id', $app->id)->where('key', $key)
                ->update(['file_path' => $path, 'state' => 'in_review']);
        }
        $app->forceFill(array_merge(['status' => $status, 'last_activity_at' => now()->subDays($days)], $attrs))->save();

        return $app->refresh()->load('items');
    }

    private function path(BodaApplication $app, string $key): ?string
    {
        return BodaApplicationItem::where('application_id', $app->id)->where('key', $key)->value('file_path');
    }

    private function purge(int $exit = 0): void
    {
        $this->artisan('boda:purge-applications')->assertExitCode($exit);
    }

    #[Test]
    public function idle_drafts_rejections_and_abandoned_fixes_go_with_their_files_after_90_days(): void
    {
        $gone = [
            $this->application('0711000001', 'draft', 91),
            $this->application('0711000002', 'rejected', 91),
            $this->application('0711000003', 'needs_fix', 91),
        ];
        $kept = [
            $this->application('0711000004', 'draft', 89),
            $this->application('0711000005', 'rejected', 89),
            $this->application('0711000006', 'needs_fix', 89),
            // Staff's queue and live riders are never purged, however old.
            $this->application('0711000007', 'under_review', 400),
            $this->application('0711000008', 'approved', 400),
        ];
        $token = app(ApplicantTokens::class)->mint($gone[0]);

        $this->purge();

        foreach ($gone as $app) {
            $this->assertNull(BodaApplication::find($app->id), $app->status->value);
            $this->assertSame(0, BodaApplicationItem::where('application_id', $app->id)->count());
            $this->assertSame([], $this->disk()->allFiles('applications/'.$app->id));
        }
        $this->assertNull(BodaApplicantToken::find($token['model']->id));
        foreach ($kept as $app) {
            $this->assertNotNull(BodaApplication::find($app->id), $app->status->value);
            $this->assertTrue($this->disk()->exists((string) $this->path($app, 'face')), $app->status->value);
        }
    }

    #[Test]
    public function an_application_never_touched_ages_from_when_it_was_created(): void
    {
        $old = $this->application('0711000011');
        $new = $this->application('0711000012');
        DB::table('boda_applications')->where('id', $old->id)->update(['last_activity_at' => null, 'created_at' => now()->subDays(91)]);
        DB::table('boda_applications')->where('id', $new->id)->update(['last_activity_at' => null]);

        $this->purge();

        $this->assertNull(BodaApplication::find($old->id));
        $this->assertNotNull(BodaApplication::find($new->id));
    }

    #[Test]
    public function a_file_delete_that_fails_keeps_the_row_for_the_next_run(): void
    {
        $app = $this->application('0711000021', 'draft', 91);
        $this->app->instance(PhotoStore::class, new class extends PhotoStore
        {
            public function purgeApplicationFiles(BodaApplication|string $application): void
            {
                throw new RuntimeException('s3 down');
            }
        });

        $this->purge(1);
        $this->assertNotNull(BodaApplication::find($app->id));
        $this->assertTrue($this->disk()->exists((string) $this->path($app, 'id_front')));

        $this->app->forgetInstance(PhotoStore::class);
        $this->purge();
        $this->assertNull(BodaApplication::find($app->id));
        $this->assertSame([], $this->disk()->allFiles('applications/'.$app->id));
    }

    #[Test]
    public function decided_applications_lose_id_and_finished_document_images(): void
    {
        $rejected = $this->application('0711000031', 'rejected');
        $approved = $this->application('0711000032', 'approved', 0, 'testing', ['licence_verified_at' => now()]);
        $review = $this->application('0711000033', 'under_review');
        $fix = $this->application('0711000034', 'needs_fix');
        $before = fn (BodaApplication $a): array => collect(BodaApplication::PHOTO_KEYS)->mapWithKeys(fn ($k) => [$k => $this->path($a, $k)])->all();
        $paths = [$rejected->id => $before($rejected), $approved->id => $before($approved)];

        $this->purge();

        $expectGone = [
            $rejected->id => ['id_front', 'licence', 'insurance'],
            // Insurance is not verified yet: staff still need it.
            $approved->id => ['id_front', 'licence'],
        ];
        foreach ($expectGone as $id => $keys) {
            foreach (BodaApplication::PHOTO_KEYS as $key) {
                $app = BodaApplication::findOrFail($id);
                if (in_array($key, $keys, true)) {
                    $this->assertNull($this->path($app, $key), "$id $key");
                    $this->assertFalse($this->disk()->exists($paths[$id][$key]), "$id $key");
                } else {
                    $this->assertNotNull($this->path($app, $key), "$id $key");
                    $this->assertTrue($this->disk()->exists($paths[$id][$key]), "$id $key");
                }
            }
            // The item keeps its verdict; only the image goes.
            $this->assertSame('in_review', BodaApplicationItem::where('application_id', $id)->where('key', 'id_front')->value('state')->value);
        }
        foreach ([$review, $fix] as $app) {
            foreach (BodaApplication::PHOTO_KEYS as $key) {
                $this->assertTrue($this->disk()->exists((string) $this->path($app, $key)), $app->status->value.' '.$key);
            }
        }
    }

    #[Test]
    public function expired_tokens_and_old_otp_codes_go(): void
    {
        $app = $this->application('0711000041');
        $tokens = app(ApplicantTokens::class);
        $live = $tokens->mint($app)['model'];
        $expired = $tokens->mint($app)['model'];
        $expired->forceFill(['expires_at' => now()->subSecond()])->save();
        $revokedLongAgo = $tokens->mint($app)['model'];
        $revokedLongAgo->forceFill(['revoked_at' => now()->subDays(3)])->save();
        $revokedToday = $tokens->mint($app)['model'];
        $revokedToday->forceFill(['revoked_at' => now()])->save();

        $challenge = fn (int $hoursAgo): BodaOtpChallenge => tap(BodaOtpChallenge::create([
            'brand' => 'testing', 'phone' => '254711000041', 'code_hmac' => Hmac::otp('254711000041', '123456'),
            'expires_at' => now()->subHours($hoursAgo)->addMinutes(5),
        ]), fn (BodaOtpChallenge $c) => $c->forceFill(['created_at' => now()->subHours($hoursAgo)])->save());
        $old = $challenge(72);
        $recent = $challenge(24);

        $this->purge();

        $this->assertNotNull(BodaApplicantToken::find($live->id));
        $this->assertNotNull(BodaApplicantToken::find($revokedToday->id));
        $this->assertNull(BodaApplicantToken::find($expired->id));
        $this->assertNull(BodaApplicantToken::find($revokedLongAgo->id));
        $this->assertNull(BodaOtpChallenge::find($old->id));
        $this->assertNotNull(BodaOtpChallenge::find($recent->id));
        $this->assertNotNull(BodaApplication::find($app->id));
    }

    #[Test]
    public function directories_with_no_application_row_are_removed(): void
    {
        $app = $this->application('0711000051');
        $orphan = (string) Str::uuid();
        $this->disk()->put('applications/'.$orphan.'/'.Str::uuid().'.bin', 'x');
        $this->disk()->put('applications/not-a-uuid/keep.bin', 'x');

        $this->purge();

        $this->assertSame([], $this->disk()->allFiles('applications/'.$orphan));
        $this->assertNotContains('applications/'.$orphan, $this->disk()->directories('applications'));
        $this->assertTrue($this->disk()->exists((string) $this->path($app, 'face')));
        $this->assertTrue($this->disk()->exists('applications/not-a-uuid/keep.bin'));
    }

    #[Test]
    public function the_purge_runs_daily_on_one_server_without_overlapping(): void
    {
        $this->app->make(Kernel::class);
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'boda:purge-applications'));

        $this->assertNotNull($event);
        $this->assertSame('20 1 * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->onOneServer);
    }

    // ---- account deletion ----

    #[Test]
    public function deleting_an_account_takes_every_application_for_its_proven_phone_or_user_with_its_files(): void
    {
        $user = $this->makePassenger();
        $user->forceFill(['phone' => '0722000061'])->save();
        $rider = $this->makeRider($user);
        // Approval linked this user to the number: the phone is proven.
        $proof = $this->application('0722000061', 'approved', 0, 'nairobi', ['user_id' => $user->id]);

        $here = $this->application('0722000061', 'under_review');
        $otherBrand = $this->application('0722000061', 'draft', 0, 'safiri');
        // Approved under an earlier number, linked by user_id.
        $linked = $this->application('0733000062', 'approved', 0, 'testing', ['user_id' => $user->id, 'rider_id' => $rider->id]);
        $rider->forceFill(['application_id' => $linked->id])->save();
        $someoneElse = $this->application('0744000063', 'under_review');
        // This number's previous holder, approved and linked: theirs, not this user's.
        $previousHolder = $this->application('0722000061', 'approved', 0, 'kenya', ['user_id' => $this->makePassenger()->id]);
        $token = app(ApplicantTokens::class)->mint($here);

        $otp = fn (string $phone): BodaOtpChallenge => BodaOtpChallenge::create([
            'brand' => 'testing', 'phone' => $phone, 'code_hmac' => Hmac::otp($phone, '123456'), 'expires_at' => now()->addMinutes(5),
        ]);
        $mine = $otp('254722000061');
        $theirs = $otp('254744000063');

        Sanctum::actingAs($user);
        $this->deleteJson('/api/v1/auth/account', ['phone' => '0722000061'])->assertOk();

        foreach ([$here, $otherBrand, $linked, $proof] as $app) {
            $this->assertNull(BodaApplication::find($app->id), $app->brand.' '.$app->phone);
            $this->assertSame(0, BodaApplicationItem::where('application_id', $app->id)->count());
            $this->assertSame([], $this->disk()->allFiles('applications/'.$app->id));
        }
        $this->assertNull(BodaApplicantToken::find($token['model']->id));
        // OTP challenges are the rate-limit ledger: never deleted with an account.
        $this->assertNotNull(BodaOtpChallenge::find($mine->id));

        foreach ([$someoneElse, $previousHolder] as $app) {
            $this->assertNotNull(BodaApplication::find($app->id));
            $this->assertTrue($this->disk()->exists((string) $this->path($app, 'id_front')));
        }
        $this->assertNotNull(BodaOtpChallenge::find($theirs->id));

        $rider->refresh();
        $this->assertNull($rider->national_id);
        $this->assertNull($rider->national_id_hmac);
        $this->assertNull($rider->insurance_number);
        $this->assertNull($rider->application_id);
        $this->assertSame('suspended', $rider->status->value);
    }

    #[Test]
    public function an_account_that_only_claims_a_phone_cannot_delete_its_applications_or_otp_ledger(): void
    {
        // Eve registered the victim's number (never proven) and deletes her account.
        $eve = $this->makePassenger();
        $eve->forceFill(['phone' => '0722000071'])->save();
        $victims = $this->application('0722000071', 'under_review');
        $challenges = collect(range(1, 3))->map(fn (int $i): BodaOtpChallenge => BodaOtpChallenge::create([
            'brand' => 'testing', 'phone' => '254722000071', 'code_hmac' => Hmac::otp('254722000071', '12345'.$i),
            'expires_at' => now()->addMinutes(5), 'attempts' => 4, 'ip' => '9.9.9.9',
        ]));

        Sanctum::actingAs($eve);
        $this->deleteJson('/api/v1/auth/account', ['phone' => '0722000071'])->assertOk();

        $this->assertNotNull(BodaApplication::find($victims->id));
        $this->assertTrue($this->disk()->exists((string) $this->path($victims, 'id_front')));
        $this->assertSame(3, BodaOtpChallenge::where('phone', '254722000071')->count());
        $this->assertSame(12, (int) BodaOtpChallenge::where('phone', '254722000071')->sum('attempts'));
        $this->assertSame($challenges->pluck('id')->sort()->values()->all(), BodaOtpChallenge::where('phone', '254722000071')->orderBy('id')->pluck('id')->all());
    }

    #[Test]
    public function an_old_file_no_item_references_is_swept_but_a_fresh_one_is_kept(): void
    {
        $app = $this->application('0711000081', 'approved');
        $face = (string) $this->path($app, 'face');
        $stale = 'applications/'.$app->id.'/'.Str::uuid().'.bin';
        $fresh = 'applications/'.$app->id.'/'.Str::uuid().'.bin';
        $this->disk()->put($stale, 'old photo');
        $this->disk()->put($fresh, 'upload still committing');
        touch($this->root.'/'.$stale, now()->subMinutes(61)->getTimestamp());
        touch($this->root.'/'.$face, now()->subDays(30)->getTimestamp());

        $this->purge();

        $this->assertFalse($this->disk()->exists($stale));
        $this->assertTrue($this->disk()->exists($fresh));
        $this->assertTrue($this->disk()->exists($face), 'a referenced file is never swept');
    }

    #[Test]
    public function the_nightly_run_reopens_an_expired_verified_document_for_renewal(): void
    {
        $app = $this->application('0711000091', 'approved', 0, 'testing', [
            'licence_verified_at' => now()->subYear(), 'licence_expires_on' => now('Africa/Nairobi')->subDay()->toDateString(),
            'insurance_verified_at' => now(), 'insurance_expires_on' => now('Africa/Nairobi')->toDateString(),
        ]);
        BodaApplicationItem::where('application_id', $app->id)->whereIn('key', ['licence', 'insurance'])->update(['state' => 'ok']);

        $this->purge();

        $app->refresh();
        $this->assertNull($app->licence_verified_at);
        $this->assertNotNull($app->insurance_verified_at, 'expires today: still valid');
        $states = BodaApplicationItem::where('application_id', $app->id)->pluck('state', 'key')->map(fn ($s) => $s->value)->all();
        $this->assertSame('missing', $states['licence']);
        $this->assertSame('ok', $states['insurance']);
        $this->assertSame(1, AuditLog::where('action', 'boda.application.document_lapsed')->where('subject_id', (string) $app->id)->count());
    }
}
