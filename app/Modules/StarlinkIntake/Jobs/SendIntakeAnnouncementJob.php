<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Jobs;

use App\Modules\StarlinkIntake\Models\IntakeAnnouncementRun;
use App\Modules\StarlinkIntake\Services\IntakeAnnouncementService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Sends one run of an announcement.
 *
 * `runId` is null only for a job queued before runs existed: it carried the
 * announcement alone, and its deliveries became that announcement's latest
 * send run when the migration made runs of them.
 */
final class SendIntakeAnnouncementJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    /** A declared default rather than a promoted one: an old payload lacks it. */
    public ?int $runId = null;

    public function __construct(public readonly int $announcementId, ?int $runId = null)
    {
        $this->runId = $runId;
    }

    public function handle(IntakeAnnouncementService $service): void
    {
        $run = IntakeAnnouncementRun::query()
            ->where('announcement_id', $this->announcementId)
            ->when($this->runId !== null, fn ($q) => $q->whereKey($this->runId))
            ->when($this->runId === null, fn ($q) => $q->where('kind', IntakeAnnouncementRun::KIND_SEND)->orderByDesc('id'))
            ->first();
        if ($run === null) {
            return;
        }

        $service->processRun($run);
    }
}
