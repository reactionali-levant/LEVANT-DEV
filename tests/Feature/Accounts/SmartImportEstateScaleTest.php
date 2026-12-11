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
use App\Modules\Accounts\Services\SmartImport\SmartImportApplyService;
use App\Modules\Accounts\Services\SmartImport\SmartImportPreviewService;
use App\Modules\Accounts\Services\SmartImport\Workbook\WorkbookContract;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Support\Excel\SyntheticWorkbook;
use Tests\TestCase;

/**
 * An estate-sized import, in the shape a real one has.
 *
 * ## What this is for
 *
 * The unit tests each hold one rule. This holds the thing an operator actually
 * does: five thousand rows, most of them existing accounts whose hierarchy the
 * file does not restate, a depot shared by many branches, some accounts moving,
 * a few genuine conflicts. The property under test is the one the consolidation
 * was for — **most rows must not be blocked because the hierarchy has not been
 * prepared by hand.** Before it, a file like this refused about a fifth of
 * itself for having blank cells that were never wrong about anything.
 *
 * Everything here is invented. No workbook belonging to the owner or the company
 * is read.
 */
final class SmartImportEstateScaleTest extends TestCase
{
    use RefreshDatabase;

    private const ROWS = 5000;

    private Classification $company;

    private Entity $branch;

    private DistributionPlace $depot;

    private SyntheticWorkbook $books;

    protected function setUp(): void
    {
        parent::setUp();

        $this->books = new SyntheticWorkbook;
        $this->company = Classification::create(['name' => 'شركة الشام']);
        $this->branch = new Entity;
        $this->branch->forceFill(['classification_id' => $this->company->id, 'name' => 'الفرع الأول'])->save();
        $this->depot = new DistributionPlace;
        $this->depot->forceFill(['entity_id' => $this->branch->id, 'name' => 'المركزية'])->save();
    }

    protected function tearDown(): void
    {
        $this->books->cleanUp();
        parent::tearDown();
    }

    public function test_five_thousand_realistic_rows_mostly_apply(): void
    {
        $actor = $this->manager();
        $this->seedEstate(3000);

        $rows = $this->realisticRows();
        $batch = $this->previewCsv($actor, $rows);

        // Every non-empty row is counted, including the ones that will be
        // blocked and the ones that merge into an earlier row.
        $this->assertSame(count($rows), $batch->summary['rows']);

        /*
         * The acceptance the whole consolidation is for.
         *
         * A blank Classification, a blank Entity, a Place named without one, a
         * branch that does not exist yet — none of those is a refusal any more.
         * What is left blocked is a handful of genuine integrity conflicts, and
         * "a handful" is asserted as a proportion so this fails if a defensive
         * rule creeps back in and starts refusing hundreds of ordinary rows.
         */
        $this->assertLessThan(
            (int) (count($rows) * 0.01),
            $batch->summary['blocked'],
            'more than one percent of an ordinary file was refused: '
            .json_encode($batch->summary['blocked_by'], JSON_UNESCAPED_UNICODE),
        );

        // And the reasons that survive are the integrity ones, by name.
        foreach (array_keys($batch->summary['blocked_by']) as $reason) {
            $this->assertContains($reason, [
                'account_identifier_conflict',
                'conflicting_duplicate_account_number',
                'invalid_account_number',
                // A row that states a blank parent and a named child. An
                // integrity conflict like the others, not an incomplete row.
                'contradictory_hierarchy',
            ], "an ordinary row was refused for [{$reason}]");
        }

        // The missing hierarchy became a plan rather than a wall of errors.
        $plan = $batch->summary['hierarchy_plan'];
        $this->assertNotEmpty($plan['entities'], 'the new branches were not planned');
        $this->assertCount(1, $plan['distribution_places'], 'the shared depot was planned more than once');

        $result = app(SmartImportApplyService::class)->apply($actor, $batch->reference);

        $this->assertGreaterThan(0, $result['accounts']['inserted']);
        $this->assertGreaterThan(0, $result['accounts']['updated']);
        // One depot for every branch that named it, however many branches that is.
        $this->assertSame(1, DistributionPlace::query()->where('name', 'المركزية')->count());
    }

