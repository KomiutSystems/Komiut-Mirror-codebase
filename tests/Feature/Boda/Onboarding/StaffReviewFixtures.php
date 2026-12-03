<?php

declare(strict_types=1);

namespace Tests\Feature\Boda\Onboarding;

use App\Enums\Boda\ApplicationStatus;
use App\Enums\Boda\ItemState;
use App\Enums\UserType;
use App\Models\Boda\BodaApplication;
use App\Models\User;
use App\Services\Boda\Onboarding\Applications;
use App\Services\Boda\Onboarding\Hmac;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

/** Staff review fixtures. Use with QueueTestCase + BodaFixtures; call setUpStaffReview() in setUp. */
trait StaffReviewFixtures
{
    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUpStaffReview(): void
    {
        // Storage::fake('boda_kyc'), but in a root of this test's own: the shared fake
        // root is wiped by any other process faking the disk at the same moment.
        $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'boda_kyc_'.bin2hex(random_bytes(6));
        Storage::set('boda_kyc', Storage::createLocalDriver(['root' => $root, 'throw' => true]));
        $this->beforeApplicationDestroyed(function () use ($root): void {
            foreach ($this->tempFiles as $f) {
                @unlink($f);
            }
            (new Filesystem)->deleteDirectory($root);
        });
    }

    /** @param  list<string>  $permissions */
    protected function staff(array $permissions = ['Review Boda']): User
    {
        $user = $this->makeUser($permissions);
        $user->forceFill(['type' => UserType::Superadmin])->save();

        return $user;
    }

    /** @param  list<string>  $permissions */
    protected function actAsStaff(array $permissions = ['Review Boda']): User
    {
        $staff = $this->staff($permissions);
        Sanctum::actingAs($staff);

        return $staff;
    }

    protected function apps(): Applications
    {
        return app(Applications::class);
    }

    protected function jpegUpload(): UploadedFile
    {
        $img = imagecreatetruecolor(40, 30);
        imagefill($img, 0, 0, (int) imagecolorallocate($img, 20, 120, 200));
        ob_start();
        imagejpeg($img, null, 90);
        $path = (string) tempnam(sys_get_temp_dir(), 'bodarev');
        file_put_contents($path, (string) ob_get_clean());
        $this->tempFiles[] = $path;

        return new UploadedFile($path, 'p.jpg', 'image/jpeg', null, true);
    }

    /**
     * An application under review with plate, colour and every photo uploaded.
     *
     * @param  list<string>  $photos
     */
    protected function submitted(
        string $phone = '0712345678',
        string $plate = 'KMFA 123A',
        array $photos = ['face', 'bike', 'id_front', 'licence', 'insurance'],
    ): BodaApplication {
        $a = $this->apps()->firstOrCreate('testing', $phone);
        $this->apps()->setPlateAndColour($a, $plate, 'red');
        foreach ($photos as $kind) {
            $this->apps()->attachPhoto($a, $kind, $this->jpegUpload());
        }
        $a->forceFill(['status' => ApplicationStatus::UnderReview, 'submitted_at' => now()])->save();

        return $a->fresh('items');
    }

    /** Core items ok and identity set: ready for approval. */
    protected function reviewed(string $phone = '0712345678', string $plate = 'KMFA 123A', string $nationalId = '30123456'): BodaApplication
    {
        $a = $this->submitted($phone, $plate);
        foreach (['face', 'plate', 'bike', 'id_front'] as $k) {
            $this->apps()->review($a->fresh('items')->item($k), ItemState::Ok, null, null, 1);
        }
        $a->forceFill([
            'national_id' => $nationalId,
            'national_id_hmac' => Hmac::nationalId($nationalId),
            'id_name' => 'Jane Wanjiru Kamau',
        ])->save();

        return $a->fresh('items');
    }

    protected function filePath(BodaApplication $a, string $key): ?string
    {
        return $a->fresh('items')->item($key)?->file_path;
    }
}
