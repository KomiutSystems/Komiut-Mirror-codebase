<?php

declare(strict_types=1);

namespace App\Services\Boda\Onboarding;

use App\Models\Boda\BodaApplication;
use App\Models\Boda\BodaApplicationItem;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * KYC photos: sniffed, size-checked before decoding, re-encoded by GD (drops
 * EXIF/GPS and any polyglot payload), encrypted, stored under a server-made
 * name on disk boda_kyc. Never served directly.
 */
class PhotoStore
{
    public const DISK = 'boda_kyc';

    private const ALLOWED = ['image/jpeg', 'image/png'];

    public function __construct(private readonly DecodeSlots $slots = new DecodeSlots) {}

    /**
     * Steps 1-7: store the photo for this application. Returns the disk path.
     *
     * @throws PhotoRejected
     */
    public function put(BodaApplication|string $application, ?UploadedFile $file): string
    {
        $id = $application instanceof BodaApplication ? (string) $application->id : $application;
        $payload = Crypt::encryptString(base64_encode($this->toJpeg($file)));
        $path = 'applications/'.$id.'/'.Str::uuid()->toString().'.bin';

        $this->disk()->put($path, $payload);

        return $path;
    }

    /**
     * Steps 1-5: the validated photo as a fresh JPEG.
     *
     * @throws PhotoRejected
     */
    public function toJpeg(?UploadedFile $file): string
    {
        $cfg = (array) config('boda.onboarding');
        $maxBytes = (int) $cfg['photo_max_bytes'];

        if ($file === null) {
            throw new PhotoRejected('photo_unreadable');
        }
        if (! $file->isValid()) {
            throw new PhotoRejected(in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'photo_too_large' : 'photo_unreadable');
        }
        if ((int) $file->getSize() > $maxBytes) {
            throw new PhotoRejected('photo_too_large');
        }

        $bytes = @file_get_contents((string) $file->getRealPath());
        if (! is_string($bytes) || $bytes === '') {
            throw new PhotoRejected('photo_unreadable');
        }
        if (strlen($bytes) > $maxBytes) {
            throw new PhotoRejected('photo_too_large');
        }

        // The content decides, not the name or the Content-Type.
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (! in_array($mime, self::ALLOWED, true)) {
            throw new PhotoRejected('photo_type');
        }

        // Dimensions from the header, before any decode: no decompression bombs.
        $size = @getimagesizefromstring($bytes);
        if ($size === false || ! in_array($size[2] ?? null, [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
            throw new PhotoRejected('photo_unreadable');
        }
        [$w, $h] = [(int) $size[0], (int) $size[1]];
        if ($w < 1 || $h < 1) {
            throw new PhotoRejected('photo_unreadable');
        }
        if ($w > (int) $cfg['photo_max_side'] || $h > (int) $cfg['photo_max_side'] || $w * $h > (int) $cfg['photo_max_pixels']) {
            throw new PhotoRejected('photo_too_large');
        }

        // One of a few decode slots per host: each decode can take ~200 MB.
        return $this->slots->run(function () use ($bytes, $w, $h, $cfg): string {
            $previousLimit = $this->raiseMemoryLimit();
            try {
                return $this->reencode($bytes, $w, $h, (int) $cfg['photo_output_long_edge'], (int) $cfg['photo_jpeg_quality']);
            } finally {
                if ($previousLimit !== null) {
                    ini_set('memory_limit', $previousLimit);
                }
            }
        });
    }

    /** Decrypted JPEG bytes of an item (or a path), or null when there is no file. */
    public function read(BodaApplicationItem|string|null $itemOrPath): ?string
    {
        $path = $itemOrPath instanceof BodaApplicationItem ? $itemOrPath->file_path : $itemOrPath;
        if ($path === null || $path === '' || ! $this->disk()->exists($path)) {
            return null;
        }

        $raw = $this->disk()->get($path);
        if (! is_string($raw)) {
            return null;
        }
        $jpeg = base64_decode(Crypt::decryptString($raw), true);

        return $jpeg === false ? null : $jpeg;
    }

    public function exists(BodaApplicationItem $item): bool
    {
        return $item->hasFile() && $this->disk()->exists((string) $item->file_path);
    }

    /** Delete the item's file now and clear file_path. */
    public function deleteItemFile(BodaApplicationItem $item): void
    {
        $this->deletePath($item->file_path);
        if ($item->file_path !== null) {
            $item->forceFill(['file_path' => null])->save();
        }
    }

    public function deletePath(?string $path): void
    {
        if ($path !== null && $path !== '') {
            $this->disk()->delete($path);
        }
    }

    /** Every file of the application (its whole directory). Item rows are not touched. */
    public function purgeApplicationFiles(BodaApplication|string $application): void
    {
        $id = $application instanceof BodaApplication ? (string) $application->id : $application;
        if ($id !== '') {
            $this->disk()->deleteDirectory('applications/'.$id);
        }
    }

    private function disk(): Filesystem
    {
        return Storage::disk(self::DISK);
    }

    private function reencode(string $bytes, int $w, int $h, int $longEdge, int $quality): string
    {
        try {
            $img = @imagecreatefromstring($bytes);
        } catch (Throwable) {
            $img = false;
        }
        if ($img === false) {
            throw new PhotoRejected('photo_unreadable');
        }

        // GdImage frees itself when unset (imagedestroy is a deprecated no-op).
        if (max($w, $h) > $longEdge) {
            [$nw, $nh] = $w >= $h
                ? [$longEdge, max(1, (int) round($h * $longEdge / $w))]
                : [max(1, (int) round($w * $longEdge / $h)), $longEdge];
            $scaled = imagescale($img, $nw, $nh, IMG_BICUBIC);
            unset($img);
            if ($scaled === false) {
                throw new PhotoRejected('photo_unreadable');
            }
            $img = $scaled;
        }

        // Flatten onto white: a PNG's transparency would turn black in a JPEG.
        $out = imagecreatetruecolor(imagesx($img), imagesy($img));
        imagefill($out, 0, 0, (int) imagecolorallocate($out, 255, 255, 255));
        imagecopy($out, $img, 0, 0, 0, 0, imagesx($img), imagesy($img));
        unset($img);

        ob_start();
        $ok = imagejpeg($out, null, $quality);
        $jpeg = (string) ob_get_clean();
        unset($out);

        if (! $ok || $jpeg === '') {
            throw new PhotoRejected('photo_unreadable');
        }

        return $jpeg;
    }

    /** Returns the old limit if it was raised to 512M, else null. */
    private function raiseMemoryLimit(): ?string
    {
        $current = (string) ini_get('memory_limit');
        if ($current === '-1' || $this->bytes($current) >= 512 * 1024 * 1024) {
            return null;
        }

        return ini_set('memory_limit', '512M') === false ? null : $current;
    }

    private function bytes(string $limit): int
    {
        $n = (int) $limit;

        return match (strtolower(substr(trim($limit), -1))) {
            'g' => $n * 1024 ** 3,
            'm' => $n * 1024 ** 2,
            'k' => $n * 1024,
            default => $n,
        };
    }
}
