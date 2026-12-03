<?php

declare(strict_types=1);

namespace Tests\Feature\Boda\Onboarding;

use App\Enums\Boda\ItemState;
use App\Models\Boda\BodaApplication;
use App\Services\Boda\Onboarding\Applications;
use App\Services\Boda\Onboarding\PhotoRejected;
use App\Services\Boda\Onboarding\PhotoStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

/** The KYC photo pipeline: sniff, bound, re-encode, encrypt, store; and the delete helpers. */
final class PhotoStoreTest extends QueueTestCase
{
    /** @var list<string> */
    private array $temp = [];

    protected function setUp(): void
    {
        parent::setUp();
        Context::add('brand', 'testing');
        Storage::fake('boda_kyc');
    }

    protected function tearDown(): void
    {
        foreach ($this->temp as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    private function store(): PhotoStore
    {
        return app(PhotoStore::class);
    }

    private function application(): BodaApplication
    {
        return app(Applications::class)->firstOrCreate('testing', '0712345678');
    }

    private function upload(string $bytes, string $name = 'photo.jpg', string $mime = 'image/jpeg'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'boda');
        file_put_contents($path, $bytes);
        $this->temp[] = $path;

        return new UploadedFile($path, $name, $mime, null, true);
    }

    private function jpeg(int $w, int $h): string
    {
        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, (int) imagecolorallocate($img, 200, 30, 30));
        ob_start();
        imagejpeg($img, null, 90);

        return (string) ob_get_clean();
    }

    private function png(int $w, int $h, bool $alpha = false): string
    {
        $img = imagecreatetruecolor($w, $h);
        if ($alpha) {
            imagesavealpha($img, true);
            imagefill($img, 0, 0, (int) imagecolorallocatealpha($img, 0, 0, 255, 100));
        }
        ob_start();
        imagepng($img);

        return (string) ob_get_clean();
    }

    /** A JPEG carrying an Exif/GPS APP1 segment straight after SOI. */
    private function jpegWithExif(int $w, int $h): string
    {
        $payload = "Exif\0\0MM\0*\0\0\0\x08GPSLatitude=-1.2864;GPSLongitude=36.825";
        $app1 = "\xFF\xE1".pack('n', strlen($payload) + 2).$payload;
        $jpeg = $this->jpeg($w, $h);

        return substr($jpeg, 0, 2).$app1.substr($jpeg, 2);
    }

    /** A PNG header declaring $w x $h, no pixel data: getimagesize reads it, nothing decodes it. */
    private function pngHeader(int $w, int $h): string
    {
        $ihdr = 'IHDR'.pack('NNCCCCC', $w, $h, 8, 2, 0, 0, 0);

        return "\x89PNG\r\n\x1a\n".pack('N', 13).$ihdr.pack('N', crc32($ihdr));
    }

    private function decrypt(string $path): string
    {
        return base64_decode(Crypt::decryptString((string) Storage::disk('boda_kyc')->get($path)), true);
    }

    private function assertRejected(string $reason, UploadedFile $file): void
    {
        $before = Storage::disk('boda_kyc')->allFiles();
        try {
            $this->store()->put($this->application(), $file);
            $this->fail("expected {$reason}");
        } catch (PhotoRejected $e) {
            $this->assertSame($reason, $e->reason);
            $r = $e->toResult();
            $this->assertSame(422, $r->status);
            $this->assertSame($reason, $r->reason());
        }
        $this->assertSame($before, Storage::disk('boda_kyc')->allFiles(), 'a refused photo left a file');
    }