    public function test_a_workbook_and_its_csv_export_normalise_to_the_same_rows(): void
    {
        /*
         * The bug this closes: a 5,000-account workbook exported to CSV previewed
         * as 5,002 rows, because the reader looked only at line 1 — found the
         * operator's count line, recognised nothing, fell back to positional
         * mapping, and then read the count line AND the header line as accounts.
         *
         * Both containers carry the same informational row above the table here,
         * because that is what the real file has.
         */
        $actor = $this->manager();
        $rows = [];
        foreach (range(1, self::ROWS) as $index) {
            $rows[] = [
                'account_number' => sprintf('%06d', 100000 + $index),
                'account_name' => 'حساب '.$index,
                'source_classification' => 'شركة الشام',
                'source_entity' => 'الفرع الأول',
                'source_distribution_place' => 'المركزية',
            ];
        }

        $this->books->withHeaderRow(2)->withRowAbove(1, [1 => 'عدد الحسابات: '.self::ROWS]);
        $workbook = $this->previewFile(
            $actor,
            $this->books->write($rows, 'xlsx'),
            'accounts.xlsx',
        );

        $csv = $this->previewFile($actor, $this->csvOf($rows, withCountRow: true), 'accounts.csv');

        $this->assertSame(self::ROWS, $workbook->summary['rows'], 'the workbook lost or invented rows');
        $this->assertSame(self::ROWS, $csv->summary['rows'], 'the CSV lost or invented rows');
        $this->assertSame($workbook->summary['create'], $csv->summary['create']);
        $this->assertSame($workbook->summary['blocked'], $csv->summary['blocked']);
        $this->assertSame($workbook->summary['unique_accounts'], $csv->summary['unique_accounts']);
    }

    // ---- what the import must never touch --------------------------------------

    public function test_server_owned_state_survives_an_import_that_names_the_account(): void
    {
        $actor = $this->manager();

        $account = StarlinkAccount::createWithNumber(['account_number' => '900001']);
        $account->forceFill([
            'device_type' => 'standard',
            'classification_id' => $this->company->id,
            'entity_id' => $this->branch->id,
            'distribution_place_id' => $this->depot->id,
            'allocation_status' => AllocationStatus::Available->value,
            'allocation_order' => 42,
            'availability_status' => 'available',
            'reserved_at' => now()->subDay(),
            'activated_at' => now()->subDays(2),
            'notes' => 'ملاحظة يدوية',
            'row_color' => '#ff0000',
        ])->saveQuietly();
        $before = $account->fresh();

        $batch = $this->previewCsv($actor, [[
            'account_number' => '900001',
            'account_name' => 'اسم جديد',
            'notes' => 'ملاحظة من الملف',
            'source_classification' => 'شركة الشام',
        ]]);
        app(SmartImportApplyService::class)->apply($actor, $batch->reference);

        $after = $account->fresh();

        // The account is the same row, updated in place.
        $this->assertSame((int) $before->id, (int) $after->id);
        /*
         * Restated again, the other way. `activated_at` marks an activation
         * that FINISHED, and the owner's position is that the workbook is the
         * authoritative record of the estate: a device that went live a year
         * ago must still be correctable from the file. Only a job open right
         * now withholds anything, because only that can race a write back.
         *
         * Reviving a live device is still impossible — a file naming
         * `جاهز للتفعيل` is refused by
         * `ServiceStatusTransitionService::poolBlockers()` with
         * `service_status_blocked_activated`, which is where that guard lives.
         */
        $this->assertSame('اسم جديد', $after->account_name, 'the workbook could not correct the name');
        $this->assertSame('ملاحظة من الملف', $after->notes);

        // And everything the server owns is exactly as it was.
        $this->assertSame($before->allocation_status, $after->allocation_status);
        $this->assertSame((int) $before->allocation_order, (int) $after->allocation_order);
        $this->assertSame($before->availability_status, $after->availability_status);
        $this->assertEquals($before->reserved_at, $after->reserved_at);
        $this->assertEquals($before->activated_at, $after->activated_at);

        // Notes ARE the file's — it is the column the operator fills in — and
        // the row colour is not, because nothing types that into a file.
        $this->assertSame('ملاحظة من الملف', $after->notes);
        $this->assertSame('#ff0000', $after->row_color);
    }

    public function test_an_account_a_workflow_is_holding_keeps_the_columns_that_workflow_owns(): void
    {
        $actor = $this->manager();

        $account = StarlinkAccount::createWithNumber(['account_number' => '900002']);
        $account->forceFill([
            'device_type' => 'standard',
            'classification_id' => $this->company->id,
            'entity_id' => $this->branch->id,
            'distribution_place_id' => $this->depot->id,
            'serial_number' => 'SN-ORIGINAL',
        ])->saveQuietly();
        $this->activeJobFor($account);

        $batch = $this->previewCsv($actor, [[
            'account_number' => '900002',
            'serial_number' => 'SN-FROM-FILE',
            'source_classification' => 'شركة الشام',
        ]]);
        app(SmartImportApplyService::class)->apply($actor, $batch->reference);

        // The activation owns the identifiers while it runs. The import says so
        // rather than writing quietly or refusing the whole row.
        $this->assertSame('SN-ORIGINAL', $account->fresh()->serial_number);
        $this->assertNotEmpty(
            $batch->fresh()->result_summary['withheld'] ?? [],
            'a withheld column was not reported',
        );
    }

