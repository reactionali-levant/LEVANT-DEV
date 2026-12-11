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
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\SmartImport\SmartImportApplyService;
use App\Modules\Accounts\Services\SmartImport\SmartImportPreviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * An unclassified account is not up for grabs.
 *
 * Smart Import selects the rows it writes purely from the `account_number`
 * cells in the uploaded file — an unscoped `whereIn` — and the write itself was
 * never gated by `AccountScopeResolver`. Confinement rested entirely on
 * `HierarchyResolutionService` comparing the account's CURRENT classification
 * against the actor's, which is a comparison an account with
 * `classification_id IS NULL` simply passes. A scoped importer could therefore
 * upload a file naming any unclassified account number and have it written and
 * re-filed into their own branch.
 *
 * That population is not hypothetical: the `missing_classification` filter, the
 * `pending_classification_*` columns and `UnifiedAccountService::clearLocation()`
 * all exist because it is normal.
 *
 * The sibling writer, `ExcelAccountSyncService::writeRow()`, already runs every
 * locked account through `$this->scopes->apply(...)->exists()` and refuses with
 * `account_outside_scope`. This asserts Smart Import does the same, on BOTH
 * legs — apply, because that is what writes, and preview, because a preview
 * that reports "1 account will be updated" for a number the actor cannot see is
 * an existence oracle for the rest of the estate.
 */