    #[Test]
    public function a_jpeg_is_stored_encrypted_downscaled_and_without_exif(): void
    {
        $app = $this->application();
        $path = $this->store()->put($app, $this->upload($this->jpegWithExif(3000, 1500), '../../evil.php'));

        $this->assertMatchesRegularExpression('#^applications/'.$app->id.'/[0-9a-f-]{36}\.bin$#', $path);
        $raw = (string) Storage::disk('boda_kyc')->get($path);
        $this->assertStringNotContainsString("\xFF\xD8", substr($raw, 0, 2), 'stored bytes must be encrypted');

        $jpeg = $this->decrypt($path);
        $this->assertSame('image/jpeg', (new \finfo(FILEINFO_MIME_TYPE))->buffer($jpeg));
        $this->assertStringNotContainsString("\xFF\xE1", $jpeg, 'an APP1 segment survived');
        $this->assertStringNotContainsString('Exif', $jpeg);
        $this->assertStringNotContainsString('GPS', $jpeg);
        [$w, $h] = getimagesizefromstring($jpeg);
        $this->assertSame([2000, 1000], [$w, $h]);
        $this->assertSame($jpeg, $this->store()->read($path));
    }

    #[Test]
    public function a_small_jpeg_keeps_its_size(): void
    {
        $path = $this->store()->put($this->application(), $this->upload($this->jpeg(640, 480)));
        [$w, $h] = getimagesizefromstring($this->decrypt($path));
        $this->assertSame([640, 480], [$w, $h]);
    }

    #[Test]
    public function a_png_comes_out_as_a_jpeg(): void
    {
        $path = $this->store()->put($this->application(), $this->upload($this->png(1200, 2400, true), 'p.png', 'image/png'));

        $jpeg = $this->decrypt($path);
        $this->assertSame('image/jpeg', (new \finfo(FILEINFO_MIME_TYPE))->buffer($jpeg));
        [$w, $h] = getimagesizefromstring($jpeg);
        $this->assertSame([1000, 2000], [$w, $h]);
    }

    #[Test]
    public function the_extension_and_content_type_are_ignored(): void
    {
        // A PNG named .heic with a gif Content-Type is still a PNG.
        $path = $this->store()->put($this->application(), $this->upload($this->png(10, 10), 'x.heic', 'image/gif'));
        $this->assertNotNull($this->store()->read($path));

        // Text named .jpg with image/jpeg is still text.
        $this->assertRejected('photo_type', $this->upload('just some text', 'x.jpg', 'image/jpeg'));
    }

    #[Test]
    public function heic_gif_pdf_svg_and_text_are_refused(): void
    {
        $img = imagecreatetruecolor(4, 4);
        ob_start();
        imagegif($img);
        $gif = (string) ob_get_clean();

        $heic = "\0\0\0\x18ftypheic\0\0\0\0mif1heic".str_repeat("\0", 64);
        $svg = '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"></svg>';

        foreach (['heic' => $heic, 'gif' => $gif, 'pdf' => "%PDF-1.4\n1 0 obj<<>>endobj\n%%EOF", 'svg' => $svg, 'text' => "hello\n"] as $what => $bytes) {
            $this->assertRejected('photo_type', $this->upload($bytes, "x.{$what}", 'image/jpeg'));
        }
    }

    #[Test]
    public function a_php_in_jpeg_polyglot_comes_out_clean(): void
    {
        $php = '<?php system($_GET["c"]); ?>';
        $com = "\xFF\xFE".pack('n', strlen($php) + 2).$php;
        $jpeg = $this->jpeg(300, 300);
        $polyglot = substr($jpeg, 0, 2).$com.substr($jpeg, 2).$php;
        $this->assertStringContainsString('<?php', $polyglot);

        $path = $this->store()->put($this->application(), $this->upload($polyglot, 'shell.php.jpg'));

        $clean = $this->decrypt($path);
        $this->assertStringNotContainsString('<?php', $clean);
        $this->assertStringNotContainsString('system(', $clean);
        $this->assertStringEndsWith("\xFF\xD9", $clean);
    }

    #[Test]
    public function oversized_dimensions_are_refused_before_decoding(): void
    {
        // A side over 8000.
        $this->assertRejected('photo_too_large', $this->upload($this->png(8001, 1), 'w.png', 'image/png'));
        // Over 30M pixels, declared in the header only (a decompression bomb would never be decoded).
        $this->assertRejected('photo_too_large', $this->upload($this->pngHeader(6000, 6000), 'b.png', 'image/png'));
        // At the limits is fine to measure; only a header, so it fails at decode, not at size.
        $this->assertRejected('photo_unreadable', $this->upload($this->pngHeader(5000, 6000), 'h.png', 'image/png'));
    }