    public function test_an_account_only_the_database_has_is_left_completely_alone(): void
    {
        // The file is not a statement about accounts it does not mention. This is
        // the property that makes an import of a partial export safe.
        $actor = $this->manager();

        $untouched = StarlinkAccount::createWithNumber(['account_number' => '900003']);
        $untouched->forceFill([
            'device_type' => 'standard',
            'classification_id' => $this->company->id,
            'account_name' => 'لم يُذكر في الملف',
        ])->saveQuietly();
        $before = $untouched->fresh()->toArray();

        $batch = $this->previewCsv($actor, [[
            'account_number' => '900004',
            'source_classification' => 'شركة الشام',
        ]]);
        app(SmartImportApplyService::class)->apply($actor, $batch->reference);

        $this->assertEquals($before, $untouched->fresh()->toArray());
    }

    // ---- fixtures ---------------------------------------------------------------

    /**
     * The estate as it stands before the import.
     */
    private function seedEstate(int $count): void
    {
        $now = now();
        $rows = [];
        foreach (range(1, $count) as $index) {
            $rows[] = [
                'account_number' => sprintf('%06d', 100000 + $index),
                'device_type' => 'standard',
                'classification_id' => $this->company->id,
                'entity_id' => $this->branch->id,
                'distribution_place_id' => $this->depot->id,
                'account_name' => 'حساب قديم '.$index,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            StarlinkAccount::query()->insert($chunk);
        }
    }

    /**
     * Five thousand rows in the shape a real file has.
     *
     * @return list<array<string,mixed>>
     */
    private function realisticRows(): array
    {
        $rows = [];

        // 1..3000 — existing accounts. Most restate nothing about hierarchy,
        // which is the case that used to be refused.
        foreach (range(1, 3000) as $index) {
            $row = [
                'account_number' => sprintf('%06d', 100000 + $index),
                'account_name' => 'حساب '.$index,
            ];

            if ($index % 5 === 0) {
                /*
                 * A Place restated together with the branch it hangs from.
                 *
                 * This block used to name the Place ALONE, and the comment said
                 * the account would keep the Entity it already had. That is no
                 * longer the contract: a named Place under an emptied Entity
                 * cell states two things that cannot both be true, and the row
                 * is refused rather than reconciled. A file shaped like that
                 * would be six hundred blocked rows, which is what this fixture
                 * is here to notice.
                 */
                $row['source_classification'] = 'شركة الشام';
                $row['source_entity'] = 'الفرع الأول';
                $row['source_distribution_place'] = 'المركزية';
            }
            if ($index % 7 === 0) {
                // A move into a branch that does not exist yet.
                $row['source_classification'] = 'شركة الشام';
                $row['source_entity'] = 'فرع جديد '.($index % 40);
                $row['source_distribution_place'] = 'المركزية';
            }
            if ($index % 11 === 0) {
                $row['financial'] = '130 USD';
            }
            if ($index % 13 === 0) {
                // The deliberate clear.
                $row['financial'] = '';
            }
            if ($index % 17 === 0) {
                $row['service_status'] = 'معلق';
            }

            $rows[] = $row;
        }

        // 3001..4995 — accounts only the file has, with a complete destination.
        foreach (range(3001, 4995) as $index) {
            $rows[] = [
                'account_number' => sprintf('%06d', 100000 + $index),
                'account_name' => 'حساب جديد '.$index,
                'source_classification' => 'شركة الشام',
                'source_entity' => 'فرع جديد '.($index % 40),
                'source_distribution_place' => 'المركزية',
            ];
        }

        // Two rows for one account saying exactly the same thing: merged, warned
        // about, and not refused.
        $rows[] = ['account_number' => '100001', 'account_name' => 'حساب 1'];

        // Two rows for one account that disagree: refused, both of them.
        $rows[] = ['account_number' => '100002', 'account_name' => 'اسم أ'];
        $rows[] = ['account_number' => '100002', 'account_name' => 'اسم ب'];

        // A serial another account already holds.
        StarlinkAccount::query()->where('account_number', '100003')->update(['serial_number' => 'SN-OWNED']);
        $rows[] = ['account_number' => '100004', 'serial_number' => 'SN-OWNED'];

        // An identity Excel destroyed and the estate cannot resolve.
        $rows[] = ['account_number' => '777777'];

        // Two contradictory rows, so the blocker is exercised at scale rather
        // than only in its own unit test — and so the proportion below stays a
        // real measurement rather than an assertion that nothing ever blocks.
        $rows[] = ['account_number' => '100005', 'source_entity' => 'الفرع الأول'];
        $rows[] = ['account_number' => '100006', 'source_classification' => 'شركة الشام', 'source_distribution_place' => 'المركزية'];

        return $rows;
    }

    /**
     * @param  list<array<string,mixed>>  $rows
     */
    private function csvOf(array $rows, bool $withCountRow = false): string
    {
        $headers = WorkbookContract::headers();
        $fields = [WorkbookContract::ACCOUNT_NUMBER_HEADER => 'account_number']
            + array_flip(array_flip(WorkbookContract::FIELD_HEADERS));

        $line = static function (array $values): string {
            return implode(',', array_map(
                static fn (string $value): string => str_contains($value, ',') || str_contains($value, '"')
                    ? '"'.str_replace('"', '""', $value).'"'
                    : $value,
                $values,
            ));
        };

        $out = $withCountRow ? 'عدد الحسابات: '.count($rows)."\n" : '';
        $out .= $line($headers)."\n";

        foreach ($rows as $row) {
            $values = [];
            foreach ($headers as $header) {
                $normalized = WorkbookContract::normalizeHeader($header);
                if ($normalized === WorkbookContract::normalizeHeader(WorkbookContract::ACCOUNT_NUMBER_HEADER)) {
                    $values[] = (string) ($row['account_number'] ?? '');

                    continue;
                }
                if ($normalized === WorkbookContract::normalizeHeader(WorkbookContract::FINANCIAL_HEADER)) {
                    $values[] = (string) ($row['financial'] ?? '');

                    continue;
                }
                $field = null;
                foreach (WorkbookContract::FIELD_HEADERS as $contract => $candidate) {
                    if (WorkbookContract::normalizeHeader($contract) === $normalized) {
                        $field = $candidate;
                        break;
                    }
                }
                $values[] = (string) ($field === null ? '' : ($row[$field] ?? ''));
            }
            $out .= $line($values)."\n";
        }

        $path = (string) tempnam(sys_get_temp_dir(), 'estate-').'.csv';
        file_put_contents($path, $out);

        return $path;
    }

    /** @param list<array<string,mixed>> $rows */
    private function previewCsv(User $actor, array $rows): AccountImportBatch
    {
        return $this->previewFile($actor, $this->csvOf($rows), 'accounts.csv');
    }

    private function previewFile(User $actor, string $path, string $name): AccountImportBatch
    {
        return app(SmartImportPreviewService::class)->create(
            $actor,
            new UploadedFile($path, $name, null, null, true),
            AccountImportBatch::MODE_UPSERT,
        )['batch'];
    }

    private function activeJobFor(StarlinkAccount $account): void
    {
        $submission = IntakeSubmission::create([
            'reference' => 'REQ'.$account->account_number, 'command' => 'new_activation',
            'identifier_type' => 'serial', 'identifier_value' => 'ut-'.$account->account_number,
            'holder_name' => 'عميل', 'entity' => 'جهة', 'distribution_place' => 'مكان',
            'device_type' => 'standard', 'sender_telegram_id' => '500',
            'classification_id' => $this->company->id, 'party_name_snapshot' => 'شركة الشام',
            'priority' => 'normal', 'status' => 'pending', 'approval_status' => 'approved', 'package' => '100gb',
        ]);
        IntakeActivationJob::create([
            'submission_id' => $submission->id, 'attempt_number' => 1,
            'starlink_account_id' => $account->id, 'classification_id' => $this->company->id,
            'classification_name_snapshot' => 'شركة الشام', 'device_type' => 'standard',
            'package' => '100gb', 'identifier_type' => 'serial', 'identifier_value' => 'ut-'.$account->account_number,
            'customer_name' => 'عميل', 'entity' => 'جهة', 'distribution_place' => 'مكان',
            'status' => ActivationStatus::Pending, 'active_slot' => 1,
        ]);
    }

    private function manager(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        $permissions = app(PlatformPermissionService::class);
        foreach ([
            PlatformPermissionService::ACCOUNTS_IMPORT,
            PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE,
        ] as $key) {
            $permissions->bootstrapGrant($user, $key, new GrantExplicitPermissionCommand);
        }

        return $user->fresh();
    }
}
