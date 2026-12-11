<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\AccountImportBatch;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\AccountCapabilities;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\SmartImport\HierarchyResolution;
use App\Modules\Accounts\Services\SmartImport\SmartImportPreviewService;
use App\Modules\Accounts\Services\SmartImport\SmartImportScope;
use App\Modules\Accounts\Services\UserAssignmentService;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * An Intake Operator imports into the classifications they were assigned, and
 * nowhere else.
 *
 * The supervisor precedent decides the shape: its import authority comes from
 * its own-classification hierarchy permissions rather than from an import key,
 * and its branch is re-derived server-side from its assignment. An operator has
 * neither `user_scope_grants` nor `starlink-accounts.view`, so the canonical
 * authority is the one Intake already uses everywhere else —
 * `intake_operators.assignedClassifications`.
 *
 * The important half of these is negative. Authority from an assignment must
 * not become authority everywhere: an operator with two classifications may
 * write in exactly those two, may not name a third, and may not move an account
 * that already sits somewhere else — which is the row that would otherwise
 * quietly re-home another branch's estate.
 */
final class OperatorSmartImportScopeTest extends TestCase
{
    use RefreshDatabase;

    private Classification $first;

    private Classification $second;

    private Classification $foreign;

    protected function setUp(): void
    {
        parent::setUp();

        $this->first = $this->branch('شركة الشام', 'المدير محمد', 'مدرسة الزهور');
        $this->second = $this->branch('شركة حلب', 'مدير حلب', 'مركز حلب');
        $this->foreign = $this->branch('شركة الفرات', 'مدير الفرات', 'مركز الفرات');
        app(DistributionPlacePublicCodeService::class)->backfill(true);
    }

    // ---- authority -----------------------------------------------------------

    public function test_an_active_operator_may_preview_and_apply(): void
    {
        $scope = $this->scopeFor($this->operator([$this->first]));

        $this->assertTrue($scope->canPreview);
        $this->assertTrue($scope->canApply);
    }

    public function test_the_accounts_page_offers_the_import_panel_to_that_operator(): void
    {
        // The button being visible is not the authorisation — but a panel the
        // server would accept and the page hides is a feature nobody can reach.
        $capabilities = app(AccountCapabilities::class)->forUser($this->operator([$this->first]));

        $this->assertTrue($capabilities['can_import']);
    }

    public function test_an_inactive_operator_gets_nothing(): void
    {
        $user = $this->operator([$this->first]);
        IntakeOperator::query()->where('user_id', $user->id)->update(['is_active' => false]);

        $scope = $this->scopeFor($user->fresh());

        $this->assertFalse($scope->canPreview);
        $this->assertFalse($scope->canApply);
    }

    public function test_an_ordinary_sender_gains_nothing(): void
    {
        $sender = User::factory()->create(['role' => User::ROLE_SENDER]);

        $this->assertFalse($this->scopeFor($sender)->canPreview);
    }

    // ---- confinement ---------------------------------------------------------

    public function test_one_assigned_classification_behaves_exactly_like_a_supervisor_branch(): void
    {
        $scope = $this->scopeFor($this->operator([$this->first]));

        $this->assertSame($this->first->id, $scope->fixedClassificationId);

        // A blank classification cell therefore resolves to their branch, which
        // is the supervisor semantics reused rather than re-implemented.
        $batch = $this->preview($this->operator([$this->first]), [['700', '', '', '']]);
        $this->assertSame(1, $batch->summary['valid']);
    }

