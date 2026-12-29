<?php

namespace App\Http\Services\AppServices\Invitation;

use App\Models\Events;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Encoders\AvifEncoder;
use Intervention\Image\Encoders\PngEncoder;
use Intervention\Image\Encoders\WebpEncoder;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageInterface;
use Thumbhash\Thumbhash;

use function Thumbhash\extract_size_and_pixels_with_gd;

/**
 * The work of the queued job that turns an uploaded photo into what an invitation shows (docs/plans/section-photo-backgrounds-plan.md):
 * WebP at 480, 960 and 1440 px (AVIF too when the runtime encodes it), a ThumbHash placeholder, the tone of the band where
 * the text goes, saved into the section's settings; then the upload is deleted. The photo that was there before is kept
 * until the new one is ready. When anything fails the section keeps its previous photo and says `failed`.
 *
 * The upload was already validated (type from the bytes, size, pixels) by `CoverPhoto::inspect` when it arrived.
 */
final class SectionPhotoProcessor
{
    private const CONFIG_MAX_BYTES = 16384;

    public function __construct(
        private readonly ImageManager $images,
        private readonly CoverPhoto $cover,
        private readonly EditableBinding $binding,
    ) {}

    public function process(int $eventId, string $section, string $jobId): void
    {
        $original = SectionPhoto::originalPath($eventId, $jobId);
        $written = [];

        try {
            if (! $this->isCurrent($eventId, $section, $jobId)) {
                // Replaced or removed while it waited: nothing to make.
                $this->dropOriginal($original);

                return;
            }
            $source = SectionPhoto::originalsDisk()->get($original);
            if (! is_string($source) || $source === '') {
                throw new \RuntimeException('original_missing');
            }
            $info = @getimagesizefromstring($source);
            if ($info === false) {
                throw new \RuntimeException('original_unreadable');
            }
            $this->cover->reserveMemory($info[0], $info[1]);

            $image = $this->images->decodeBinary($source)->orient();
            unset($source);
            $widths = (array) config('invitation.zone.widths');
            $main = (clone $image)->scaleDown(width: (int) max($widths));
            $path = sprintf('images/event/%d/%s/%s-%dx%d.webp', $eventId, CoverPhoto::folderFor($section), $jobId, $main->width(), $main->height());
            $base = substr($path, 0, -strlen('.webp'));

            $sizes = [$path => $main, "{$base}-thumb.webp" => (clone $image)->scaleDown(width: (int) min($widths))];
            if ($main->width() > 960) {
                $sizes["{$base}-960.webp"] = (clone $image)->scaleDown(width: 960);
            }
            $hash = $this->placeholder($image);
            $avif = ImageCapabilities::avif();

            $disk = Storage::disk(CoverPhoto::DISK);
            $cache = 'public, max-age=31536000, immutable';
            foreach ($sizes as $file => $picture) {
                $disk->put($file, (string) $picture->encode(new WebpEncoder(quality: (int) config('invitation.zone.quality'))), ['visibility' => 'public', 'ContentType' => 'image/webp', 'CacheControl' => $cache]);
                $written[] = $file;
                if ($avif) {
                    $target = substr($file, 0, -strlen('.webp')) . '.avif';
                    $disk->put($target, (string) $picture->encode(new AvifEncoder(quality: (int) config('invitation.zone.avif_quality'))), ['visibility' => 'public', 'ContentType' => 'image/avif', 'CacheControl' => $cache]);
                    $written[] = $target;
                }
            }

            $previous = $this->commit($eventId, $section, $jobId, $path, ['th' => $hash['hash'], 'tone' => $hash['tone'], 'lum' => $hash['lum'], 'avif' => $avif]);
            if ($previous === false) {
                // Not the current photo any more: what was written is garbage.
                $disk->delete($written);
            } elseif (is_string($previous) && ($old = CoverPhoto::pathFor($previous, $eventId, $section)) !== null && $old !== $path) {
                $this->cover->delete($old);
            }
        } catch (\Throwable $e) {
            $this->cleanup($written);
            $this->fail($eventId, $section, $jobId, $e instanceof \RuntimeException && $e->getMessage() === 'config_too_large' ? 'config_too_large' : 'processing_failed');
            // No personal data in the log: the kind of failure and the ids, never the photo.
            Log::warning('section_photo_failed', ['event' => $eventId, 'section' => $section, 'error' => $e::class]);
        } finally {
            $this->dropOriginal($original);
        }
    }

