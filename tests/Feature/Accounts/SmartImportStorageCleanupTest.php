<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\AccountImportBatch;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Services\AccountImportBatchService;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\SmartImport\SmartImportPreviewService;
use App\Modules\Accounts\Services\SmartImport\SmartImportStorageService;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Preview storage: the leak, and the rules that stop the fix becoming a new risk.
 *
 * `AccountImportBatchService::cleanup()` deleted the uploaded CSV and the batch row for
 * an expired preview, but never the JSONL row artifact — that file did not exist
 * when cleanup was written. Deleting the batch row removed the only pointer to it,
 * so the file was not merely leaked, it was unfindable. Measured before the fix:
 * three expired previews left three orphaned artifacts and nothing referring to
 * them.
 *
 * The dangerous half of the fix is the deleting. A cleanup that removes a file a
 * running apply is about to read is worse than the leak it replaces, so the tests
 * that matter most here are the ones asserting what it *refuses* to touch.
 */
final class SmartImportStorageCleanupTest extends TestCase
{
    use RefreshDatabase;

    private Classification $classification;

    private Entity $entity;

    private DistributionPlace $place;

    protected function setUp(): void
    {
        parent::setUp();

        // The import disk is a real directory shared across runs. Without an
        // isolated one these tests count files left by every previous run and by
        // the benchmark scripts, so a pass or a failure would mean nothing.
        Storage::fake('account_imports');

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->entity = new Entity;
        $this->entity->forceFill([
            'classification_id' => $this->classification->id, 'name' => 'المدير محمد',
        ])->save();
        $this->place = new DistributionPlace;
        $this->place->forceFill(['entity_id' => $this->entity->id, 'name' => 'مدرسة الزهور'])->save();
        app(DistributionPlacePublicCodeService::class)->backfill(true);
    }

    // -- the leak itself -------------------------------------------------------

    public function test_expiring_a_preview_removes_its_row_artifact_too(): void
    {
        $actor = $this->importer();
        $batch = $this->preview($actor);

        $this->assertTrue($this->artifactExists($batch), 'the preview produced no artifact to test with');

        $batch->forceFill(['expires_at' => now()->subHour()])->save();
        app(AccountImportBatchService::class)->cleanup();

        $this->assertFalse(
            $this->artifactExists($batch),
            'the row artifact outlived its batch — this is the original leak',
        );
    }

    public function test_no_artifact_is_left_without_a_batch_row(): void
    {
        // The compounding half of the bug: cleanup deletes the batch row, which is
        // the only thing that knows the artifact's reference. A leaked file with no
        // row pointing at it cannot be found by anything except a disk scan.
        $actor = $this->importer();
        foreach (range(1, 3) as $i) {
            $this->preview($actor, (string) (700000 + $i));
        }

        AccountImportBatch::query()->update(['expires_at' => now()->subHour()]);
        app(AccountImportBatchService::class)->cleanup();

        $this->assertSame(0, AccountImportBatch::query()->count());
        $this->assertSame(
            0,
            app(SmartImportStorageService::class)->scan()['orphan_artifacts'],
            'expired cleanup left orphaned artifacts behind',
        );
    }

    // -- what it must refuse to touch -----------------------------------------

    public function test_a_processing_batch_is_never_pruned_however_old(): void
    {
        // A live apply owns its artifact. A stale claim is a reporting problem,
        // not a deletion one — deleting underneath a running import is the one
        // failure worse than leaking.
        $actor = $this->importer();
        $batch = $this->preview($actor);
        $batch->forceFill([
            'status' => 'processing',
            'processing_started_at' => now()->subDays(7),
            'processing_claim_id' => bin2hex(random_bytes(16)),
            'expires_at' => now()->subDays(7),
        ])->save();

        app(SmartImportStorageService::class)->prune(apply: true);

        $this->assertTrue($this->artifactExists($batch), 'a processing batch had its artifact deleted');
    }

    public function test_a_batch_inside_its_rollback_window_is_never_pruned(): void
    {
        // The journal is what makes an import reversible, and the stored upload is
        // what a rollback re-reads. Pruning inside the window silently converts a
        // reversible import into an irreversible one.
        $actor = $this->importer();
        $batch = $this->preview($actor);
        $batch->forceFill([
            'status' => 'completed',
            'expires_at' => now()->subDay(),
            'rollback_expires_at' => now()->addDays(3),
        ])->save();

        app(SmartImportStorageService::class)->prune(apply: true);

        $this->assertTrue($this->artifactExists($batch), 'a reversible import lost its files');
    }

    public function test_an_unexpired_pending_preview_is_never_pruned(): void
    {
        $actor = $this->importer();
        $batch = $this->preview($actor);

        app(SmartImportStorageService::class)->prune(apply: true);

        $this->assertTrue($this->artifactExists($batch), 'a live preview was pruned');
    }

    // -- dry run is the default ------------------------------------------------

