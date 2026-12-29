<?php

namespace App\Http\Services\AppServices\Invitation;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * The photo an organizer puts behind a section, as `events.template_config` keeps it (section `settings`):
 *
 *  - `image`      `upload:<path>` of the processed 1440 px WebP (only when a photo is ready)
 *  - `focus`      `"NN% NN%"`, the point of the photo that must stay in view
 *  - `imageMeta`  `{th, tone, lum, avif}` measured by the job: ThumbHash (base64), `light|dark`, 0-100, whether AVIF files exist
 *  - `imageJob`   `{id, status: processing|failed, code?, at?}` (`at`: unix time the job was queued) while a new photo is being processed (or when it failed); the photo
 *                 that was there before stays in `image` until the new one is ready
 *  - `veil`       `soft|medium|strong`, how much veil the organizer wants (the template decides what each means)
 *
 * Only the server writes `imageMeta` and `imageJob`; the PATCH of fields never can.
 */
final class SectionPhoto
{
    public const VEILS = ['soft', 'medium', 'strong'];

    /** Keys of a section's `settings` that belong to a photo field besides its `image` and `focus`. */
    public const EXTRA_SETTINGS = ['imageMeta', 'imageJob', 'veil'];

    public const JOB_ID = '/^[0-9a-z]{26}$/';

    public const THUMBHASH = '/^[A-Za-z0-9+\/]{8,64}$/';

    /** @param array<string, mixed> $config @return array<string, mixed> the `settings` of a section */
    public static function settings(array $config, string $section): array
    {
        foreach ((array) ($config['sections'] ?? []) as $s) {
            if (is_array($s) && ($s['type'] ?? null) === $section && is_array($s['settings'] ?? null)) {
                return $s['settings'];
            }
        }

        return [];
    }

    /** @param array<string, mixed> $settings the valid stored path of the photo of this section of this event, or null */
    public static function path(array $settings, int $eventId, string $section): ?string
    {
        $value = $settings['image'] ?? null;

        return is_string($value) ? CoverPhoto::pathFor($value, $eventId, $section) : null;
    }

    /** @return list<string> sections of the config that hold a stored photo or one being processed (declared by the template or not) */
    public static function used(array $config, int $eventId): array
    {
        $used = [];
        foreach (CoverPhoto::ZONE_SECTIONS as $section) {
            $settings = self::settings($config, $section);
            if (self::path($settings, $eventId, $section) !== null || self::isProcessing($settings)) {
                $used[] = $section;
            }
        }

        return $used;
    }

    /** A job that is `processing` and not stale yet. @param array<string, mixed> $settings */
    public static function isProcessing(array $settings): bool
    {
        return ($settings['imageJob']['status'] ?? null) === 'processing' && ! self::isStale($settings);
    }

    /**
     * A job `processing` for longer than `invitation.zone.stale_minutes` (the worker died, the job was lost): it is taken as
     * failed and its place is free. A job without a time (`at`) is never stale: there is nothing to measure.
     *
     * @param  array<string, mixed>  $settings
     */
    public static function isStale(array $settings, ?int $now = null): bool
    {
        $job = $settings['imageJob'] ?? null;
        if (! is_array($job) || ($job['status'] ?? null) !== 'processing' || ! is_int($job['at'] ?? null)) {
            return false;
        }

        return ($now ?? time()) - $job['at'] > (int) config('invitation.zone.stale_minutes') * 60;
    }

    /** @param array<string, mixed> $settings @return 'none'|'processing'|'ready'|'failed' */
    public static function status(array $settings, int $eventId, string $section): string
    {
        if (self::isProcessing($settings)) {
            return 'processing';
        }
        if (($settings['imageJob']['status'] ?? null) === 'failed' || self::isStale($settings)) {
            return 'failed';
        }

        return self::path($settings, $eventId, $section) === null ? 'none' : 'ready';
    }

    /** @param array<string, mixed> $settings @return array{th: ?string, tone: ?string, lum: ?int, avif: bool} */
    public static function meta(array $settings): array
    {
        $meta = is_array($settings['imageMeta'] ?? null) ? $settings['imageMeta'] : [];

        return [
            'th' => is_string($meta['th'] ?? null) && preg_match(self::THUMBHASH, $meta['th']) === 1 ? $meta['th'] : null,
            'tone' => in_array($meta['tone'] ?? null, ['light', 'dark'], true) ? $meta['tone'] : null,
            'lum' => is_int($meta['lum'] ?? null) && $meta['lum'] >= 0 && $meta['lum'] <= 100 ? $meta['lum'] : null,
            'avif' => ($meta['avif'] ?? false) === true,
        ];
    }

    /**
     * `{url, w}` of every size of a stored photo, smallest first. The sizes follow from the width in the name: 480 px (or the
     * whole picture when it is narrower), 960 px when the picture is wider than that, and the main file.
     *
     * @return list<array{url: string, w: int}>
     */
    public static function srcset(string $path, bool $avif = false): array
    {
        $size = CoverPhoto::dimensions($path);
        if ($size === null) {
            return [];
        }
        $disk = Storage::disk(CoverPhoto::DISK);
        $base = substr($path, 0, -strlen('.webp'));
        $ext = $avif ? 'avif' : 'webp';
        $main = $size['width'];
        $set = $main > 480 ? [['url' => $disk->url("{$base}-thumb.{$ext}"), 'w' => 480]] : [];
        if ($main > 960) {
            $set[] = ['url' => $disk->url("{$base}-960.{$ext}"), 'w' => 960];
        }
        $set[] = ['url' => $disk->url("{$base}.{$ext}"), 'w' => $main];

        return $set;
    }

