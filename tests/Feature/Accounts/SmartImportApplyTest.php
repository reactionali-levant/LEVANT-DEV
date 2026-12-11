<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\AccountImportBatch;
use App\Modules\Accounts\Models\AccountImportJournalEntry;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\SmartImport\SmartImportApplyService;
use App\Modules\Accounts\Services\SmartImport\SmartImportPreviewService;
use App\Modules\Accounts\ValueObjects\PublicCode;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

/**
 * Applying a Smart Import preview.
 *
 * Two properties carry most of the weight here, and both are asserted rather than
 * argued.
 *
 * **The preview is a description, not a permission.** Between preview and apply an
 * actor's grant can be revoked, their role can change, and the hierarchy can move
 * underneath them. So the apply step re-reads the actor, re-resolves the scope,
 * re-verifies the file hash and re-resolves every row. The tests in the
 * re-authorization section change the world between the two calls and assert the
 * apply refuses or blocks — a build that replayed the stored plan fails them.
 *
 * **There is no whole-batch transaction.** The work runs as a claim, a short
 * hierarchy transaction, bounded per-chunk account transactions with progress
 * checkpoints, and a finalize. That is a deliberate trade: a failure part-way
 * leaves earlier chunks applied. It is tested as a property (a mid-run failure
 * keeps its checkpoint and the run resumes from it) rather than left as a comment,
 * because the resumability is the whole reason the trade is acceptable.
 */
final class SmartImportApplyTest extends TestCase
{
    use RefreshDatabase;

    private Classification $mine;

    private Entity $myEntity;