    #[Test]
    public function over_seven_megabytes_is_too_large(): void
    {
        $this->assertRejected('photo_too_large', UploadedFile::fake()->create('big.jpg', 7169, 'image/jpeg'));

        $bytes = $this->jpeg(10, 10);
        $this->assertRejected('photo_too_large', $this->upload($bytes.str_repeat("\0", 7340033 - strlen($bytes))));
    }

    #[Test]
    public function a_failed_or_missing_upload_is_refused(): void
    {
        $tooBig = new UploadedFile(__FILE__, 'x.jpg', 'image/jpeg', UPLOAD_ERR_INI_SIZE, true);
        $this->assertRejected('photo_too_large', $tooBig);

        $partial = new UploadedFile(__FILE__, 'x.jpg', 'image/jpeg', UPLOAD_ERR_PARTIAL, true);
        $this->assertRejected('photo_unreadable', $partial);

        try {
            $this->store()->put($this->application(), null);
            $this->fail('expected photo_unreadable');
        } catch (PhotoRejected $e) {
            $this->assertSame('photo_unreadable', $e->reason);
        }
    }

    #[Test]
    public function a_corrupt_image_is_unreadable(): void
    {
        $this->assertRejected('photo_unreadable', $this->upload("\xFF\xD8\xFF\xE0".random_bytes(200)));
    }

    #[Test]
    public function replacing_a_photo_deletes_the_old_file_and_moves_the_item_on(): void
    {
        $app = $this->application();
        $apps = app(Applications::class);

        $first = $apps->attachPhoto($app, 'face', $this->upload($this->jpeg(100, 100)));
        $this->assertSame(ItemState::InReview, $first->state);
        $firstPath = $first->file_path;
        Storage::disk('boda_kyc')->assertExists($firstPath);

        $first->forceFill(['state' => ItemState::Fix, 'reason_en' => 'Blurry'])->save();
        $second = $apps->attachPhoto($app, 'face', $this->upload($this->jpeg(120, 120)));

        $this->assertSame(ItemState::Updated, $second->state);
        $this->assertNotSame($firstPath, $second->file_path);
        Storage::disk('boda_kyc')->assertMissing($firstPath);
        Storage::disk('boda_kyc')->assertExists($second->file_path);
        $this->assertCount(1, Storage::disk('boda_kyc')->allFiles());
    }

    #[Test]
    public function a_refused_replacement_keeps_the_old_file(): void
    {
        $app = $this->application();
        $apps = app(Applications::class);
        $item = $apps->attachPhoto($app, 'bike', $this->upload($this->jpeg(100, 100)));

        try {
            $apps->attachPhoto($app, 'bike', $this->upload('text'));
            $this->fail('expected photo_type');
        } catch (PhotoRejected) {
        }

        Storage::disk('boda_kyc')->assertExists($item->file_path);
        $this->assertSame($item->file_path, $app->item('bike')->file_path);
    }

    #[Test]
    public function the_delete_helpers_remove_one_file_or_the_whole_application(): void
    {
        $app = $this->application();
        $apps = app(Applications::class);
        $face = $apps->attachPhoto($app, 'face', $this->upload($this->jpeg(50, 50)));
        $bike = $apps->attachPhoto($app, 'bike', $this->upload($this->jpeg(50, 50)));
        $other = app(Applications::class)->firstOrCreate('testing', '0722222222');
        $otherFace = $apps->attachPhoto($other, 'face', $this->upload($this->jpeg(50, 50)));

        $facePath = (string) $face->file_path;
        $this->store()->deleteItemFile($face);
        Storage::disk('boda_kyc')->assertMissing($facePath);
        $this->assertNull($face->refresh()->file_path);
        $this->assertNull($this->store()->read($face));
        Storage::disk('boda_kyc')->assertExists($bike->file_path);

        $this->store()->purgeApplicationFiles($app);
        Storage::disk('boda_kyc')->assertMissing($bike->file_path);
        Storage::disk('boda_kyc')->assertExists($otherFace->file_path);
    }
}