    public function test_a_dry_run_reports_without_deleting(): void
    {
        $actor = $this->importer();
        $batch = $this->preview($actor);
        $reference = $batch->reference;
        $batch->delete();

        $result = app(SmartImportStorageService::class)->prune(apply: false);

        $this->assertTrue($result['dry_run']);
        $this->assertSame(1, $result['orphan_artifacts']);
        $this->assertTrue(
            Storage::disk('account_imports')->exists("previews/{$reference}.rows.jsonl"),
            'a dry run deleted a file',
        );
    }

    public function test_apply_removes_exactly_what_the_dry_run_reported(): void
    {
        $actor = $this->importer();
        $batch = $this->preview($actor);
        $reference = $batch->reference;
        $batch->delete();

        $dry = app(SmartImportStorageService::class)->prune(apply: false);
        $applied = app(SmartImportStorageService::class)->prune(apply: true);

        $this->assertSame($dry['orphan_artifacts'], $applied['orphan_artifacts']);
        $this->assertSame($dry['orphan_uploads'], $applied['orphan_uploads']);
        $this->assertFalse(Storage::disk('account_imports')->exists("previews/{$reference}.rows.jsonl"));
    }

    public function test_pruning_twice_is_harmless(): void
    {
        $actor = $this->importer();
        $batch = $this->preview($actor);
        $batch->delete();

        app(SmartImportStorageService::class)->prune(apply: true);
        $second = app(SmartImportStorageService::class)->prune(apply: true);

        $this->assertSame(0, $second['orphan_artifacts']);
        $this->assertSame(0, $second['orphan_uploads']);
    }

    public function test_work_is_bounded_per_run(): void
    {
        // A cleanup on a large estate must not become the very long operation this
        // phase exists to eliminate.
        $actor = $this->importer();
        foreach (range(1, 5) as $i) {
            $this->preview($actor, (string) (800000 + $i))->delete();
        }

        $result = app(SmartImportStorageService::class)->prune(apply: true, limit: 2);

        $this->assertSame(2, $result['examined']);
    }

    // -- stuck batches are reported, not deleted -------------------------------

    public function test_a_stuck_batch_is_reported_rather_than_removed(): void
    {
        // The accounts it already wrote are real, and its journal is what makes
        // them reversible. Deleting the row would destroy the record of both.
        $actor = $this->importer();
        $batch = $this->preview($actor);
        $batch->forceFill([
            'status' => 'processing',
            'processing_started_at' => now()->subDays(2),
            'processing_claim_id' => bin2hex(random_bytes(16)),
            'last_completed_chunk' => 3,
        ])->save();

        $stuck = app(SmartImportStorageService::class)->stuckBatches();

        $this->assertCount(1, $stuck);
        $this->assertSame($batch->reference, $stuck[0]['reference']);
        $this->assertSame(3, $stuck[0]['chunks']);
        $this->assertTrue(AccountImportBatch::query()->where('reference', $batch->reference)->exists());
    }

    public function test_the_command_exits_non_zero_when_a_batch_is_stuck(): void
    {
        // So a scheduled run surfaces it instead of succeeding quietly.
        $actor = $this->importer();
        $batch = $this->preview($actor);
        $batch->forceFill([
            'status' => 'processing',
            'processing_started_at' => now()->subDays(2),
            'processing_claim_id' => bin2hex(random_bytes(16)),
        ])->save();

        $this->artisan('accounts:cleanup-smart-import-storage')->assertExitCode(1);
    }

    public function test_the_command_exits_zero_on_a_healthy_estate(): void
    {
        $this->artisan('accounts:cleanup-smart-import-storage')->assertExitCode(0);
    }

    public function test_the_audit_row_names_no_file(): void
    {
        // A preview reference is the key to somebody's import. Counts only.
        $actor = $this->importer();
        $batch = $this->preview($actor);
        $reference = $batch->reference;
        $batch->delete();

        app(SmartImportStorageService::class)->prune(apply: true);

        $entry = DB::table('audit_events')->where('action', 'smart_import.storage_pruned')->first();
        $this->assertNotNull($entry);
        $this->assertStringNotContainsString($reference, (string) $entry->metadata);
        $this->assertStringNotContainsString('.jsonl', (string) $entry->metadata);
    }

    // -- helpers ---------------------------------------------------------------

    private function artifactExists(AccountImportBatch $batch): bool
    {
        return Storage::disk('account_imports')->exists("previews/{$batch->reference}.rows.jsonl");
    }

    private function preview(User $actor, string $number = '700'): AccountImportBatch
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'st-');
        file_put_contents(
            $path,
            "رقم الحساب,التصنيف,الجهة,مكان التوزيع\n"
            ."{$number},شركة الشام,المدير محمد,مدرسة الزهور\n",
        );

        return app(SmartImportPreviewService::class)->create(
            $actor,
            new UploadedFile($path, 'x.csv', 'text/csv', null, true),
            AccountImportBatch::MODE_UPSERT,
        )['batch'];
    }

    private function importer(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user, PlatformPermissionService::ACCOUNTS_IMPORT, new GrantExplicitPermissionCommand,
        );

        return $user->fresh();
    }
}