    private DistributionPlace $myPlace;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mine = Classification::create(['name' => 'شركة الشام']);
        $this->myEntity = new Entity;
        $this->myEntity->forceFill(['classification_id' => $this->mine->id, 'name' => 'المدير محمد'])->save();
        $this->myPlace = new DistributionPlace;
        $this->myPlace->forceFill(['entity_id' => $this->myEntity->id, 'name' => 'مدرسة الزهور'])->save();
        app(DistributionPlacePublicCodeService::class)->backfill(true);
        $this->myPlace = $this->myPlace->fresh();
    }

    // -- the happy path --------------------------------------------------------

    public function test_an_apply_creates_the_missing_hierarchy_and_the_accounts(): void
    {
        $actor = $this->classificationManager();
        $batch = $this->preview($actor, [
            ['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
            ['800', 'شركة الشام', 'المدير محمد', 'مكان جديد'],
            ['900', 'شركة الشام', 'جهة جديدة', 'مكان آخر'],
            ['950', 'تصنيف جديد', 'جهة أخرى', 'مكان ثالث'],
        ]);

        $result = $this->apply($actor, $batch);

        $this->assertSame('completed', $result['status']);
        $this->assertSame(1, $result['hierarchy']['classifications']);
        $this->assertSame(2, $result['hierarchy']['entities']);
        $this->assertSame(3, $result['hierarchy']['distribution_places']);
        $this->assertSame(4, $result['accounts']['inserted']);
        $this->assertSame(0, $result['accounts']['blocked']);
    }

    public function test_created_hierarchy_is_attached_to_the_right_parents(): void
    {
        // The failure this guards against is a flat create that puts everything
        // under the first available parent. Asserted by walking child up to root.
        $actor = $this->classificationManager();
        $batch = $this->preview($actor, [
            ['950', 'تصنيف جديد', 'جهة أخرى', 'مكان ثالث'],
        ]);

        $this->apply($actor, $batch);

        $place = DistributionPlace::query()->where('name', 'مكان ثالث')->firstOrFail();
        $entity = Entity::query()->findOrFail($place->entity_id);
        $classification = Classification::query()->findOrFail($entity->classification_id);

        $this->assertSame('جهة أخرى', $entity->name);
        $this->assertSame('تصنيف جديد', $classification->name);
        $this->assertNotSame($this->mine->id, $classification->id, 'the new branch was grafted onto the existing root');
    }

    public function test_the_same_entity_name_under_two_classifications_creates_two_entities(): void
    {
        // Deduplication is on (parent, normalised name). Collapsing on name alone
        // would merge two branches into one — the most damaging possible bug here,
        // because it silently reassigns accounts to another party's hierarchy.
        $actor = $this->classificationManager();
        $batch = $this->preview($actor, [
            ['700', 'تصنيف أول', 'جهة مشتركة', 'مكان أ'],
            ['800', 'تصنيف ثاني', 'جهة مشتركة', 'مكان ب'],
        ]);

        $result = $this->apply($actor, $batch);

        $this->assertSame(2, $result['hierarchy']['classifications']);
        $this->assertSame(2, $result['hierarchy']['entities'], 'the shared entity name was merged across classifications');
        $this->assertSame(2, Entity::query()->where('name', 'جهة مشتركة')->count());

        $parents = Entity::query()->where('name', 'جهة مشتركة')->pluck('classification_id')->all();
        $this->assertCount(2, array_unique($parents));
    }

    public function test_many_rows_naming_one_missing_entity_create_it_once(): void
    {
        $actor = $this->admin();
        $rows = [];
        for ($i = 0; $i < 25; $i++) {
            $rows[] = [(string) (7000 + $i), 'شركة الشام', 'جهة واحدة', 'مكان واحد'];
        }

        $batch = $this->preview($actor, $rows);
        $result = $this->apply($actor, $batch);

        $this->assertSame(1, $result['hierarchy']['entities']);
        $this->assertSame(1, $result['hierarchy']['distribution_places']);
        $this->assertSame(25, $result['accounts']['inserted']);
        $this->assertSame(1, Entity::query()->where('name', 'جهة واحدة')->count());
    }

    public function test_a_place_created_by_import_receives_a_public_code(): void
    {
        // A place created by import is not a second-class place. It goes through
        // the same code service as one created in the UI.
        $actor = $this->admin();
        $batch = $this->preview($actor, [
            ['800', 'شركة الشام', 'المدير محمد', 'مكان جديد'],
        ]);

        $this->apply($actor, $batch);

        $place = DistributionPlace::query()->where('name', 'مكان جديد')->firstOrFail();
        $this->assertNotNull($place->public_code);
        $this->assertTrue(PublicCode::isValid((string) $place->public_code));
        $this->assertNotSame($this->myPlace->public_code, $place->public_code);
    }

    public function test_hierarchy_ids_come_from_the_resolver_and_not_from_the_file(): void
    {
        // A file that names a hierarchy id directly must not have it written. The
        // ids are set from the resolver's answer, which is scope-checked; a value
        // copied out of the row would bypass that entirely.
        $foreign = Classification::create(['name' => 'تصنيف غريب']);
        $actor = $this->admin();

        $path = (string) tempnam(sys_get_temp_dir(), 'si-');
        file_put_contents(
            $path,
            "رقم الحساب,التصنيف,الجهة,مكان التوزيع,classification_id\n"
            ."700,شركة الشام,المدير محمد,مدرسة الزهور,{$foreign->id}\n",
        );

        $batch = app(SmartImportPreviewService::class)->create(
            $actor, new UploadedFile($path, 'a.csv', 'text/csv', null, true), AccountImportBatch::MODE_UPSERT,
        )['batch'];

        $this->apply($actor, $batch);

        $account = StarlinkAccount::query()->where('account_number', '700')->firstOrFail();
        $this->assertSame($this->mine->id, $account->classification_id, 'the file dictated the classification id');
        $this->assertNotSame($foreign->id, $account->classification_id);
    }

    // -- re-authorization at apply time ---------------------------------------

    public function test_a_scope_grant_revoked_after_the_preview_refuses_the_whole_apply(): void
    {
        // A supervisor's branch is resolved from its assignment. Remove the
        // assignment and there is no branch, which denies rather than widens —
        // so this is refused outright, not degraded into a partial run.
        $supervisor = $this->supervisor();
        $batch = $this->preview($supervisor, [
            ['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
        ]);

        UserScopeGrant::query()->where('user_id', $supervisor->id)->delete();

        try {
            $this->apply($supervisor->fresh(), $batch);
            $this->fail('an unassigned supervisor applied an import');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(SmartImportApplyService::ERR_DENIED, $e->getMessage());
        }

        $this->assertSame(0, StarlinkAccount::query()->count());
    }

    public function test_a_reassigned_supervisor_has_its_out_of_branch_rows_blocked(): void
    {
        // Row-level re-resolution with the actor's authority fully intact: still a
        // supervisor, still validly assigned — but assigned somewhere else now. The
        // file's classification is outside the new branch, so the row is a scope
        // violation at apply time even though the preview called it ready.
        //
        // A build that replayed the preview's stored hierarchy ids would write this
        // account into a classification the actor can no longer reach.
        $supervisor = $this->supervisor();
        $batch = $this->preview($supervisor, [
            ['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
        ]);

        $elsewhere = Classification::create(['name' => 'تصنيف آخر']);
        UserScopeGrant::query()->where('user_id', $supervisor->id)
            ->update(['classification_id' => $elsewhere->id]);

        $result = $this->apply($supervisor->fresh(), $batch);

        $this->assertSame('partial', $result['status']);
        $this->assertSame(1, $result['accounts']['blocked']);
        $this->assertSame(0, $result['accounts']['inserted']);
        $this->assertSame(0, StarlinkAccount::query()->where('account_number', '700')->count());
    }

    public function test_import_authority_revoked_after_the_preview_refuses_the_apply(): void
    {
        // Note what this asserts and what it does not. Authority here is the
        // *permission*, not the role string — so revoking the grant is what
        // refuses the apply. Renaming the actor's role would not, because an
        // explicit grant survives a role change by design.
        $actor = $this->admin();
        $batch = $this->preview($actor, [
            ['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
        ]);

        $this->revokePermission($actor, PlatformPermissionService::ACCOUNTS_IMPORT);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(SmartImportApplyService::ERR_DENIED);
        app(SmartImportApplyService::class)->apply($actor->fresh(), $batch->reference);
    }

    public function test_an_actor_disabled_after_the_preview_is_refused(): void
    {
        $actor = $this->admin();
        $batch = $this->preview($actor, [
            ['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
        ]);

        $actor->forceFill(['disabled_at' => now()])->save();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(SmartImportApplyService::ERR_DENIED);
        app(SmartImportApplyService::class)->apply($actor->fresh(), $batch->reference);
    }

    public function test_a_hierarchy_grant_revoked_after_the_preview_stops_the_creation(): void
    {
        // The preview proposed a new classification because the actor held the
        // explicit grant. Revoking it must stop the creation, not merely stop it
        // being *shown*.
        $actor = $this->classificationManager();
        $batch = $this->preview($actor, [
            ['950', 'تصنيف جديد', 'جهة أخرى', 'مكان ثالث'],
        ]);
        $this->assertSame(1, $batch->summary['hierarchy_creations']);

        $this->revokePermission($actor, PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE);

        $result = $this->apply($actor->fresh(), $batch);

        $this->assertSame(0, $result['hierarchy']['classifications']);
        $this->assertSame(0, Classification::query()->where('name', 'تصنيف جديد')->count());
        $this->assertSame('partial', $result['status']);
    }

    public function test_another_actor_cannot_apply_someone_elses_preview(): void
    {
        $owner = $this->admin();
        $batch = $this->preview($owner, [
            ['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
        ]);

        $other = $this->admin();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(SmartImportApplyService::ERR_DENIED);
        app(SmartImportApplyService::class)->apply($other, $batch->reference);
    }

    public function test_an_actor_without_apply_authority_is_refused(): void
    {
        $owner = $this->admin();
        $batch = $this->preview($owner, [
            ['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
        ]);

        $sender = User::factory()->create(['role' => User::ROLE_SENDER]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(SmartImportApplyService::ERR_DENIED);
        app(SmartImportApplyService::class)->apply($sender, $batch->reference);
    }

    // -- the file is the source of truth --------------------------------------

    public function test_a_file_changed_after_the_preview_is_refused(): void
    {
        $actor = $this->admin();
        $batch = $this->preview($actor, [
            ['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
        ]);

        // Swapping the bytes means the preview described a different file, so
        // the consent it collected covers nothing.
        Storage::disk('account_imports')->put(
            $batch->storage_key,
            "رقم الحساب,التصنيف,الجهة,مكان التوزيع\n999,شركة الشام,المدير محمد,مدرسة الزهور\n",
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(SmartImportApplyService::ERR_HASH);
        app(SmartImportApplyService::class)->apply($actor, $batch->reference);

        $this->assertSame(0, StarlinkAccount::query()->count());
    }

    public function test_a_missing_file_is_refused(): void
    {
        $actor = $this->admin();
        $batch = $this->preview($actor, [
            ['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
        ]);

        Storage::disk('account_imports')->delete($batch->storage_key);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(SmartImportApplyService::ERR_FILE_MISSING);
        app(SmartImportApplyService::class)->apply($actor, $batch->reference);
    }

    public function test_an_expired_preview_is_refused(): void
    {
        $actor = $this->admin();
        $batch = $this->preview($actor, [
            ['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
        ]);

        $batch->forceFill(['expires_at' => now()->subMinute()])->save();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(SmartImportApplyService::ERR_EXPIRED);
        app(SmartImportApplyService::class)->apply($actor, $batch->reference);
    }

    public function test_an_unknown_reference_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(SmartImportApplyService::ERR_NOT_FOUND);
        app(SmartImportApplyService::class)->apply($this->admin(), str_repeat('a', 40));
    }

    // -- idempotency and concurrency ------------------------------------------

    public function test_applying_twice_does_not_write_twice(): void
    {
        $actor = $this->admin();
        $batch = $this->preview($actor, [
            ['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
            ['800', 'شركة الشام', 'المدير محمد', 'مكان جديد'],
        ]);

        $first = $this->apply($actor, $batch);
        $after = [DB::table('starlink_accounts')->count(), DB::table('distribution_places')->count()];

        $second = app(SmartImportApplyService::class)->apply($actor, $batch->reference);

        $this->assertSame($first, $second, 'the second apply did not return the stored result');
        $this->assertSame($after, [
            DB::table('starlink_accounts')->count(),
            DB::table('distribution_places')->count(),
        ], 'the second apply wrote again');
    }

    public function test_a_batch_already_claimed_by_a_live_run_is_refused(): void
    {
        $actor = $this->admin();
        $batch = $this->preview($actor, [
            ['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
        ]);

        // What a second operator pressing apply mid-run sees.
        $batch->forceFill([
            'status' => 'processing',
            'processing_started_at' => now(),
            'processing_claim_id' => bin2hex(random_bytes(16)),
        ])->save();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(SmartImportApplyService::ERR_IN_PROGRESS);
        app(SmartImportApplyService::class)->apply($actor, $batch->reference);
    }

    public function test_a_stale_claim_can_be_taken_over(): void
    {
        // A worker that died leaves `processing` set forever. After the timeout
        // the batch must be recoverable, or a crash becomes permanent.
        $actor = $this->admin();
        $batch = $this->preview($actor, [
            ['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
        ]);

        $batch->forceFill([
            'status' => 'processing',
            'processing_started_at' => now()->subDay(),
            'processing_claim_id' => bin2hex(random_bytes(16)),
        ])->save();

        $result = $this->apply($actor, $batch);

        $this->assertSame('completed', $result['status']);
        $this->assertSame(1, StarlinkAccount::query()->count());
    }

    public function test_a_chunk_whose_claim_was_stolen_refuses_to_write(): void
    {
        // The guard every chunk transaction runs, exercised for real: the claim is
        // rewritten the moment the first chunk commits, which is exactly what a
        // second worker taking the batch over looks like to the loop.
        config(['accounts.smart_import.chunk_size' => 1]);

        $actor = $this->admin();
        $batch = $this->preview($actor, [
            ['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
            ['800', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
        ]);

        $stolen = false;
        Event::listen(TransactionCommitted::class, function () use ($batch, &$stolen): void {
            if ($stolen) {
                return;
            }
            $current = DB::table('account_import_batches')->where('id', $batch->id)->first();
            if ($current === null || (int) $current->last_completed_chunk !== 1) {
                return;
            }
            // Set before the write, because the write commits and re-enters here.
            $stolen = true;
            DB::table('account_import_batches')->where('id', $batch->id)
                ->update(['processing_claim_id' => 'a-different-worker']);
        });

        try {
            $this->apply($actor, $batch);
            $this->fail('the run kept writing after losing its claim');
        } catch (RuntimeException $e) {
            $this->assertSame('smart_import_progress_conflict', $e->getMessage());
        }

        $this->assertTrue($stolen, 'the claim was never stolen, so nothing was proven');

        // The first chunk's row survives. That is the stated trade-off of having
        // no whole-batch transaction, and it is why every write is journalled.
        $this->assertSame(1, StarlinkAccount::query()->count());

        // And the loser leaves the batch alone: the claim it holds is no longer
        // the batch's, so marking it `failed` would overwrite the winner's state.
        $fresh = $batch->fresh();
        $this->assertSame('processing', $fresh->status);
        $this->assertSame('a-different-worker', $fresh->processing_claim_id);
    }

    // -- resumability ----------------------------------------------------------

    public function test_a_resumed_run_skips_the_chunks_it_already_committed(): void
    {
        // The property that justifies having no whole-batch transaction: a run
        // interrupted after chunk N restarts at N+1 rather than redoing N.
        config(['accounts.smart_import.chunk_size' => 2]);

        $actor = $this->admin();
        $rows = [];
        for ($i = 0; $i < 6; $i++) {
            $rows[] = [(string) (7000 + $i), 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'];
        }
        $batch = $this->preview($actor, $rows);

        // Stand where an interrupted run left off: two chunks committed, and the
        // four accounts they wrote already present.
        $this->apply($actor, $batch);
        $this->assertSame(6, StarlinkAccount::query()->count());
        $this->assertSame(3, (int) $batch->fresh()->last_completed_chunk);

        // Re-open it at chunk 2 and assert the first two chunks are not rewritten.
        $batch->fresh()->forceFill([
            'status' => 'pending',
            'last_completed_chunk' => 2,
            'inserted_count' => 4,
            'completed_at' => null,
            'result_summary' => null,
        ])->save();

        $result = $this->apply($actor, $batch->fresh());

        $this->assertSame(6, StarlinkAccount::query()->count(), 'the resumed run duplicated earlier chunks');
        $this->assertSame(3, (int) $batch->fresh()->last_completed_chunk);
        $this->assertSame('completed', $result['status']);
    }

    public function test_a_checkpoint_advances_once_per_chunk(): void
    {
        config(['accounts.smart_import.chunk_size' => 2]);

        $actor = $this->admin();
        $rows = [];
        for ($i = 0; $i < 5; $i++) {
            $rows[] = [(string) (7000 + $i), 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'];
        }
        $batch = $this->preview($actor, $rows);

        $this->apply($actor, $batch);

        // 5 rows at 2 per chunk is 3 chunks, so the checkpoint must read 3 —
        // proof the accounts stage ran chunked rather than in one pass.
        $this->assertSame(3, (int) $batch->fresh()->last_completed_chunk);
    }

    // -- row isolation inside a chunk -----------------------------------------

    public function test_a_failing_row_does_not_roll_back_its_neighbours(): void
    {
        // The chunk is a batching decision. It must not become a shared failure
        // domain — so each row runs inside its own savepoint, and a row that
        // throws *after* beginning its mutation rolls back to that savepoint only.
        //
        // Row 2 is failed by a model event that fires once the insert has already
        // happened, which is the case a plain per-chunk transaction gets wrong:
        // without savepoints, rows 1 and 3 would be discarded alongside it.
        //
        // The injector hangs off the journal rather than off the account. The
        // account is written with `saveQuietly()` — see the note there — so an
        // account event would never fire and this test would pass by never
        // failing a row at all. The journal is written immediately after the
        // insert, inside the same savepoint, which is the moment this needs.
        config(['accounts.smart_import.chunk_size' => 10]);

        $actor = $this->admin();
        $batch = $this->preview($actor, [
            ['701', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
            ['702', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
            ['703', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
        ]);

        AccountImportJournalEntry::created(function (AccountImportJournalEntry $entry): void {
            if ($entry->account_number === '702') {
                throw new RuntimeException('injected row failure');
            }
        });

        try {
            $result = $this->apply($actor, $batch);
        } finally {
            // Never leak the injector into another test in this class.
            AccountImportJournalEntry::flushEventListeners();
        }

        // The two good rows committed; the bad one did not.
        $this->assertSame(2, $result['accounts']['inserted']);
        $this->assertSame(1, $result['accounts']['failed']);
        $this->assertSame(1, StarlinkAccount::query()->where('account_number', '701')->count());
        $this->assertSame(1, StarlinkAccount::query()->where('account_number', '703')->count());
        $this->assertSame(0, StarlinkAccount::query()->where('account_number', '702')->count());

        // And it left nothing half-written: no journal entry either.
        $this->assertSame(0, DB::table('account_import_journal')
            ->where('account_number', '702')->count());
        $this->assertSame(2, DB::table('account_import_journal')
            ->where('batch_id', $batch->id)->count());

        // A file that was not fully applied must not report `completed`.
        $this->assertSame('partial', $result['status']);
    }

    public function test_a_failed_row_still_lets_the_run_finish_and_release(): void
    {
        config(['accounts.smart_import.chunk_size' => 2]);

        $actor = $this->admin();
        $batch = $this->preview($actor, [
            ['701', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
            ['702', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
            ['703', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
            ['704', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
        ]);

        AccountImportJournalEntry::created(function (AccountImportJournalEntry $entry): void {
            if ($entry->account_number === '702') {
                throw new RuntimeException('injected row failure');
            }
        });

        try {
            $this->apply($actor, $batch);
        } finally {
            AccountImportJournalEntry::flushEventListeners();
        }

        // Every chunk still checkpointed, and the claim was released — a failed
        // row must not strand the batch in `processing` forever.
        $fresh = $batch->fresh();
        $this->assertSame(2, (int) $fresh->last_completed_chunk);
        $this->assertSame('partial', $fresh->status);
        $this->assertNull($fresh->processing_claim_id);
        $this->assertNotNull($fresh->completed_at);
    }

    // -- modes and blocking ----------------------------------------------------

    public function test_insert_only_leaves_an_existing_account_alone(): void
    {
        $actor = $this->admin();
        $this->existingAccount('700', 'ORIGINAL');

        $batch = $this->preview(
            $actor,
            [['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور', 'CHANGED']],
            AccountImportBatch::MODE_INSERT_ONLY,
            withSerial: true,
        );

        $result = $this->apply($actor, $batch);

        $this->assertSame(0, $result['accounts']['inserted']);
        $this->assertSame(0, $result['accounts']['updated']);
        $this->assertSame(
            'ORIGINAL',
            StarlinkAccount::query()->where('account_number', '700')->value('serial_number'),
        );
    }

    public function test_upsert_updates_an_existing_account(): void
    {
        $actor = $this->admin();
        $this->existingAccount('700', 'ORIGINAL');

        $batch = $this->preview(
            $actor,
            [['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور', 'CHANGED']],
            withSerial: true,
        );

        $result = $this->apply($actor, $batch);

        $this->assertSame(1, $result['accounts']['updated']);
        $this->assertSame(
            'CHANGED',
            StarlinkAccount::query()->where('account_number', '700')->value('serial_number'),
        );
    }

    public function test_a_blocked_row_does_not_stop_the_valid_ones(): void
    {
        $supervisor = $this->supervisor();
        $foreign = Classification::create(['name' => 'تصنيف غريب']);
        $foreignEntity = new Entity;
        $foreignEntity->forceFill(['classification_id' => $foreign->id, 'name' => 'جهة غريبة'])->save();
        $foreignPlace = new DistributionPlace;
        $foreignPlace->forceFill(['entity_id' => $foreignEntity->id, 'name' => 'مكان غريب'])->save();

        $batch = $this->preview($supervisor, [
            ['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
            ['800', 'تصنيف غريب', 'جهة غريبة', 'مكان غريب'],
        ]);

        $result = $this->apply($supervisor, $batch);

        $this->assertSame('partial', $result['status']);
        $this->assertSame(1, $result['accounts']['inserted']);
        $this->assertSame(1, $result['accounts']['blocked']);
        $this->assertSame(1, StarlinkAccount::query()->where('account_number', '700')->count());
        $this->assertSame(0, StarlinkAccount::query()->where('account_number', '800')->count());
    }

    public function test_an_updated_account_is_journalled_so_it_can_be_rolled_back(): void
    {
        $actor = $this->admin();
        $this->existingAccount('700', 'ORIGINAL');

        $batch = $this->preview(
            $actor,
            [['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور', 'CHANGED']],
            withSerial: true,
        );
        $this->apply($actor, $batch);

        // Without the previous value recorded, "undo" has nothing to restore to.
        $entry = DB::table('account_import_journal')
            ->where('batch_id', $batch->id)
            ->where('account_number', '700')
            ->first();

        $this->assertNotNull($entry);
        $this->assertSame('updated', $entry->operation);
        $this->assertSame('ORIGINAL', json_decode((string) $entry->previous_state, true)['serial_number']);
    }

    public function test_an_inserted_account_is_journalled(): void
    {
        $actor = $this->admin();
        $batch = $this->preview($actor, [
            ['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
        ]);
        $this->apply($actor, $batch);

        $entry = DB::table('account_import_journal')
            ->where('batch_id', $batch->id)->where('account_number', '700')->first();

        $this->assertNotNull($entry);
        $this->assertSame('inserted', $entry->operation);
    }

    // -- audit -----------------------------------------------------------------

    public function test_the_audit_trail_names_no_imported_value(): void
    {
        $actor = $this->classificationManager();
        $batch = $this->preview($actor, [
            ['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
            ['950', 'تصنيف جديد', 'جهة أخرى', 'مكان ثالث'],
        ]);
        $this->apply($actor, $batch);

        $entries = DB::table('audit_events')->where('action', 'like', 'smart_import.%')->get();
        $this->assertNotEmpty($entries);

        // Every value that came out of the file, and must never be echoed into an
        // audit row: account numbers, and any hierarchy name.
        $forbidden = ['700', '950', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور',
            'تصنيف جديد', 'جهة أخرى', 'مكان ثالث', $this->myPlace->public_code];

        foreach ($entries as $entry) {
            // The batch reference is dropped before scanning, and it is the one
            // field that must be. It is a forty-character hex digest of the file,
            // deliberately not derived from any value in it — but a three-digit
            // account number lands inside a random digest of that length roughly
            // one run in a hundred, and this assertion failed exactly that way.
            //
            // A test that fails on a coincidence teaches people to re-run it,
            // which is how a real leak gets waved through. Everything the audit
            // actually reports is still scanned.
            $metadata = json_decode((string) $entry->metadata, true);
            unset($metadata['batch_reference']);
            $blob = json_encode($metadata, JSON_UNESCAPED_UNICODE);

            foreach ($forbidden as $needle) {
                $this->assertStringNotContainsString(
                    (string) $needle,
                    $blob,
                    "audit action {$entry->action} leaked an imported value",
                );
            }
        }
    }

    public function test_the_lifecycle_events_are_recorded(): void
    {
        $actor = $this->admin();
        $batch = $this->preview($actor, [
            ['800', 'شركة الشام', 'المدير محمد', 'مكان جديد'],
        ]);
        $this->apply($actor, $batch);

        foreach ([
            'smart_import.preview_created',
            'smart_import.apply_started',
            'smart_import.hierarchy_applied',
            'smart_import.completed',
        ] as $action) {
            $this->assertSame(
                1,
                DB::table('audit_events')->where('action', $action)->count(),
                "missing audit event {$action}",
            );
        }
    }

    public function test_a_partial_outcome_is_audited_as_partially_completed(): void
    {
        $supervisor = $this->supervisor();
        $batch = $this->preview($supervisor, [
            ['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
        ]);

        $elsewhere = Classification::create(['name' => 'تصنيف آخر']);
        UserScopeGrant::query()->where('user_id', $supervisor->id)
            ->update(['classification_id' => $elsewhere->id]);

        $this->apply($supervisor->fresh(), $batch);

        $this->assertSame(1, DB::table('audit_events')
            ->where('action', 'smart_import.partially_completed')->count());
        $this->assertSame(0, DB::table('audit_events')
            ->where('action', 'smart_import.completed')->count());
    }

    public function test_a_rejected_file_is_audited_not_only_a_rejected_actor(): void
    {
        // `preview_failed` has to mean "a preview was refused", not "a preview was
        // refused for one particular reason". It used to fire only on a permission
        // denial, so an operator repeatedly pushing malformed files left no trace.
        $actor = $this->admin();

        $path = (string) tempnam(sys_get_temp_dir(), 'si-');
        file_put_contents($path, '');

        try {
            app(SmartImportPreviewService::class)->create(
                $actor,
                new UploadedFile($path, 'empty.csv', 'text/csv', null, true),
                AccountImportBatch::MODE_UPSERT,
            );
            $this->fail('an empty file produced a preview');
        } catch (InvalidArgumentException) {
            // expected
        }

        $entry = DB::table('audit_events')->where('action', 'smart_import.preview_failed')->first();
        $this->assertNotNull($entry, 'a rejected file was never audited');
        // An authorisation refusal is `denied`; a malformed file is an `error`.
        $this->assertSame('error', $entry->result);
        $this->assertStringNotContainsString('empty.csv', (string) $entry->metadata);
    }

    public function test_a_refused_apply_is_audited_as_denied(): void
    {
        $owner = $this->admin();
        $batch = $this->preview($owner, [
            ['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
        ]);

        try {
            app(SmartImportApplyService::class)->apply($this->admin(), $batch->reference);
        } catch (InvalidArgumentException) {
            // expected
        }

        $this->assertGreaterThan(
            0,
            DB::table('audit_events')->where('action', 'smart_import.apply_denied')->count(),
        );
    }

    // -- the preview describes the apply --------------------------------------

    public function test_a_row_that_changes_nothing_previews_as_unchanged_and_applies_as_a_skip(): void
    {
        // The preview used to call every matched row an update, while the apply
        // compared field by field and skipped rows where nothing differed. A file
        // of identical rows previewed as N updates and applied as zero — and a
        // preview whose numbers do not survive contact with the apply is worse
        // than no preview, because it is trusted.
        $actor = $this->admin();
        $this->existingAccount('700', 'SAME');

        $batch = $this->preview(
            $actor,
            [['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور', 'SAME']],
            withSerial: true,
        );

        $this->assertSame(1, $batch->summary['unchanged'], 'an identical row previewed as a change');
        $this->assertSame(0, $batch->summary['update']);

        $result = $this->apply($actor, $batch);

        // And the apply agrees: nothing written, counted as skipped.
        $this->assertSame(0, $result['accounts']['updated']);
        $this->assertSame(1, $result['accounts']['skipped']);
    }

    public function test_a_repeated_due_date_is_unchanged_rather_than_a_spurious_update(): void
    {
        // The case a naive comparison always gets wrong. `payment_due_date` is
        // cast to a date object, and that object stringifies with a time component
        // ("2026-01-01 00:00:00") which a Y-m-d cell can never equal. Without
        // normalising both sides to one format, every row carrying a due date is
        // reported as a change — for ever, no matter what the file says.
        $actor = $this->admin();

        $account = StarlinkAccount::createWithNumber(['account_number' => '700']);
        $account->forceFill([
            'classification_id' => $this->mine->id,
            'entity_id' => $this->myEntity->id,
            'distribution_place_id' => $this->myPlace->id,
            'device_type' => 'standard',
            'payment_due_date' => '2026-01-01',
        ])->save();

        $path = (string) tempnam(sys_get_temp_dir(), 'si-');
        file_put_contents(
            $path,
            "رقم الحساب,التصنيف,الجهة,مكان التوزيع,تاريخ الاستحقاق\n"
            ."700,شركة الشام,المدير محمد,مدرسة الزهور,2026-01-01\n",
        );

        $batch = app(SmartImportPreviewService::class)->create(
            $actor, new UploadedFile($path, 'dates.csv', 'text/csv', null, true), AccountImportBatch::MODE_UPSERT,
        )['batch'];

        $this->assertSame(1, $batch->summary['unchanged'], 'a repeated due date was reported as a change');

        $result = $this->apply($actor, $batch);
        $this->assertSame(0, $result['accounts']['updated']);
        $this->assertSame(1, $result['accounts']['skipped']);
    }

    public function test_a_changed_due_date_is_still_an_update(): void
    {
        // So the normalisation above cannot be satisfied by ignoring dates.
        $actor = $this->admin();

        $account = StarlinkAccount::createWithNumber(['account_number' => '700']);
        $account->forceFill([
            'classification_id' => $this->mine->id,
            'entity_id' => $this->myEntity->id,
            'distribution_place_id' => $this->myPlace->id,
            'device_type' => 'standard',
            'payment_due_date' => '2026-01-01',
        ])->save();

        $path = (string) tempnam(sys_get_temp_dir(), 'si-');
        file_put_contents(
            $path,
            "رقم الحساب,التصنيف,الجهة,مكان التوزيع,تاريخ الاستحقاق\n"
            ."700,شركة الشام,المدير محمد,مدرسة الزهور,2026-06-30\n",
        );

        $batch = app(SmartImportPreviewService::class)->create(
            $actor, new UploadedFile($path, 'dates.csv', 'text/csv', null, true), AccountImportBatch::MODE_UPSERT,
        )['batch'];

        $this->assertSame(1, $batch->summary['update']);
        $this->assertSame(1, $this->apply($actor, $batch)['accounts']['updated']);
        $this->assertSame(
            '2026-06-30',
            StarlinkAccount::query()->where('account_number', '700')->first()->payment_due_date->format('Y-m-d'),
        );
    }

    public function test_a_row_that_changes_something_still_previews_as_an_update(): void
    {
        // The other direction, so the fix above cannot be satisfied by calling
        // everything unchanged.
        $actor = $this->admin();
        $this->existingAccount('700', 'OLD');

        $batch = $this->preview(
            $actor,
            [['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور', 'NEW']],
            withSerial: true,
        );

        $this->assertSame(1, $batch->summary['update']);
        $this->assertSame(0, $batch->summary['unchanged']);

        $result = $this->apply($actor, $batch);
        $this->assertSame(1, $result['accounts']['updated']);
    }

    public function test_a_row_the_reader_rejects_is_reported_rather_than_dropped(): void
    {
        // These rows used to vanish. `AccountCsvReader::analyze()` leaves invalid
        // and duplicated rows out of its row list, so a file with bad rows simply
        // reported fewer rows and never said which or why — the operator saw a
        // total that silently disagreed with their spreadsheet.
        $actor = $this->admin();

        $path = (string) tempnam(sys_get_temp_dir(), 'si-');
        file_put_contents(
            $path,
            "رقم الحساب,التصنيف,الجهة,مكان التوزيع\n"
            ."700,شركة الشام,المدير محمد,مدرسة الزهور\n"
            .",شركة الشام,المدير محمد,مدرسة الزهور\n"       // no account number
            ."800,شركة الشام,المدير محمد,مدرسة الزهور\n"
            ."800,شركة الشام,المدير محمد,مدرسة الزهور\n",   // duplicated in-file
        );

        $batch = app(SmartImportPreviewService::class)->create(
            $actor, new UploadedFile($path, 'mixed.csv', 'text/csv', null, true), AccountImportBatch::MODE_UPSERT,
        )['batch'];

        // Four rows in the file, four rows analysed — none silently lost.
        $this->assertSame(4, $batch->summary['rows']);

        // One blocked, and it is the row with no account number: an identity
        // nothing can recover.
        $this->assertSame(1, $batch->summary['blocked']);
        $this->assertSame(['missing_account_number' => 1], $batch->summary['blocked_by']);

        /*
         * The two rows for `800` say exactly the same thing, so they are one
         * planned row and one merged repeat rather than two refusals.
         *
         * The rule they used to hit — every duplicate is a blocker — was
         * defensible and wrong in practice: an export assembled from two sheets
         * lists an account twice with identical values, and refusing it made the
         * operator hand-edit a file that described nothing incorrectly. A
         * duplicate whose payloads DISAGREE is still blocked, which is the case
         * where choosing would be a guess.
         */
        $this->assertSame(1, $batch->summary['deduplicated']);
        $this->assertSame(2, $batch->summary['valid']);
    }

    // -- query cost ------------------------------------------------------------

    public function test_hierarchy_resolution_costs_a_fixed_number_of_lookups_per_chunk(): void
    {
        // The deterministic N+1 guard. One chunk, many rows naming the same
        // hierarchy: resolution must cost a fixed number of lookups regardless of
        // how many rows asked. No wall-clock assertion — this fails on query
        // shape, which is the thing that actually regresses.
        config(['accounts.smart_import.chunk_size' => 500]);

        $actor = $this->admin();
        $rows = [];
        for ($i = 0; $i < 120; $i++) {
            $rows[] = [(string) (200000 + $i), 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'];
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->preview($actor, $rows);
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        $hierarchyLookups = 0;
        foreach ($log as $entry) {
            $sql = strtolower((string) $entry['query']);
            if (! str_starts_with(ltrim($sql), 'select')) {
                continue;
            }
            if (str_contains($sql, 'from "classifications"')
                || str_contains($sql, 'from "entities"')
                || str_contains($sql, 'from "distribution_places"')) {
                $hierarchyLookups++;
            }
        }

        // 120 rows in one chunk, three hierarchy levels. Bulk priming makes this a
        // handful of queries; a per-row resolver would make it hundreds.
        $this->assertLessThanOrEqual(
            12,
            $hierarchyLookups,
            "120 rows cost {$hierarchyLookups} hierarchy lookups — resolution is back to per-row",
        );
    }

    public function test_lookup_count_is_driven_by_chunks_and_not_by_rows(): void
    {
        // Only SELECTs are counted, and the distinction matters. Inserting N
        // accounts is N inserts plus N journal rows — that is the work itself and
        // it cannot be batched away without giving up per-row journalling.
        //
        // What must NOT scale with row count is *lookups*. Those are the hierarchy
        // and existing-account resolutions, bulk-primed once per chunk. If that
        // regresses into a per-row lookup, a 10,000-row file turns into tens of
        // thousands of round trips.
        config(['accounts.smart_import.chunk_size' => 200]);

        $small = $this->countLookupsForApply(20);
        $large = $this->countLookupsForApply(200);

        $this->assertLessThan(
            $small * 3,
            $large,
            "200 rows cost {$large} lookups against {$small} for 20 — the per-row path is back",
        );
    }

    private function countLookupsForApply(int $rowCount): int
    {
        StarlinkAccount::query()->forceDelete();

        $actor = $this->admin();
        $rows = [];
        for ($i = 0; $i < $rowCount; $i++) {
            $rows[] = [(string) (100000 + $i), 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'];
        }
        $batch = $this->preview($actor, $rows);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->apply($actor, $batch);
        $selects = array_filter(
            DB::getQueryLog(),
            static fn (array $entry): bool => str_starts_with(ltrim(strtolower((string) $entry['query'])), 'select'),
        );
        DB::disableQueryLog();

        return count($selects);
    }

    // -- helpers ---------------------------------------------------------------

    /** @return array<string,mixed> */
    private function apply(User $actor, AccountImportBatch $batch): array
    {
        return app(SmartImportApplyService::class)->apply($actor, $batch->reference);
    }

    /**
     * @param  list<list<string>>  $rows  [number, classification, entity, place, serial?]
     */
    private function preview(
        User $actor,
        array $rows,
        string $mode = AccountImportBatch::MODE_UPSERT,
        bool $withSerial = false,
    ): AccountImportBatch {
        $header = $withSerial
            ? 'رقم الحساب,التصنيف,الجهة,مكان التوزيع,السيريال'
            : 'رقم الحساب,التصنيف,الجهة,مكان التوزيع';

        $body = $header."\n".implode("\n", array_map(
            static fn (array $row): string => implode(',', $row),
            $rows,
        ))."\n";

        $path = (string) tempnam(sys_get_temp_dir(), 'si-');
        file_put_contents($path, $body);

        return app(SmartImportPreviewService::class)->create(
            $actor,
            new UploadedFile($path, 'accounts.csv', 'text/csv', null, true),
            $mode,
        )['batch'];
    }

    private function existingAccount(string $number, ?string $serial = null): void
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'classification_id' => $this->mine->id,
            'entity_id' => $this->myEntity->id,
            'distribution_place_id' => $this->myPlace->id,
            // The reader derives `device_type` from the account number shape, so a
            // fixture without one differs from every imported row by that column
            // alone — which would make an otherwise identical row look changed.
            'device_type' => 'standard',
        ] + ($serial !== null ? ['serial_number' => $serial] : []))->save();
    }

    private function revokePermission(User $user, string $key): void
    {
        $permissionId = DB::table('platform_permissions')->where('key', $key)->value('id');
        DB::table('platform_user_permissions')
            ->where('user_id', $user->id)
            ->where('permission_id', $permissionId)
            ->delete();
    }

    private function admin(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user, PlatformPermissionService::ACCOUNTS_IMPORT, new GrantExplicitPermissionCommand,
        );

        return $user->fresh();
    }

    private function classificationManager(): User
    {
        $user = $this->admin();
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user, PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE, new GrantExplicitPermissionCommand,
        );

        return $user->fresh();
    }

    private function supervisor(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_CLASSIFICATION_SUPERVISOR]);
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id, 'classification_id' => $this->mine->id, 'granted_at' => now(),
        ])->save();
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user, PlatformPermissionService::ACCOUNTS_IMPORT, new GrantExplicitPermissionCommand,
        );

        return $user->fresh();
    }
}