final class SmartImportScopeBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private Classification $mine;

    private Classification $foreign;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mine = $this->branch('شركة الشام', 'المدير محمد', 'مدرسة الزهور');
        $this->foreign = $this->branch('شركة الفرات', 'مدير الفرات', 'مركز الفرات');
        app(DistributionPlacePublicCodeService::class)->backfill(true);
    }

    // ---- apply: the write ----------------------------------------------------

    public function test_a_scoped_importer_cannot_claim_an_unclassified_account(): void
    {
        // An account nobody has filed yet. Not the actor's, not anybody's.
        StarlinkAccount::createWithNumber(['account_number' => '900001']);

        $actor = $this->supervisorOf($this->mine);
        $batch = $this->preview($actor, [['900001', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور']]);

        $result = app(SmartImportApplyService::class)->apply($actor, $batch->reference);

        $account = StarlinkAccount::where('account_number', '900001')->firstOrFail();
        $this->assertNull(
            $account->classification_id,
            'an unclassified account was claimed into the branch of the importer',
        );
        $this->assertSame(0, (int) ($result['accounts']['updated'] ?? 0));
        $this->assertGreaterThan(
            0,
            (int) ($result['accounts']['blocked'] ?? 0),
            'the row must be counted as blocked, not silently skipped',
        );
    }

    public function test_a_scoped_importer_cannot_overwrite_another_branch_account(): void
    {
        $this->existingAccount('900002', $this->foreign);

        $actor = $this->supervisorOf($this->mine);
        $batch = $this->preview($actor, [['900002', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور']]);

        app(SmartImportApplyService::class)->apply($actor, $batch->reference);

        $account = StarlinkAccount::where('account_number', '900002')->firstOrFail();
        $this->assertSame(
            (int) $this->foreign->id,
            (int) $account->classification_id,
            'a foreign account was re-filed',
        );
    }

    /**
     * The control. Without it a writer that refused everything would read as
     * the rule working.
     */
    public function test_an_importer_still_writes_inside_their_own_scope(): void
    {
        $this->existingAccount('900003', $this->mine);

        $actor = $this->supervisorOf($this->mine);
        $batch = $this->preview($actor, [['900003', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور']]);

        $result = app(SmartImportApplyService::class)->apply($actor, $batch->reference);

        $this->assertSame(0, (int) ($result['accounts']['blocked'] ?? 0), 'an in-scope row was refused');
        $this->assertSame(
            (int) $this->mine->id,
            (int) StarlinkAccount::where('account_number', '900003')->firstOrFail()->classification_id,
        );
    }

    /**
     * A brand-new account number is still insertable.
     *
     * The guard applies to accounts that ALREADY EXIST. Refusing an insert
     * because the actor cannot "see" a row that is not there yet would break
     * the ordinary case the feature exists for.
     */
    public function test_a_new_account_number_is_unaffected_by_the_guard(): void
    {
        $actor = $this->supervisorOf($this->mine);
        $batch = $this->preview($actor, [['900004', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور']]);

        app(SmartImportApplyService::class)->apply($actor, $batch->reference);

        $account = StarlinkAccount::where('account_number', '900004')->first();
        $this->assertNotNull($account, 'a new account number was refused');
        $this->assertSame((int) $this->mine->id, (int) $account->classification_id);
    }

    // ---- preview: the disclosure ---------------------------------------------

    public function test_the_preview_does_not_confirm_that_a_foreign_account_exists(): void
    {
        /*
         * Two numbers the actor cannot see: one that exists in another branch,
         * one that exists nowhere. If the preview distinguishes them, the file
         * is an oracle — upload a range of numbers, read which came back as
         * "will be updated", and the account numbers of the estate are
         * enumerable by somebody with no right to any of them.
         */
        $this->existingAccount('900005', $this->foreign);

        $actor = $this->supervisorOf($this->mine);
        $batch = $this->preview($actor, [
            ['900005', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
            ['900006', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
        ]);

        $summary = $batch->fresh()->summary ?? [];

        /*
         * Both numbers must land in the same bucket. The counters are the
         * oracle: an existing foreign account counts as `update`, an unknown
         * number as `create`, so a one-row file answers "does 900005 exist?".
         */
        $this->assertSame(0, (int) ($summary['update'] ?? 0),
            'a foreign account was reported as an update, confirming it exists');
        $this->assertSame(2, (int) ($summary['create'] ?? 0),
            'both unseeable numbers must read the same way');
    }

    // ---- fixtures --------------------------------------------------------------

    private function branch(string $classification, string $entity, string $place): Classification
    {
        $record = Classification::create(['name' => $classification]);
        $entityRow = new Entity;
        $entityRow->forceFill(['classification_id' => $record->id, 'name' => $entity])->save();
        $placeRow = new DistributionPlace;
        $placeRow->forceFill(['entity_id' => $entityRow->id, 'name' => $place])->save();

        return $record;
    }

    private function existingAccount(string $number, Classification $classification): void
    {
        $entity = Entity::where('classification_id', $classification->id)->firstOrFail();
        $place = DistributionPlace::where('entity_id', $entity->id)->firstOrFail();

        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
        ])->save();
    }

    /**
     * A classification supervisor — the actor the finding is actually about.
     *
     * NOT an employee-backed intake operator: an `employee` holds
     * `starlink-accounts.view.all`, so `AccountScopeResolver` returns them the
     * whole table and there is no visibility boundary to cross at all. A
     * supervisor is scoped by exactly one `user_scope_grants` row, which is what
     * makes "an account outside my branch" a meaningful category for them, and
     * their import authority comes from the own-classification hierarchy
     * permissions their role is seeded.
     */
    private function supervisorOf(Classification $classification): User
    {
        $user = User::factory()->create(['role' => User::ROLE_CLASSIFICATION_SUPERVISOR]);

        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id,
            'classification_id' => $classification->id,
            'granted_at' => now(),
        ])->save();

        return $user->fresh();
    }

    /** @param  list<list<string>>  $rows */
    private function preview(User $actor, array $rows): AccountImportBatch
    {
        $body = "رقم الحساب,التصنيف,الجهة,مكان التوزيع\n".implode("\n", array_map(
            static fn (array $row): string => implode(',', $row),
            $rows,
        ))."\n";

        $path = (string) tempnam(sys_get_temp_dir(), 'si-scope-');
        file_put_contents($path, $body);

        try {
            $result = app(SmartImportPreviewService::class)->create(
                $actor,
                new UploadedFile($path, 'accounts.csv', 'text/csv', null, true),
                AccountImportBatch::MODE_UPSERT,
            );
        } catch (InvalidArgumentException $e) {
            $this->fail('the preview was refused outright: '.$e->getMessage());
        }

        return $result['batch'];
    }
}
