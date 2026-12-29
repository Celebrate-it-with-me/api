<?php

namespace App\Jobs;

use App\Http\Services\AppServices\Invitation\SectionPhotoProcessor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Processes the photo an organizer put behind a section: the variants, the placeholder and the tone. The upload waits in the
 * private originals disk; `SectionPhotoProcessor` does the work and never throws for a bad photo (the section says `failed`).
 */
class ProcessSectionPhoto implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(
        public readonly int $eventId,
        public readonly string $section,
        public readonly string $jobId,
    ) {
        $queue = config('invitation.zone.queue');
        if (is_string($queue) && $queue !== '') {
            $this->onQueue($queue);
        }
    }

    public function handle(SectionPhotoProcessor $processor): void
    {
        $processor->process($this->eventId, $this->section, $this->jobId);
    }

    /** The worker was killed or timed out: the section says `failed` instead of `processing` for ever. */
    public function failed(\Throwable $e): void
    {
        app(SectionPhotoProcessor::class)->fail($this->eventId, $this->section, $this->jobId);
    }
}
