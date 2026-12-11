<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Models\AccountImportBatch;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\AccountImportBatchService;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\SmartImport\AccountRowDiff;
use App\Modules\Accounts\Services\SmartImport\SmartImportApplyService;
use App\Modules\Accounts\Services\SmartImport\SmartImportPreviewService;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\TestCase;

/**
 * The promises an import makes, whichever importer is making them.
 *
 * These were the classic importer's tests. That importer has been retired into
 * Smart Import, and these cases came with it rather than going with it, because
 * the properties are about what an import may do to an account — not about which
 * code performs it.
 *
 * Only the ones Smart Import did not already assert are here. It has its own
 * coverage of modes, hierarchy resolution, re-authorization, chunking, claims
 * and audit; duplicating that would be noise. What was left uncovered was the
 * part that matters most and the part nothing else tests:
 *
 *  - operator-authored data survives an import
 *  - an account the activation workflow holds survives an import
 *  - an import can be undone
 *
 * The third had no coverage at all against Smart Import batches. Rollback lives
 * in `AccountImportBatchService` and was only ever exercised through the
 * importer that no longer exists, so retiring that importer would have left the
 * undo path for every real import untested.
 */
final class AccountImportInvariantsTest extends TestCase
{
    use RefreshDatabase;
    use ResolvesClassificationForParty;

    private Classification $classification;

    private Entity $entity;

    private DistributionPlace $place;