    /**
     * What the editor shows for the field: the photo and the state of the job. `null` when there is nothing at all.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>|null
     */
    public static function editorValue(array $settings, int $eventId, string $section): ?array
    {
        $status = self::status($settings, $eventId, $section);
        if ($status === 'none') {
            return null;
        }
        $focus = $settings['focus'] ?? null;
        $path = self::path($settings, $eventId, $section);
        $value = [
            'status' => $status,
            'url' => null, 'thumbUrl' => null, 'width' => null, 'height' => null,
            'focus' => is_string($focus) ? $focus : null,
            'veil' => in_array($settings['veil'] ?? null, self::VEILS, true) ? $settings['veil'] : null,
            'thumbhash' => null, 'tone' => null, 'luminance' => null,
        ];
        if ($path !== null) {
            $size = CoverPhoto::dimensions($path);
            $meta = self::meta($settings);
            $disk = Storage::disk(CoverPhoto::DISK);
            $value = array_merge($value, [
                'url' => $disk->url($path),
                'thumbUrl' => $disk->url(CoverPhoto::thumbPath($path)),
                'width' => $size['width'] ?? null,
                'height' => $size['height'] ?? null,
                'thumbhash' => $meta['th'],
                'tone' => $meta['tone'],
                'luminance' => $meta['lum'],
            ]);
        }
        if ($status === 'failed') {
            $code = $settings['imageJob']['code'] ?? null;
            $value['error'] = is_string($code) ? $code : 'processing_failed';
        }

        return $value;
    }

    /**
     * `section.image` of the public invitation. Only for a ready photo; the key is absent otherwise.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>|null
     */
    public static function publicImage(array $settings, int $eventId, string $section): ?array
    {
        $path = self::path($settings, $eventId, $section);
        $size = $path === null ? null : CoverPhoto::dimensions($path);
        if ($path === null || $size === null) {
            return null;
        }
        $meta = self::meta($settings);
        $disk = Storage::disk(CoverPhoto::DISK);
        $focus = $settings['focus'] ?? null;
        $image = [
            'url' => $disk->url($path),
            'thumbUrl' => $disk->url(CoverPhoto::thumbPath($path)),
            'srcset' => self::srcset($path),
        ];
        if ($meta['avif']) {
            $image['srcsetAvif'] = self::srcset($path, true);
        }

        return $image + [
            'thumbhash' => $meta['th'],
            'tone' => $meta['tone'],
            'luminance' => $meta['lum'],
            'width' => $size['width'],
            'height' => $size['height'],
            'focus' => is_string($focus) && preg_match('/^\d{1,3}% \d{1,3}%$/', $focus) === 1 ? $focus : null,
            'veil' => in_array($settings['veil'] ?? null, self::VEILS, true) ? $settings['veil'] : null,
        ];
    }

    /** Where the upload waits for the job: private, one folder per event. */
    public static function originalPath(int $eventId, string $jobId): string
    {
        return trim((string) config('invitation.zone.originals_dir'), '/') . "/{$eventId}/{$jobId}";
    }

    /**
     * The private disk of the originals. They are not recoded (EXIF, GPS, maybe minors): the disk must never be public.
     *
     * @throws \RuntimeException `originals_disk_unsafe:<problem>` when `originalsDiskProblem()` finds one
     */
    public static function originalsDisk(): Filesystem
    {
        $problem = self::originalsDiskProblem();
        if ($problem !== null) {
            throw new \RuntimeException("originals_disk_unsafe:{$problem}");
        }

        return Storage::disk((string) config('invitation.zone.originals_disk'));
    }

    /**
     * Why the disk of the originals cannot be trusted to be private, or null when it can: `unknown_disk`, `bucket_missing`,
     * `public_disk` (it is one of the public disks) or `shares_public_bucket` (same bucket and endpoint as a disk that has a
     * public URL, as `r2_private` does when `R2_PRIVATE_BUCKET` is not set). A local disk is private unless it is served.
     */
    public static function originalsDiskProblem(): ?string
    {
        $name = (string) config('invitation.zone.originals_disk');
        $disk = config("filesystems.disks.{$name}");
        if (! is_array($disk)) {
            return 'unknown_disk';
        }
        if (in_array($name, ['public', 'event-media', 'template-packages', 'sweet-memories', 'r2', (string) config('filesystems.media_disk')], true)) {
            return 'public_disk';
        }
        if (($disk['driver'] ?? null) === 'local') {
            return ($disk['visibility'] ?? null) === 'public' ? 'public_disk' : null;
        }
        if (blank($disk['bucket'] ?? null)) {
            return 'bucket_missing';
        }
        foreach ((array) config('filesystems.disks') as $other => $config) {
            if ($other !== $name && is_array($config) && ($config['driver'] ?? null) === 's3' && ($config['bucket'] ?? null) === $disk['bucket']
                && ($config['endpoint'] ?? null) === ($disk['endpoint'] ?? null) && ! blank($config['url'] ?? null) && $other !== 'r2_private') {
                return 'shares_public_bucket';
            }
        }

        return null;
    }
}
