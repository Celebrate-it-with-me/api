<?php

namespace App\Http\Services\AppServices\Invitation;

use Intervention\Image\Encoders\AvifEncoder;
use Intervention\Image\ImageManager;

/**
 * What the image engine of this runtime can encode. AVIF is optional: it is used only when the engine really produces it
 * (checked once per process by encoding a 2x2 picture), so a host whose PHP/GD/Imagick has no AVIF encoder keeps working
 * with WebP alone.
 */
final class ImageCapabilities
{
    private static ?bool $avif = null;

    public static function avif(): bool
    {
        if (self::$avif !== null) {
            return self::$avif;
        }
        if (config('invitation.zone.avif') === false) {
            return self::$avif = false;
        }

        try {
            $bytes = (string) app(ImageManager::class)->createImage(2, 2)->encode(new AvifEncoder(quality: 50));

            // An AVIF file starts with an ISO box: size, then `ftyp`, then the brand `avif` (or `avis`).
            return self::$avif = strlen($bytes) > 12 && substr($bytes, 4, 4) === 'ftyp' && in_array(substr($bytes, 8, 4), ['avif', 'avis'], true);
        } catch (\Throwable) {
            return self::$avif = false;
        }
    }

    /** For tests: forget what was detected. */
    public static function forget(): void
    {
        self::$avif = null;
    }
}
