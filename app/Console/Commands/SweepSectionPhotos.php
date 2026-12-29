<?php

namespace App\Console\Commands;

use App\Http\Services\AppServices\Invitation\CoverPhoto;
use App\Http\Services\AppServices\Invitation\SectionPhoto;
use App\Http\Services\AppServices\Invitation\SectionPhotoProcessor;
use App\Models\Events;
use Illuminate\Console\Command;

/**
 * Housekeeping of the photos behind sections: a job that has been `processing` too long (dead worker, lost job) is marked
 * `failed` so its place of the four is free again, and the originals that nobody will process any more (a failure between
 * writing the file and saving the job, a disk that could not delete) are removed. The originals disk should also have a
 * 1-day lifecycle rule on `zone-originals/`; this is the net under it.
 */
class SweepSectionPhotos extends Command
{
    protected $signature = 'invitation:sweep-section-photos';

    protected $description = 'Mark the stuck section-photo jobs as failed and delete the old originals waiting in the private disk';

    public function handle(SectionPhotoProcessor $processor): int
    {
        $stuck = 0;
        Events::query()
            ->whereRaw('template_config::text like ?', ['%"processing"%'])
            ->chunkById(100, function ($events) use ($processor, &$stuck) {
                foreach ($events as $event) {
                    foreach (CoverPhoto::ZONE_SECTIONS as $section) {
                        $settings = SectionPhoto::settings($event->template_config ?? [], $section);
                        if (SectionPhoto::isStale($settings)) {
                            $processor->fail($event->id, $section, (string) $settings['imageJob']['id'], 'timeout');
                            $stuck++;
                        }
                    }
                }
            });
        $this->info("Marked {$stuck} stuck photo job(s) as failed.");

        $problem = SectionPhoto::originalsDiskProblem();
        if ($problem !== null) {
            $this->warn("The disk of the originals is not safe ({$problem}): originals not swept.");

            return self::FAILURE;
        }

        $disk = SectionPhoto::originalsDisk();
        $limit = now()->subHours((int) config('invitation.zone.originals_ttl_hours'))->getTimestamp();
        $old = array_values(array_filter(
            $disk->allFiles(trim((string) config('invitation.zone.originals_dir'), '/')),
            fn (string $file) => $disk->lastModified($file) < $limit,
        ));
        if ($old !== []) {
            $disk->delete($old);
        }
        $this->info('Deleted ' . count($old) . ' old original(s).');

        return self::SUCCESS;
    }
}
