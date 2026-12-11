<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\AccountImportBatch;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\SmartImport\SmartImportApplyService;
use App\Modules\Accounts\Services\SmartImport\SmartImportPreviewService;
use App\Modules\Accounts\Services\SmartImport\SmartImportRowLimitExceeded;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Preview and apply have separate row budgets.
 *
 * They are different operations wearing the same word. A preview reads and
 * reports — 10,000 rows costs 2.0 s and 271 queries. An apply *writes*: the same
 * file costs 40.6 s and roughly 20,100 writes, which is outside any request budget
 * and whose failure mode is the worst available, because a request killed
 * mid-apply leaves a batch holding a claim that never expires.
 *
 * So the file may still be inspected whole, and only the writing half is capped.
 *
 * The check that matters is *where* it happens: before the claim, before the
 * hierarchy stage, before any mutation. A limit enforced after work has begun is
 * not a limit, it is a partial import with an error message.
 */
final class SmartImportApplyRowLimitTest extends TestCase
{
    use RefreshDatabase;

    private Classification $classification;

    private Entity $entity;

    private DistributionPlace $place;

    protected function setUp(): void
    {
        parent::setUp();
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

    public function test_a_batch_at_the_apply_limit_succeeds(): void
    {
        config(['accounts.smart_import.apply_max_rows' => 10]);
        $actor = $this->importer();
        $batch = $this->preview($actor, 10);

        $result = app(SmartImportApplyService::class)->apply($actor, $batch->reference);

        $this->assertSame('completed', $result['status']);
        $this->assertSame(10, $result['accounts']['inserted']);
    }

    public function test_a_batch_one_row_over_the_limit_is_refused(): void
    {
        config(['accounts.smart_import.apply_max_rows' => 10]);
        $actor = $this->importer();
        $batch = $this->preview($actor, 11);

        try {
            app(SmartImportApplyService::class)->apply($actor, $batch->reference);
            $this->fail('an oversized batch was applied');
        } catch (SmartImportRowLimitExceeded $e) {
            $this->assertSame(11, $e->rows);
            $this->assertSame(10, $e->limit);
        }
    }

    public function test_a_refused_batch_leaves_absolutely_nothing_behind(): void
    {
        // The reason the check sits before the claim. An oversized batch must cost
        // nothing: no accounts, no hierarchy, no journal, no claim, and the batch
        // still pending so a smaller re-upload is the operator's next step rather
        // than a cleanup.
        config(['accounts.smart_import.apply_max_rows' => 5]);
        $actor = $this->importer();
        $batch = $this->preview($actor, 12, withNewHierarchy: true);

        $before = $this->snapshot();

        try {
            app(SmartImportApplyService::class)->apply($actor, $batch->reference);
        } catch (SmartImportRowLimitExceeded) {
            // expected
        }

        $this->assertSame($before, $this->snapshot(), 'a refused apply mutated something');

        $fresh = $batch->fresh();
        $this->assertSame('pending', $fresh->status, 'the batch was moved out of pending');
        $this->assertNull($fresh->processing_claim_id, 'a claim was taken for a batch that cannot apply');
        $this->assertSame(0, (int) $fresh->last_completed_chunk);
    }

    public function test_a_batch_previewed_under_a_higher_limit_is_still_refused(): void
    {
        // The preview is a description, not a permit — and that applies to size
        // exactly as it applies to authority. A batch created while the limit was
        // generous must not become applicable by virtue of being old.
        $actor = $this->importer();
        config(['accounts.smart_import.apply_max_rows' => 100]);
        $batch = $this->preview($actor, 20);

        config(['accounts.smart_import.apply_max_rows' => 10]);

        $this->expectException(SmartImportRowLimitExceeded::class);
        app(SmartImportApplyService::class)->apply($actor, $batch->reference);
    }

    public function test_the_limit_does_not_stop_a_large_preview(): void
    {
        // Reading the whole file is still supported. Only the writing half is
        // capped, so an operator can see what a large file contains before
        // deciding how to split it.
        config([
            'accounts.smart_import.apply_max_rows' => 5,
            'accounts.smart_import.preview_max_rows' => 10000,
        ]);
        $actor = $this->importer();

        $batch = $this->preview($actor, 40);

        $this->assertSame(40, $batch->summary['rows']);
        $this->assertSame(40, $batch->summary['valid']);
    }

    public function test_an_oversized_batch_does_not_consume_a_concurrency_slot(): void
    {
        // It is refused before the claim, so it cannot occupy the one active apply
        // an actor is allowed. Otherwise a single unusable upload would lock an
        // operator out of importing anything.
        config(['accounts.smart_import.apply_max_rows' => 5]);
        $actor = $this->importer();
        $tooBig = $this->preview($actor, 12);
        $fine = $this->preview($actor, 3, startAt: 900000);

        try {
            app(SmartImportApplyService::class)->apply($actor, $tooBig->reference);
        } catch (SmartImportRowLimitExceeded) {
            // expected
        }

        $result = app(SmartImportApplyService::class)->apply($actor, $fine->reference);
        $this->assertSame('completed', $result['status']);
    }

    public function test_the_refusal_is_audited_with_numbers_and_nothing_else(): void
    {
        config(['accounts.smart_import.apply_max_rows' => 5]);
        $actor = $this->importer();
        $batch = $this->preview($actor, 12);

        try {
            app(SmartImportApplyService::class)->apply($actor, $batch->reference);
        } catch (SmartImportRowLimitExceeded) {
            // expected
        }

        $entry = DB::table('audit_events')
            ->where('action', 'smart_import.apply_denied')->orderByDesc('id')->first();

        $this->assertNotNull($entry);
        $metadata = (string) $entry->metadata;
        $this->assertStringContainsString('smart_import_apply_row_limit_exceeded', $metadata);
        // Counts, not contents.
        $this->assertStringNotContainsString('شركة الشام', $metadata);
        $this->assertStringNotContainsString('.csv', $metadata);
    }

    public function test_zero_disables_the_apply_cap(): void
    {
        config(['accounts.smart_import.apply_max_rows' => 0]);
        $actor = $this->importer();
        $batch = $this->preview($actor, 25);

        $this->assertSame('completed', app(SmartImportApplyService::class)->apply($actor, $batch->reference)['status']);
    }

    // -- helpers ---------------------------------------------------------------

    /** @return array{int,int,int,int} */
    private function snapshot(): array
    {
        return [
            DB::table('classifications')->count(),
            DB::table('entities')->count(),
            DB::table('distribution_places')->count(),
            DB::table('starlink_accounts')->count(),
        ];
    }

    private function preview(
        User $actor,
        int $rows,
        bool $withNewHierarchy = false,
        int $startAt = 700000,
    ): AccountImportBatch {
        $body = "رقم الحساب,التصنيف,الجهة,مكان التوزيع\n";
        for ($i = 0; $i < $rows; $i++) {
            $place = $withNewHierarchy ? 'مكان جديد '.$i : 'مدرسة الزهور';
            $body .= ($startAt + $i).",شركة الشام,المدير محمد,{$place}\n";
        }

        $path = (string) tempnam(sys_get_temp_dir(), 'rl-');
        file_put_contents($path, $body);

        return app(SmartImportPreviewService::class)->create(
            $actor,
            new UploadedFile($path, 'rows.csv', 'text/csv', null, true),
            AccountImportBatch::MODE_UPSERT,
        )['batch'];
    }

    private function importer(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        foreach ([
            PlatformPermissionService::ACCOUNTS_IMPORT,
            PlatformPermissionService::MASTER_DATA_PLACES_MANAGE,
        ] as $permission) {
            try {
                app(PlatformPermissionService::class)->bootstrapGrant(
                    $user, $permission, new GrantExplicitPermissionCommand,
                );
            } catch (\Throwable) {
                // already granted by role
            }
        }

        return $user->fresh();
    }
}
