<?php

declare(strict_types=1);

namespace Tests\Feature\Boda\Onboarding;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The image (prod and staging build the root Dockerfile) loads no php.ini, so
 * PHP's built-in upload_max_filesize of 2M would refuse most phone photos as
 * photo_too_large. Tests build UploadedFile directly and never see that limit.
 */
final class UploadLimitsTest extends TestCase
{
    private static function bytes(string $size): int
    {
        $n = (int) $size;

        return match (strtoupper(substr($size, -1))) {
            'G' => $n * 1024 ** 3,
            'M' => $n * 1024 ** 2,
            'K' => $n * 1024,
            default => $n,
        };
    }

    private static function setting(string $file, string $pattern): ?int
    {
        $text = (string) file_get_contents(base_path($file));

        return preg_match($pattern, $text, $m) === 1 ? self::bytes($m[1]) : null;
    }

    #[Test]
    public function the_image_lets_a_full_size_kyc_photo_through_php_and_nginx(): void
    {
        $photo = (int) config('boda.onboarding.photo_max_bytes');
        $upload = self::setting('Dockerfile', "/echo 'upload_max_filesize=(\\d+[KMG]?)'/i");
        $post = self::setting('Dockerfile', "/echo 'post_max_size=(\\d+[KMG]?)'/i");
        $nginx = self::setting('Docker/prod/nginx.conf', '/client_max_body_size\s+(\d+[KMG]?);/i');

        $this->assertNotNull($upload, 'the Dockerfile must set upload_max_filesize');
        $this->assertNotNull($post, 'the Dockerfile must set post_max_size');
        $this->assertGreaterThanOrEqual($photo, $upload);
        // The multipart body is the photo plus a little framing.
        $this->assertGreaterThan($photo, $post);
        $this->assertGreaterThan($photo, (int) $nginx);
    }
}