    private ?User $importer = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->entity = new Entity;
        $this->entity->forceFill(['classification_id' => $this->classification->id, 'name' => 'المدير محمد'])->save();
        $this->place = new DistributionPlace;
        $this->place->forceFill(['entity_id' => $this->entity->id, 'name' => 'مدرسة الزهور'])->save();
        app(DistributionPlacePublicCodeService::class)->backfill(true);
    }

    // -- operator-authored data ---------------------------------------------------

    /**
     * `READ_NOT_WRITTEN` has to be able to fail, or it is a comment.
     *
     * It was exactly that for a while: a constant naming the columns an import
     * must not write, referenced by the documentation and by nothing that runs.
     * Somebody adding `row_color` to `IMPORTABLE` would have contradicted it and
     * every test would still have passed.
     *
     * The two lists are now asserted disjoint, and every column named in either
     * is asserted to be a real column on the table — a whitelist entry with a
     * typo in it silently writes nothing, which looks identical to a column
     * being deliberately withheld.
     */
    public function test_the_writable_and_withheld_column_lists_cannot_contradict_each_other(): void
    {
        $overlap = array_intersect(AccountRowDiff::IMPORTABLE, AccountRowDiff::READ_NOT_WRITTEN);

        $this->assertSame(
            [],
            array_values($overlap),
            'a column is listed as both importable and never written',
        );

        $this->assertNotEmpty(AccountRowDiff::READ_NOT_WRITTEN, 'the withheld list emptied out silently');

        $columns = Schema::getColumnListing('starlink_accounts');
        foreach ([...AccountRowDiff::IMPORTABLE, ...AccountRowDiff::READ_NOT_WRITTEN] as $column) {
            $this->assertContains($column, $columns, "[{$column}] is not a column on starlink_accounts");
        }

        // And the two the workbook is authoritative about are in the writable
        // set, so the sentence in the documentation is checkable.
        $this->assertContains('notes', AccountRowDiff::IMPORTABLE);
        $this->assertContains('row_color', AccountRowDiff::READ_NOT_WRITTEN);
    }

    public function test_a_file_with_no_notes_column_leaves_every_note_alone(): void
    {
        /*
         * Present-but-empty clears. ABSENT says nothing.
         *
         * Now that notes are importable and a blank cell is a deliberate clear,
         * this is the distinction that stops a file about serial numbers from
         * deleting the operational note on every account it mentions. The
         * workbook always carries the column; a hand-made CSV very often does
         * not, and that is not an instruction.
         */
        $account = $this->existing('700', ['notes' => 'ملاحظة يدوية مهمة']);

        $this->import(
            'رقم الحساب,اسم الحساب,التصنيف,الجهة,مكان التوزيع
'
            .'700,محدّث,شركة الشام,المدير محمد,مدرسة الزهور
',
        );

        $fresh = $account->fresh();
        $this->assertSame('محدّث', $fresh->account_name, 'the row did apply');
        $this->assertSame('ملاحظة يدوية مهمة', $fresh->notes);
    }

    /**
     * The row colour survives an import that names it. Notes no longer do.
     *
     * This test used to hold both columns, and the reason was sound: Levant
     * Link's importer truncated the table on every run and destroyed exactly
     * these two. What changed is which of them a file is allowed to be
     * authoritative about.
     *
     * The account workbook carries a ملاحظات column that the operator fills
     * in — it IS the authoring surface for that field, and a column sitting in
     * front of somebody that the importer silently ignores is worse than one
     * that is not there. So notes are importable, behind the same permission
     * the account page's own notes control requires.
     *
     * The row colour has no such story: nothing types it into a file, and it
     * stays out of the writable set. It is the half of this rule that still
     * fails if the whitelist is widened by accident.
     */
    public function test_the_row_colour_survives_an_import_that_names_it_and_notes_are_written(): void
    {
        $account = $this->existing('700', [
            'account_name' => 'قديم',
            'notes' => 'ملاحظة يدوية مهمة',
            'row_color' => '#ff8800',
        ]);

        $this->import(
            "رقم الحساب,اسم الحساب,التصنيف,الجهة,مكان التوزيع,ملاحظات,اللون\n"
            ."700,محدّث,شركة الشام,المدير محمد,مدرسة الزهور,ملاحظة من الملف,#000000\n",
        );

        $fresh = $account->fresh();
        $this->assertSame('محدّث', $fresh->account_name, 'the row did apply');
        $this->assertSame('ملاحظة من الملف', $fresh->notes, 'the file is authoritative for notes');
        $this->assertSame('#ff8800', $fresh->row_color, 'the row colour is not the file\'s to set');
    }

    // -- work in flight -------------------------------------------------------------

    /**
     * Restates `test_a_reserved_account_is_not_touched`, which asserted that a
     * V1 `allocation_status = reserved` withheld the row.
     *
     * It no longer does, and the column no longer means anything: under
     * Activation V2 the open job row IS the reservation, and nothing writes
     * `allocation_status` at all. A value left behind by the cutover is not a
     * live claim on the account, and treating it as one froze rows no
     * activation was touching.
     *
     * The test below this one is the half that still holds: a LIVE job.
     */
    public function test_a_legacy_reserved_flag_no_longer_freezes_the_row(): void
    {
        $account = $this->existing('700', ['account_name' => 'قديم']);
        $account->forceFill(['allocation_status' => AllocationStatus::Reserved->value])->save();

        $this->import(
            "رقم الحساب,اسم الحساب,التصنيف,الجهة,مكان التوزيع\n"
            ."700,محدّث,شركة الشام,المدير محمد,مدرسة الزهور\n",
        );

        $this->assertSame('محدّث', $account->fresh()->account_name);
    }

    public function test_an_account_with_a_live_activation_job_is_not_touched(): void
    {
        // A routine operational file must not be able to break work in flight.
        // The reservation above is a state on the account; this is a separate
        // record pointing at it, and the importer has to check both.
        $account = $this->existing('700', ['account_name' => 'قديم']);
        $this->attachActiveJob($account);

        $this->import(
            "رقم الحساب,اسم الحساب,التصنيف,الجهة,مكان التوزيع\n"
            ."700,محدّث,شركة الشام,المدير محمد,مدرسة الزهور\n",
        );

        $this->assertSame('قديم', $account->fresh()->account_name);
    }

    // -- undoing an import -------------------------------------------------------------

    public function test_a_rollback_reverses_both_inserts_and_updates(): void
    {
        $updated = $this->existing('700', ['account_name' => 'الاسم الأصلي']);

        $reference = $this->import(
            "رقم الحساب,اسم الحساب,التصنيف,الجهة,مكان التوزيع\n"
            ."700,اسم مستورد,شركة الشام,المدير محمد,مدرسة الزهور\n"
            ."800,حساب جديد,شركة الشام,المدير محمد,مدرسة الزهور\n",
        );

        $this->assertSame('اسم مستورد', $updated->fresh()->account_name);
        $this->assertNotNull($this->find('800'), 'the insert happened');

        $counts = app(AccountImportBatchService::class)->rollback($this->actor(), $reference);

        $this->assertSame('الاسم الأصلي', $updated->fresh()->account_name, 'the update was reverted');
        $this->assertNull($this->find('800'), 'the insert was removed');
        $this->assertSame(1, $counts['reverted']);
        $this->assertSame(1, $counts['removed']);
        $this->assertDatabaseHas('audit_events', ['action' => 'accounts.import.rolled_back']);
    }

    public function test_a_rollback_leaves_an_account_that_has_since_been_reserved(): void
    {
        // The rollback is not more important than a live customer. An account
        // this import created but somebody has since reserved stays.
        $reference = $this->import(
            "رقم الحساب,التصنيف,الجهة,مكان التوزيع\n"
            ."800,شركة الشام,المدير محمد,مدرسة الزهور\n",
        );
        $this->find('800')->forceFill(['allocation_status' => AllocationStatus::Reserved->value])->save();

        $counts = app(AccountImportBatchService::class)->rollback($this->actor(), $reference);

        $this->assertSame(1, $counts['skipped']);
        $this->assertNotNull($this->find('800'));
    }

    public function test_a_rollback_cannot_be_run_twice(): void
    {
        $reference = $this->import(
            "رقم الحساب,التصنيف,الجهة,مكان التوزيع\n"
            ."800,شركة الشام,المدير محمد,مدرسة الزهور\n",
        );
        app(AccountImportBatchService::class)->rollback($this->actor(), $reference);

        $this->expectExceptionMessage('import_rollback_unavailable');
        app(AccountImportBatchService::class)->rollback($this->actor(), $reference);
    }

    public function test_the_rollback_window_comes_from_config(): void
    {
        config()->set('accounts.import.rollback_retention_days', 7);

        $reference = $this->import(
            "رقم الحساب,التصنيف,الجهة,مكان التوزيع\n"
            ."800,شركة الشام,المدير محمد,مدرسة الزهور\n",
        );

        $batch = AccountImportBatch::query()->firstWhere('reference', $reference);
        $this->assertSame(
            now()->addDays(7)->toDateString(),
            $batch->rollback_expires_at?->toDateString(),
        );
    }

    // -- the reader, through the importer that uses it ------------------------------------

    public function test_the_known_header_typo_in_the_production_export_still_maps(): void
    {
        // `تاريح` for `تاريخ`. A real misspelling in the file operators export,
        // and the column is a date — so an unmapped header is not a visible
        // failure, it is a due date quietly not imported.
        $this->import(
            "رقم الحساب,اسم الحساب,التصنيف,الجهة,مكان التوزيع,تاريح استحقاق الدفع\n"
            ."700,حساب أول,شركة الشام,المدير محمد,مدرسة الزهور,01/03/2026\n",
        );

        $this->assertSame('2026-03-01', $this->find('700')?->payment_due_date?->toDateString());
    }

    public function test_a_byte_order_mark_before_the_header_does_not_hide_it(): void
    {
        // The catastrophic version of a header that fails to map. A BOM ahead of
        // the first column name made the reader see no recognised header at all,
        // so a two-row file parsed as zero rows — which under the mode that once
        // existed to replace the estate meant replacing it with nothing.
        //
        // That mode is gone. The reading defect is not hypothetical for that
        // reason: a file that silently parses as empty is still a file whose
        // import appears to succeed and does nothing.
        $this->import(
            "\u{FEFF}رقم الحساب,اسم الحساب,التصنيف,الجهة,مكان التوزيع\n"
            ."700,أول,شركة الشام,المدير محمد,مدرسة الزهور\n"
            ."800,ثانٍ,شركة الشام,المدير محمد,مدرسة الزهور\n",
        );

        $this->assertNotNull($this->find('700'), 'a BOM-prefixed file was read as empty');
        $this->assertNotNull($this->find('800'));
    }

    public function test_the_arabic_aliases_the_exporter_writes_map_back(): void
    {
        // The aliases exist so the application's own export can be re-imported
        // without hand-editing. `السيريال` is the exporter's label; the reader
        // originally knew only the Latin `S/N` from the legacy file.
        $this->import(
            "رقم الحساب,التصنيف,الجهة,مكان التوزيع,السيريال\n"
            ."700,شركة الشام,المدير محمد,مدرسة الزهور,SER-1\n",
        );

        $this->assertSame('SER-1', $this->find('700')?->serial_number);
    }

    public function test_a_duplicate_account_number_blocks_its_rows(): void
    {
        $batch = $this->preview(
            "رقم الحساب,اسم الحساب,التصنيف,الجهة,مكان التوزيع\n"
            ."700,أول,شركة الشام,المدير محمد,مدرسة الزهور\n"
            ."700,ثانٍ,شركة الشام,المدير محمد,مدرسة الزهور\n",
        );

        // Which of the two rows is "right" is not knowable from the file, so
        // neither is imported and the operator is told.
        $this->assertGreaterThan(0, (int) ($batch->summary['blocked'] ?? 0));
    }

    // -- helpers ---------------------------------------------------------------------------

    /** Preview and apply, returning the batch reference. */
    private function import(string $body): string
    {
        $actor = $this->actor();
        $batch = $this->preview($body, $actor);
        app(SmartImportApplyService::class)->apply($actor, $batch->reference);

        return (string) $batch->reference;
    }

    private function preview(string $body, ?User $actor = null): AccountImportBatch
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'inv-');
        file_put_contents($path, $body);

        return app(SmartImportPreviewService::class)->create(
            $actor ?? $this->actor(),
            new UploadedFile($path, 'accounts.csv', 'text/csv', null, true),
            AccountImportBatch::MODE_UPSERT,
        )['batch'];
    }

    /** @param array<string,mixed> $attributes */
    private function existing(string $number, array $attributes = []): StarlinkAccount
    {
        // Created through an import so it carries the canonical account number
        // the reader produces; a hand-built number would simply not match.
        $this->import(
            "رقم الحساب,التصنيف,الجهة,مكان التوزيع\n"
            .$number.",شركة الشام,المدير محمد,مدرسة الزهور\n",
        );

        $account = $this->find($number);
        $this->assertNotNull($account, "fixture {$number} was not created");
        $account->forceFill($attributes)->save();

        return $account->fresh();
    }

    private function find(string $number): ?StarlinkAccount
    {
        return StarlinkAccount::query()->where('account_number', 'like', '%'.$number)->first();
    }

    private function attachActiveJob(StarlinkAccount $account, ActivationStatus $status = ActivationStatus::Pending): void
    {
        $party = IntakeParty::query()->firstOrCreate(['name' => 'جهة استقبال']);
        $submission = IntakeSubmission::create([
            'reference' => 'REQ'.$account->account_number, 'command' => 'new_activation',
            'identifier_type' => 'serial', 'identifier_value' => 'ut-'.$account->account_number,
            'holder_name' => 'عميل', 'entity' => 'جهة', 'distribution_place' => 'مكان',
            'device_type' => 'standard', 'sender_telegram_id' => '500',
            'classification_id' => $this->classificationFor($party), 'party_name_snapshot' => $party->name,
            'priority' => 'normal', 'status' => 'pending', 'approval_status' => 'approved', 'package' => '100gb',
        ]);
        IntakeActivationJob::create([
            'submission_id' => $submission->id, 'attempt_number' => 1,
            'starlink_account_id' => $account->id, 'classification_id' => $this->classificationFor($party),
            'classification_name_snapshot' => $party->name, 'device_type' => 'standard',
            'package' => '100gb', 'identifier_type' => 'serial', 'identifier_value' => 'ut-'.$account->account_number,
            'customer_name' => 'عميل', 'entity' => 'جهة', 'distribution_place' => 'مكان',
            'status' => $status,
        ]);
    }

    private function actor(): User
    {
        if ($this->importer !== null) {
            return $this->importer->fresh();
        }

        $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        foreach ([
            PlatformPermissionService::ACCOUNTS_IMPORT,
            PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE,
        ] as $permission) {
            app(PlatformPermissionService::class)->bootstrapGrant(
                $user, $permission, new GrantExplicitPermissionCommand,
            );
        }

        return $this->importer = $user->fresh();
    }
}
