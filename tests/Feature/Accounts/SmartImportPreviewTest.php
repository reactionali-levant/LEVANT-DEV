<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\AccountImportBatch;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\AccountCsvReader;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\SmartImport\HierarchyResolution;
use App\Modules\Accounts\Services\SmartImport\SmartImportApplyService;
use App\Modules\Accounts\Services\SmartImport\SmartImportArtifact;
use App\Modules\Accounts\Services\SmartImport\SmartImportPreviewService;
use App\Modules\Accounts\Services\SmartImport\Workbook\FinancialCellParser;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * A Smart Import preview describes what would happen and changes nothing.
 *
 * That is a promise the apply step is allowed to rely on, so it is asserted
 * directly rather than inferred: every test in the purity section counts
 * hierarchy and account rows before and after.
 *
 * The other property under test is that the preview stays small however large the
 * file is. Row-level results go to a private JSONL artifact; the batch `summary`
 * carries counts, the deduplicated hierarchy plan and bounded samples, and
 * nothing that scales with row count.
 */
final class SmartImportPreviewTest extends TestCase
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

    // -- purity ----------------------------------------------------------------

    public function test_a_preview_creates_no_hierarchy_and_no_account(): void
    {
        // The actor must be one who CAN propose creations, and the rows must
        // exercise all three creation paths — otherwise the branch that would
        // write is never reached and this test proves nothing. An admin without
        // the explicit classifications grant simply blocks those rows, which is
        // why the earlier version of this test passed against a build that
        // deliberately created places during preview.
        $before = $this->snapshot();

        $batch = $this->preview($this->classificationManager(), [
            // fully resolved — no creation
            ['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
            // missing place under an EXISTING entity
            ['800', 'شركة الشام', 'المدير محمد', 'مكان جديد'],
            // missing entity under an existing classification
            ['900', 'شركة الشام', 'جهة جديدة', 'مكان آخر'],
            // missing classification, and everything under it
            ['950', 'تصنيف جديد', 'جهة أخرى', 'مكان ثالث'],
        ]);

        // Proof the creation paths were actually exercised rather than blocked.
        $this->assertSame(3, $batch->summary['hierarchy_creations'], 'no creation was proposed, so nothing was proven');
        $plan = $batch->summary['hierarchy_plan'];
        $this->assertCount(1, $plan['classifications']);
        $this->assertCount(2, $plan['entities']);
        $this->assertCount(3, $plan['distribution_places']);

        $this->assertSame($before, $this->snapshot(), 'the preview wrote business rows');
    }

    public function test_a_preview_proposing_a_place_writes_no_place(): void
    {
        // The narrowest form of the same guarantee, aimed at the single most
        // likely purity violation: proposing a place under an entity that
        // already exists, where creating it would "just work".
        $placesBefore = DB::table('distribution_places')->count();

        $batch = $this->preview($this->classificationManager(), [
            ['800', 'شركة الشام', 'المدير محمد', 'مكان جديد'],
        ]);

        $this->assertSame(1, $batch->summary['hierarchy_creations']);
        $this->assertSame('مكان جديد', $batch->summary['hierarchy_plan']['distribution_places'][0]['name']);
        $this->assertSame($placesBefore, DB::table('distribution_places')->count(), 'the preview created a place');
        $this->assertSame(0, DB::table('distribution_places')->where('name', 'مكان جديد')->count());
    }

    public function test_a_preview_writes_only_its_own_bookkeeping(): void
    {
        $batch = $this->preview($this->admin(), [['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور']]);

        // The batch, the stored upload, the artifact, one audit event.
        $this->assertSame(1, AccountImportBatch::query()->count());
        $this->assertTrue(app(SmartImportArtifact::class)->exists($batch->reference));
        $this->assertSame(
            1,
            DB::table('audit_events')->where('action', 'smart_import.preview_created')->count(),
        );
    }

    public function test_a_failed_preview_leaves_nothing_behind(): void
    {
        try {
            $this->preview($this->admin(), [], empty: true);
            $this->fail('an empty file should be refused');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(SmartImportPreviewService::ERR_EMPTY, $e->getMessage());
        }

        $this->assertSame(0, AccountImportBatch::query()->count());
    }

    // -- the batch row ---------------------------------------------------------

    public function test_the_batch_is_owned_by_the_actor_and_expires(): void
    {
        $admin = $this->admin();
        $batch = $this->preview($admin, [['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور']]);

        $this->assertSame($admin->id, (int) $batch->actor_user_id);
        $this->assertSame('pending', $batch->status);
        $this->assertNotNull($batch->expires_at);
        $this->assertTrue($batch->expires_at->isFuture());
        $this->assertSame(64, strlen((string) $batch->file_hash), 'the original file was not hashed');
    }

    public function test_the_stored_key_is_server_generated_and_ignores_the_uploaded_name(): void
    {
        $batch = $this->preview(
            $this->admin(),
            [['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور']],
            filename: '../../../etc/passwd.csv',
        );

        // The reference drives the path; the uploaded name is only a label, and
        // its traversal characters are stripped out of even that.
        $this->assertSame('previews/'.$batch->reference.'.csv', $batch->storage_key);
        $this->assertStringNotContainsString('..', (string) $batch->original_filename);
        $this->assertStringNotContainsString('/', (string) $batch->original_filename);
    }

    // -- summary stays compact -------------------------------------------------

    public function test_the_summary_holds_no_row_level_data(): void
    {
        $rows = [];
        foreach (range(1, 300) as $i) {
            $rows[] = [(string) (1000 + $i), 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'];
        }

        $batch = $this->preview($this->admin(), $rows);
        $encoded = (string) json_encode($batch->summary, JSON_UNESCAPED_UNICODE);

        $this->assertSame(300, $batch->summary['rows']);
        // 300 rows must not appear in the column. A generous ceiling: the point
        // is that it is bounded, not that it is any exact size.
        $this->assertLessThan(4000, strlen($encoded), 'row data leaked into the summary column');
        $this->assertStringNotContainsString('1050', $encoded, 'an account number reached the summary');
    }

    public function test_row_results_are_paginated_from_the_artifact(): void
    {
        $rows = [];
        foreach (range(1, 120) as $i) {
            $rows[] = [(string) (1000 + $i), 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'];
        }
        $batch = $this->preview($this->admin(), $rows);

        $artifact = app(SmartImportArtifact::class);
        $first = $artifact->page($batch->reference, 1, 50);
        $last = $artifact->page($batch->reference, 3, 50);

        $this->assertSame(120, $first['total']);
        $this->assertCount(50, $first['rows']);
        $this->assertSame(3, $first['last_page']);
        $this->assertCount(20, $last['rows']);
        $this->assertNotSame($first['rows'][0]['row'], $last['rows'][0]['row']);
    }

    public function test_a_corrupt_artifact_degrades_instead_of_crashing(): void
    {
        $batch = $this->preview($this->admin(), [['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور']]);

        $path = Storage::disk('account_imports')
            ->path('previews/'.$batch->reference.'.rows.jsonl');
        file_put_contents($path, "{not json\n{\"row\":1,\"status\":\"ready\"}\n");

        $page = app(SmartImportArtifact::class)->page($batch->reference, 1, 50);

        $this->assertSame(2, $page['total'], 'lines are still counted honestly');
        $this->assertCount(1, $page['rows'], 'the malformed line was skipped, not fatal');
    }

    public function test_an_invalid_reference_cannot_reach_a_path(): void
    {
        $artifact = app(SmartImportArtifact::class);

        foreach (['../../etc/passwd', 'not-hex', '', str_repeat('a', 41)] as $bad) {
            $this->assertFalse($artifact->exists($bad), "[{$bad}] resolved to a path");
        }
    }

    // -- the hierarchy plan ----------------------------------------------------

    public function test_repeated_proposals_deduplicate_to_one_plan_entry(): void
    {
        $rows = [];
        foreach (range(1, 25) as $i) {
            // Twenty-five rows, all naming the same missing entity and place.
            $rows[] = [(string) (1000 + $i), 'شركة الشام', 'جهة جديدة', 'مكان جديد'];
        }

        $batch = $this->preview($this->classificationManager(), $rows);
        $plan = $batch->summary['hierarchy_plan'];

        $this->assertCount(0, $plan['classifications'], 'the existing classification was proposed');
        $this->assertCount(1, $plan['entities'], 'the entity was proposed more than once');
        $this->assertCount(1, $plan['distribution_places'], 'the place was proposed more than once');
        $this->assertSame(25, $batch->summary['hierarchy_creations']);
    }

    /**
     * The rule this replaced said one name under two Entities was two Places.
     *
     * It was wrong about the model. A Distribution Place is shared through
     * `entity_distribution_place_assignments`, and one depot serving two
     * branches of one company is one record with two links — not two records
     * that look identical and neither of which is the one requests were filed
     * against. The new boundary is the Classification, and the test below holds
     * the other half of it: two Classifications really are two Places.
     */
    public function test_one_place_name_in_one_classification_is_one_place_and_many_links(): void
    {
        $other = new Entity;
        $other->forceFill(['classification_id' => $this->mine->id, 'name' => 'جهة أخرى'])->save();

        $batch = $this->preview($this->classificationManager(), [
            ['700', 'شركة الشام', 'المدير محمد', 'مكان مشترك'],
            ['800', 'شركة الشام', 'جهة أخرى', 'مكان مشترك'],
        ]);

        $places = $batch->summary['hierarchy_plan']['distribution_places'];
        $this->assertCount(1, $places, 'the shared place was planned twice');
        $this->assertSame(2, $places[0]['entity_count'], 'both branches should be linked to it');
        $this->assertSame(2, $batch->summary['hierarchy_plan']['assignments']);
    }

    public function test_the_same_place_name_in_two_classifications_stays_two_places(): void
    {
        $theirs = Classification::create(['name' => 'شركة الفرات']);
        $theirEntity = new Entity;
        $theirEntity->forceFill(['classification_id' => $theirs->id, 'name' => 'مدير الفرات'])->save();

        $batch = $this->preview($this->classificationManager(), [
            ['700', 'شركة الشام', 'المدير محمد', 'مكان مشترك'],
            ['800', 'شركة الفرات', 'مدير الفرات', 'مكان مشترك'],
        ]);

        // Two companies, two depots that happen to share a name. Collapsing them
        // would put one company's accounts in the other's location.
        $this->assertCount(2, $batch->summary['hierarchy_plan']['distribution_places']);
    }

    // -- repeated rows ---------------------------------------------------------

    /**
     * A repeat is not automatically a problem, and a contradiction always is.
     *
     * Every duplicate used to be blocked. Most of the time that was wrong in
     * practice: an export assembled from two sheets lists the same account twice
     * with the same values, and refusing it made the operator hand-edit a file
     * that described nothing incorrectly.
     *
     * So the payloads are compared. What must never happen is the other error —
     * two rows that disagree being merged, which picks one silently and files a
     * guess as a fact. These two tests are the pair; neither is meaningful alone.
     */
    public function test_identical_repeated_rows_merge_into_one(): void
    {
        $batch = $this->preview($this->admin(), [
            ['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
            ['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
            ['800', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
        ]);

        $this->assertSame(3, $batch->summary['rows'], 'a merged row stopped being counted');
        $this->assertSame(1, $batch->summary['deduplicated']);
        $this->assertSame(2, $batch->summary['valid']);
        $this->assertSame(0, $batch->summary['blocked']);
        $this->assertSame(2, $batch->summary['unique_accounts']);
        $this->assertSame(
            ['duplicate_rows_merged' => 1],
            $batch->summary['warned_by'],
            'the merge happened without being reported',
        );
    }

    public function test_repeated_rows_that_disagree_block_every_occurrence(): void
    {
        $other = new Entity;
        $other->forceFill(['classification_id' => $this->mine->id, 'name' => 'جهة أخرى'])->save();

        $batch = $this->preview($this->admin(), [
            ['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
            ['700', 'شركة الشام', 'جهة أخرى', 'مدرسة الزهور'],
            ['800', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
        ]);

        // Both of them, not one. There is no rule that says which was meant, and
        // first-wins and last-wins are each a guess dressed as one.
        $this->assertSame(2, $batch->summary['blocked']);
        $this->assertSame(
            ['conflicting_duplicate_account_number' => 2],
            $batch->summary['blocked_by'],
        );
        $this->assertSame(0, $batch->summary['deduplicated'], 'a contradiction was merged');
        $this->assertSame(1, $batch->summary['conflicting_accounts']);

        // The account the file was not confused about is unaffected.
        $this->assertSame(1, $batch->summary['valid']);
    }

    public function test_a_merged_repeat_writes_the_account_once(): void
    {
        // The apply reaches the same verdict from the same file, so the row that
        // was merged in the preview is not written a second time here.
        $actor = $this->admin();
        $batch = $this->preview($actor, [
            ['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
            ['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
        ]);

        $result = app(SmartImportApplyService::class)->apply($actor, $batch->reference);

        $this->assertSame(1, $result['accounts']['inserted']);
        $this->assertSame(1, StarlinkAccount::query()->where('account_number', '700')->count());
    }

    public function test_a_contradicted_account_is_not_written_at_all(): void
    {
        $actor = $this->admin();
        $other = new Entity;
        $other->forceFill(['classification_id' => $this->mine->id, 'name' => 'جهة أخرى'])->save();

        $batch = $this->preview($actor, [
            ['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
            ['700', 'شركة الشام', 'جهة أخرى', 'مدرسة الزهور'],
            ['800', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
        ]);

        app(SmartImportApplyService::class)->apply($actor, $batch->reference);

        $this->assertNull(StarlinkAccount::query()->where('account_number', '700')->first());
        $this->assertNotNull(StarlinkAccount::query()->where('account_number', '800')->first());
    }
    // -- blocked rows ----------------------------------------------------------

    public function test_a_blocked_row_is_counted_and_reasoned(): void
    {
        $batch = $this->preview($this->employee(), [
            ['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
            ['800', 'شركة الشام', 'جهة غير موجودة', 'مكان'],
        ]);

        $this->assertSame(2, $batch->summary['rows']);
        $this->assertSame(1, $batch->summary['valid']);
        $this->assertSame(1, $batch->summary['blocked']);

        // Grouped by reason with a count, not a list of rows. The per-row detail
        // is in the artifact, which pages and filters; the summary is what an
        // operator reads first and it has to stay readable at 1,050 blockers.
        $this->assertSame(
            [HierarchyResolution::REQUIRES_ADMIN => 1],
            $batch->summary['blocked_by'],
        );
    }

    /**
     * This replaced a rule that capped a per-row sample at N and declared the
     * overflow.
     *
     * The cap existed because the summary held one entry per blocked row, which
     * on a real file was a thousand near-identical sentences an operator had to
     * scroll past. Grouping removes both the wall and the need to hide part of
     * it: twenty rows blocked for one reason are one line saying twenty, and
     * nothing is truncated because nothing repeats.
     */
    public function test_blocked_rows_group_by_reason_and_nothing_is_hidden(): void
    {
        $rows = [];
        foreach (range(1, 20) as $i) {
            $rows[] = [(string) (1000 + $i), 'شركة الشام', 'جهة غير موجودة', 'مكان'];
        }

        $batch = $this->preview($this->employee(), $rows);

        $this->assertSame(20, $batch->summary['blocked']);
        $this->assertSame(
            [HierarchyResolution::REQUIRES_ADMIN => 20],
            $batch->summary['blocked_by'],
        );

        // Every one of them is still individually reachable, a page at a time.
        $page = app(SmartImportArtifact::class)->page($batch->reference, 1, 50, 'blocked');
        $this->assertSame(20, $page['total']);
    }

    public function test_a_conflict_entry_carries_no_cell_values(): void
    {
        $batch = $this->preview($this->employee(), [
            ['700', 'شركة الشام', 'جهة سرية', 'مكان سري'],
        ]);

        $encoded = (string) json_encode($batch->summary['blocked_by'], JSON_UNESCAPED_UNICODE);

        $this->assertStringNotContainsString('جهة سرية', $encoded);
        $this->assertStringNotContainsString('مكان سري', $encoded);
        $this->assertStringNotContainsString('700', $encoded);
        // Machine-readable reasons and counts. Nothing the file said.
        foreach ($batch->summary['blocked_by'] as $reason => $count) {
            $this->assertMatchesRegularExpression('/^[a-z_]+$/', (string) $reason);
            $this->assertIsInt($count);
        }
    }

    // -- account effect --------------------------------------------------------

    public function test_create_update_and_unchanged_are_distinguished(): void
    {
        $this->existingAccount('700');

        $upsert = $this->preview($this->admin(), [
            ['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
            ['900', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
        ], mode: AccountImportBatch::MODE_UPSERT);

        $this->assertSame(1, $upsert->summary['update']);
        $this->assertSame(1, $upsert->summary['create']);

        $insertOnly = $this->preview($this->admin(), [
            ['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
        ], mode: AccountImportBatch::MODE_INSERT_ONLY);

        // insert_only leaves an existing account alone.
        $this->assertSame(1, $insertOnly->summary['unchanged']);
        $this->assertSame(0, $insertOnly->summary['update']);
    }

    public function test_an_identifier_held_by_another_account_blocks_the_row(): void
    {
        // 700 already owns SN-700. Row 900 claims it too, so the file describes
        // two accounts at once and we refuse rather than pick.
        $this->existingAccount('700', 'SN-700');
        $this->existingAccount('900', 'SN-900');

        $batch = $this->preview($this->admin(), [
            ['900', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور', 'SN-700'],
        ], withSerial: true);

        $this->assertSame(1, $batch->summary['blocked']);
        $this->assertSame(['account_identifier_conflict' => 1], $batch->summary['blocked_by']);
    }

    // -- authorization ---------------------------------------------------------

    public function test_a_sender_and_billing_cannot_preview(): void
    {
        foreach ([User::ROLE_SENDER, User::ROLE_BILLING] as $role) {
            try {
                $this->preview(User::factory()->create(['role' => $role]), [
                    ['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
                ]);
                $this->fail("[{$role}] was allowed to preview");
            } catch (InvalidArgumentException $e) {
                $this->assertSame(SmartImportPreviewService::ERR_DENIED, $e->getMessage());
            }
        }

        $this->assertSame(0, AccountImportBatch::query()->count());
    }

    public function test_a_disabled_actor_cannot_preview(): void
    {
        $admin = $this->admin();
        $admin->forceFill(['disabled_at' => now()])->save();

        $this->expectException(InvalidArgumentException::class);
        $this->preview($admin, [['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور']]);
    }

    public function test_a_supervisor_previews_only_its_own_classification(): void
    {
        $theirs = Classification::create(['name' => 'شركة الفرات']);
        $theirEntity = new Entity;
        $theirEntity->forceFill(['classification_id' => $theirs->id, 'name' => 'مدير الفرات'])->save();

        $batch = $this->preview($this->supervisor(), [
            ['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
            ['900', 'شركة الفرات', 'مدير الفرات', 'مركز الفرات'],
        ]);

        $this->assertSame(1, $batch->summary['valid'], 'a foreign row was accepted');
        $this->assertSame(1, $batch->summary['blocked']);
        $this->assertSame(
            [HierarchyResolution::CLASSIFICATION_SCOPE => 1],
            $batch->summary['blocked_by'],
        );

        // And nothing about the foreign branch is described back.
        $encoded = (string) json_encode($batch->summary, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('شركة الفرات', $encoded);
        $this->assertStringNotContainsString('مدير الفرات', $encoded);
    }

    public function test_an_invalid_mode_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(SmartImportPreviewService::ERR_MODE);

        $this->preview($this->admin(), [['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور']], mode: 'delete_everything');
    }

    public function test_a_non_csv_upload_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(SmartImportPreviewService::ERR_FILE);

        $this->preview($this->admin(), [['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور']], filename: 'payload.xlsx');
    }

    public function test_an_oversized_file_is_refused_before_analysis(): void
    {
        config()->set('accounts.smart_import.max_file_bytes', 64);

        $rows = [];
        foreach (range(1, 50) as $i) {
            $rows[] = [(string) (1000 + $i), 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'];
        }

        try {
            $this->preview($this->admin(), $rows);
            $this->fail('an oversized file should be refused');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(SmartImportPreviewService::ERR_FILE, $e->getMessage());
        }

        $this->assertSame(0, AccountImportBatch::query()->count());
    }

    // -- query batching --------------------------------------------------------

    public function test_query_count_does_not_scale_with_rows(): void
    {
        // The N+1 guard at the preview level. Two files, one ten times bigger;
        // the query count must be driven by chunks, not rows.
        $small = [];
        foreach (range(1, 20) as $i) {
            $small[] = [(string) (1000 + $i), 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'];
        }
        $large = [];
        foreach (range(1, 200) as $i) {
            $large[] = [(string) (2000 + $i), 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'];
        }

        $count = function (array $rows): int {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->preview($this->admin(), $rows);
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };

        $smallQueries = $count($small);
        $largeQueries = $count($large);

        // Ten times the rows must not mean anything like ten times the queries.
        $this->assertLessThan(
            $smallQueries * 3,
            $largeQueries,
            "20 rows took {$smallQueries} queries, 200 rows took {$largeQueries} — looks like N+1",
        );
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

    /**
     * @param  list<list<string>>  $rows  [number, classification, entity, place, serial?]
     */
    private function preview(
        User $actor,
        array $rows,
        string $mode = AccountImportBatch::MODE_UPSERT,
        string $filename = 'accounts.csv',
        bool $empty = false,
        bool $withSerial = false,
    ): AccountImportBatch {
        $header = $withSerial
            ? 'رقم الحساب,التصنيف,الجهة,مكان التوزيع,السيريال'
            : 'رقم الحساب,التصنيف,الجهة,مكان التوزيع';

        $body = $empty ? '' : $header."\n".implode("\n", array_map(
            static fn (array $row): string => implode(',', $row),
            $rows,
        ))."\n";

        $path = (string) tempnam(sys_get_temp_dir(), 'si-');
        file_put_contents($path, $body);

        $result = app(SmartImportPreviewService::class)->create(
            $actor,
            new UploadedFile($path, $filename, 'text/csv', null, true),
            $mode,
        );

        return $result['batch'];
    }

    private function existingAccount(string $number, ?string $serial = null): void
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'classification_id' => $this->mine->id,
            'entity_id' => $this->myEntity->id,
            'distribution_place_id' => $this->myPlace->id,
        ] + ($serial !== null ? ['serial_number' => $serial] : []))->save();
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

    private function employee(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user, PlatformPermissionService::ACCOUNTS_IMPORT, new GrantExplicitPermissionCommand,
        );

        return $user->fresh();
    }

    /**
     * `ROW_ERROR_CODES` must list every code the reader can actually emit.
     *
     * The frontend translates blocked reasons from a map, and the JS contract
     * test asserts that map covers this list. That chain only holds if this end
     * of it is honest: a code added to `rowError()` and not added here would
     * satisfy both tests and still reach an operator as "unknown reason", which
     * is exactly what happened to all six of them.
     *
     * So this reads the source rather than trusting a fixture. A test that
     * exercised six known codes would only ever prove the six it knew about —
     * the same mistake one layer down.
     */
    public function test_the_declared_row_error_codes_are_every_code_the_reader_emits(): void
    {
        $source = (string) file_get_contents(
            (new \ReflectionClass(AccountCsvReader::class))->getFileName()
        );

        preg_match_all("/rowError\(\s*\\\$line,\s*'([a-z_]+)'/", $source, $matches);

        /*
         * Two families of code are emitted without a literal at the call site
         * and so cannot be scanned for.
         *
         * `duplicate_account_number` is built inline now that a repeated row
         * keeps its data — the planner compares payloads and only blocks when
         * they disagree, which it cannot do from a row that was thrown away.
         * The financial codes come from the parser's own exception, so their
         * literals live in `FinancialCellParser`.
         *
         * Both are still declared, because declaring them is what gives the
         * frontend something to translate. They are listed here rather than
         * scanned so that adding a *third* unscannable code without declaring it
         * still fails this test.
         */
        $emitted = array_merge(
            $matches[1],
            ['duplicate_account_number'],
            FinancialCellParser::ERROR_CODES,
        );
        $emitted = array_values(array_unique($emitted));

        sort($emitted);
        $declared = AccountCsvReader::ROW_ERROR_CODES;
        sort($declared);

        $this->assertNotEmpty($matches[1], 'the source scan matched nothing — the call shape changed');
        $this->assertSame(
            $declared,
            $emitted,
            'AccountCsvReader::ROW_ERROR_CODES no longer matches the codes the reader emits, '
            .'so a rejected row would reach the operator as "unknown reason"',
        );
    }

    private function supervisor(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_CLASSIFICATION_SUPERVISOR]);
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id, 'classification_id' => $this->mine->id, 'granted_at' => now(),
        ])->save();

        return $user->fresh();
    }
}
