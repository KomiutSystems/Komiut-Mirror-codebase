<?php

declare(strict_types=1);

namespace App\Services\Boda\Onboarding;

use Throwable;

/**
 * A per-host pool of photo-decode slots (flock on files in decode_slot_dir), so
 * parallel uploads can't each grow a worker to hundreds of MB at once. No free
 * slot is PhotoRejected('busy'), a 429.
 */
class DecodeSlots
{
    private static bool $reported = false;

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     *
     * @throws PhotoRejected
     */
    public function run(callable $work): mixed
    {
        $slot = $this->acquire();
        try {
            return $work();
        } finally {
            if (is_resource($slot)) {
                flock($slot, LOCK_UN);
                fclose($slot);
            }
        }
    }

    /**
     * A held slot, true when slots can't be used here (fail open, reported), or
     * PhotoRejected('busy') when every slot is taken.
     *
     * @return resource|true
     */
    private function acquire(): mixed
    {
        $dir = (string) config('boda.onboarding.decode_slot_dir');
        $slots = max(1, (int) config('boda.onboarding.decode_slots', 2));

        if ($dir === '' || (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir))) {
            $this->reportOnce(new \RuntimeException('boda decode slots: no usable directory'));

            return true;
        }

        $opened = false;
        for ($i = 0; $i < $slots; $i++) {
            $handle = @fopen($dir.DIRECTORY_SEPARATOR.'slot-'.$i.'.lock', 'c');
            if ($handle === false) {
                continue;
            }
            $opened = true;
            if (flock($handle, LOCK_EX | LOCK_NB)) {
                return $handle;
            }
            fclose($handle);
        }

        if (! $opened) {
            $this->reportOnce(new \RuntimeException('boda decode slots: cannot open slot files'));

            return true;
        }

        throw new PhotoRejected('busy');
    }

    private function reportOnce(Throwable $e): void
    {
        if (! self::$reported) {
            self::$reported = true;
            report($e);
        }
    }
}
