<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Models\User;
use App\Modules\ExcelLab\Models\ExcelJob;
use App\Modules\ExcelLab\Services\Audit\ExcelAuditActions;
use App\Modules\ExcelLab\Services\ExcelJobService;
use App\Platform\Audit\AuditEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * Ownership / cross-user discipline at the SERVICE layer (Phase 0 ships
 * no controllers yet). Excel-Lab-specific guarantees:
 *
 *   - A non-owner querying another user's job sees a 404-style
 *     `job_not_found` error (NOT 403 — leaking existence is the bug).
 *   - Admin can reach across users; every cross-user touch fires a
 *     `cross_user_*` audit row carrying `cross_user=true`.
 */
class OwnershipTest extends TestCase
{
    use RefreshDatabase;

    public function test_non_owner_cannot_view_anothers_job(): void
    {
        [$alice, $bob] = $this->twoUsers();
        $job = $this->makeJob($alice);

        /** @var ExcelJobService $service */
        $service = app(ExcelJobService::class);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('job_not_found');
        $service->assertCanView($job, $bob);
    }

    public function test_owner_can_view_own_job(): void
    {
        [$alice, ] = $this->twoUsers();
        $job = $this->makeJob($alice);

        /** @var ExcelJobService $service */
        $service = app(ExcelJobService::class);

        $service->assertCanView($job, $alice);
        $this->assertTrue(true, 'No exception was thrown — owner is allowed.');
    }

    public function test_admin_passes_assertCanView_for_foreign_job(): void
    {
        [$alice, ] = $this->twoUsers();
        $admin = User::factory()->create(['email' => 'excel-lab-admin@example.test']);
        $admin->forceFill(['is_admin' => true])->save();

        $job = $this->makeJob($alice);

        /** @var ExcelJobService $service */
        $service = app(ExcelJobService::class);
        $service->assertCanView($job, $admin);
        $this->assertTrue(true, 'Admin must traverse cross-user without exception.');
    }

    public function test_cross_user_audit_row_fires_with_cross_user_flag(): void
    {
        [$alice, ] = $this->twoUsers();
        $admin = User::factory()->create(['email' => 'excel-lab-admin2@example.test']);
        $admin->forceFill(['is_admin' => true])->save();

        $job = $this->makeJob($alice);

        /** @var ExcelJobService $service */
        $service = app(ExcelJobService::class);
        $service->recordCrossUserAccess($job, $admin, ExcelAuditActions::JOB_CROSS_USER_DOWNLOAD);

        $row = AuditEvent::query()
            ->where('action', ExcelAuditActions::JOB_CROSS_USER_DOWNLOAD)
            ->orderByDesc('id')
            ->first();

        $this->assertNotNull($row, 'cross_user_download audit row must be written.');
        $this->assertTrue((bool) ($row->metadata['cross_user'] ?? false));
        $this->assertSame($job->uuid, $row->metadata['job_uuid'] ?? null);
    }

    public function test_recordCrossUserAccess_is_a_noop_when_actor_is_owner(): void
    {
        [$alice, ] = $this->twoUsers();
        $job = $this->makeJob($alice);

        $beforeCount = AuditEvent::count();
        app(ExcelJobService::class)->recordCrossUserAccess($job, $alice, ExcelAuditActions::JOB_CROSS_USER_DOWNLOAD);
        $afterCount = AuditEvent::count();

        $this->assertSame(
            $beforeCount,
            $afterCount,
            'Owner-on-own-job must NOT produce a cross_user_* audit row.',
        );
    }

    /**
     * @return array{0: User, 1: User}
     */
    private function twoUsers(): array
    {
        $alice = User::factory()->create(['email' => 'excel-lab-alice@example.test']);
        $bob   = User::factory()->create(['email' => 'excel-lab-bob@example.test']);
        return [$alice, $bob];
    }

    private function makeJob(User $owner): ExcelJob
    {
        $job = new ExcelJob();
        $job->forceFill([
            'uuid'                => '550e8400-e29b-41d4-a716-446655440000',
            'user_id'             => $owner->getKey(),
            'format_key'          => 'noop-v1',
            'format_version'      => '1',
            'state'               => ExcelJob::STATE_QUEUED,
            'input_filename_hash' => str_repeat('a', 64),
            'input_size_bytes'    => 0,
            'input_extension'     => 'txt',
        ])->save();
        return $job->fresh() ?? $job;
    }
}