    public function test_rows_inside_the_assigned_classifications_are_accepted_and_a_third_is_refused(): void
    {
        $operator = $this->operator([$this->first, $this->second]);

        $batch = $this->preview($operator, [
            ['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
            ['800', 'شركة حلب', 'مدير حلب', 'مركز حلب'],
            ['900', 'شركة الفرات', 'مدير الفرات', 'مركز الفرات'],
        ]);

        $this->assertSame(2, $batch->summary['valid'], 'an assigned classification was refused');
        $this->assertSame(1, $batch->summary['blocked'], 'a foreign classification was accepted');
        $this->assertSame([HierarchyResolution::CLASSIFICATION_SCOPE => 1], $batch->summary['blocked_by']);

        // And the refusal describes nothing about the branch it refused.
        $encoded = (string) json_encode($batch->summary, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('شركة الفرات', $encoded);
    }

    public function test_an_account_already_in_another_branch_cannot_be_moved(): void
    {
        // The row names nothing but an account number, so hierarchy resolution
        // would otherwise preserve what the account has — including a branch
        // this operator has no authority over.
        $this->existingAccount('900', $this->foreign);
        $operator = $this->operator([$this->first, $this->second]);

        $batch = $this->preview($operator, [['900', '', '', '']]);

        $this->assertSame(0, $batch->summary['valid'], 'a foreign account was writable');
        $this->assertSame([HierarchyResolution::CLASSIFICATION_SCOPE => 1], $batch->summary['blocked_by']);
    }

    public function test_a_multi_classification_operator_must_name_the_branch(): void
    {
        // With two branches there is no single one to fill a blank cell with,
        // and guessing would file the row against whichever came back first.
        $batch = $this->preview($this->operator([$this->first, $this->second]), [['700', '', '', '']]);

        $this->assertSame(0, $batch->summary['valid']);
        $this->assertSame([HierarchyResolution::CLASSIFICATION_SCOPE => 1], $batch->summary['blocked_by']);
    }

    // ---- what the assignment does NOT grant ----------------------------------

    public function test_global_account_visibility_does_not_widen_the_import(): void
    {
        // The operator fixture is an employee, which holds
        // `starlink-accounts.view.all`: they can SEE the whole table on the
        // page. The confinement is about writing, and it holds anyway — this is
        // the case where reading "they see everything" as "so they may import
        // everything" would hand two branches' worth of authority to an
        // operator assigned one.
        $scope = $this->scopeFor($this->operator([$this->first, $this->second]));

        $this->assertTrue($scope->seesAllAccounts, 'the fixture no longer exercises the interesting case');
        $this->assertSame([$this->first->id, $this->second->id], $scope->allowedClassificationIds);
    }

    public function test_the_operator_arm_grants_no_hierarchy_or_notes_authority(): void
    {
        $scope = $this->scopeFor($this->operator([$this->first, $this->second]));

        $this->assertFalse($scope->canCreateClassifications);
        $this->assertFalse($scope->canCreateEntities);
        $this->assertFalse($scope->canCreatePlaces);
        // `canWriteNotes` is deliberately NOT asserted false here: it mirrors
        // the actor's own `accounts.notes.update`, which this fixture holds as
        // an employee. The property under test is that the operator arm adds
        // nothing to it — the hierarchy flags above are the ones it could have
        // widened, and did not.
    }

    public function test_an_explicit_import_key_still_means_what_it_always_meant(): void
    {
        // An operator who ALSO holds the explicit global key keeps the scope
        // that key was granted for. The operator arm adds authority to somebody
        // who has none; it is not a demotion applied to somebody who does.
        $user = $this->operator([$this->first]);
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user,
            PlatformPermissionService::ACCOUNTS_IMPORT,
            new GrantExplicitPermissionCommand,
        );

        $scope = $this->scopeFor($user->fresh());

        $this->assertNull($scope->fixedClassificationId);
        $this->assertNull($scope->allowedClassificationIds);
    }

    // ---- fixtures ------------------------------------------------------------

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

    /** @param list<Classification> $classifications */
    private function operator(array $classifications): User
    {
        static $sequence = 8000;
        $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $operator = IntakeOperator::create([
            'user_id' => $user->id,
            'telegram_id' => (string) $sequence++,
        ]);
        $operator->assignedClassifications()->sync(array_map(
            static fn (Classification $c): int => (int) $c->id,
            $classifications,
        ));

        return $user->fresh();
    }

    private function scopeFor(User $user): SmartImportScope
    {
        return SmartImportScope::for(
            $user,
            app(PlatformPermissionService::class),
            app(UserAssignmentService::class),
        );
    }

    /** @param list<list<string>> $rows */
    private function preview(User $actor, array $rows): AccountImportBatch
    {
        $body = "رقم الحساب,التصنيف,الجهة,مكان التوزيع\n".implode("\n", array_map(
            static fn (array $row): string => implode(',', $row),
            $rows,
        ))."\n";

        $path = (string) tempnam(sys_get_temp_dir(), 'si-op-');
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