    /** Marks the job as failed, when it is still the current one. The previous photo, if any, stays. */
    public function fail(int $eventId, string $section, string $jobId, string $code = 'processing_failed'): void
    {
        try {
            DB::transaction(function () use ($eventId, $section, $jobId, $code) {
                $row = Events::query()->whereKey($eventId)->lockForUpdate()->first();
                if ($row === null || (SectionPhoto::settings($row->template_config ?? [], $section)['imageJob']['id'] ?? null) !== $jobId) {
                    return;
                }
                $row->template_config = $this->binding->merge($row->template_config ?? [], $this->fragment($section, ['imageJob' => ['id' => $jobId, 'status' => 'failed', 'code' => $code, 'at' => null]]));
                $row->save();
            });
        } catch (\Throwable $e) {
            Log::warning('section_photo_fail_mark_failed', ['event' => $eventId, 'section' => $section, 'error' => $e::class]);
        }
        $this->dropOriginal(SectionPhoto::originalPath($eventId, $jobId));
    }

    /**
     * Saves the processed photo into the section. Returns the stored value of the photo it replaces (`upload:...`, or null
     * when there was none), or `false` when this job is no longer the current one.
     *
     * @param  array{th: string, tone: string, lum: int, avif: bool}  $meta
     */
    private function commit(int $eventId, string $section, string $jobId, string $path, array $meta): string|false|null
    {
        return DB::transaction(function () use ($eventId, $section, $jobId, $path, $meta) {
            $row = Events::query()->whereKey($eventId)->lockForUpdate()->first();
            $settings = $row === null ? [] : SectionPhoto::settings($row->template_config ?? [], $section);
            if ($row === null || ($settings['imageJob']['id'] ?? null) !== $jobId) {
                return false;
            }
            $previous = is_string($settings['image'] ?? null) ? $settings['image'] : null;
            $config = $this->binding->merge($row->template_config ?? [], $this->fragment($section, [
                'image' => CoverPhoto::PREFIX . $path,
                'imageMeta' => $meta,
                'imageJob' => null,
            ]));
            if (strlen((string) json_encode($config)) > self::CONFIG_MAX_BYTES) {
                throw new \RuntimeException('config_too_large');
            }
            $row->template_config = $config;
            $row->save();

            return $previous;
        });
    }

    private function isCurrent(int $eventId, string $section, string $jobId): bool
    {
        $row = Events::query()->find($eventId);

        return $row !== null && (SectionPhoto::settings($row->template_config ?? [], $section)['imageJob']['id'] ?? null) === $jobId;
    }

    /** @param array<string, mixed> $settings @return array<string, mixed> */
    private function fragment(string $section, array $settings): array
    {
        return ['sections' => [['type' => $section, 'settings' => $settings]]];
    }

    /**
     * The ThumbHash of the picture and the tone of the band where the text goes (the middle third of its height): the mean
     * luminance, 0-100, and `light` from 50 up.
     *
     * @return array{hash: string, tone: string, lum: int}
     */
    private function placeholder(ImageInterface $image): array
    {
        $small = (string) (clone $image)->scaleDown(100, 100)->encode(new PngEncoder);
        [$w, $h, $pixels] = extract_size_and_pixels_with_gd($small);
        $hash = Thumbhash::convertHashToString(Thumbhash::RGBAToHash($w, $h, $pixels));

        $from = (int) floor($h / 3);
        $to = max($from + 1, (int) ceil($h * 2 / 3));
        $sum = 0.0;
        $count = 0;
        for ($y = $from; $y < $to && $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $i = ($y * $w + $x) * 4;
                $sum += 0.2126 * $pixels[$i] + 0.7152 * $pixels[$i + 1] + 0.0722 * $pixels[$i + 2];
                $count++;
            }
        }
        $lum = $count === 0 ? 50 : (int) round($sum / $count / 255 * 100);

        return ['hash' => $hash, 'tone' => $lum >= 50 ? 'light' : 'dark', 'lum' => max(0, min(100, $lum))];
    }

    /** @param list<string> $files */
    private function cleanup(array $files): void
    {
        if ($files === []) {
            return;
        }
        try {
            Storage::disk(CoverPhoto::DISK)->delete($files);
        } catch (\Throwable) {
            // A file that cannot be removed now is swept with the event.
        }
    }

    private function dropOriginal(string $original): void
    {
        try {
            SectionPhoto::originalsDisk()->delete($original);
        } catch (\Throwable) {
        }
    }
}
