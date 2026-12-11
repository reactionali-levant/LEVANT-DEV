<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Enums\AvailabilityStatus;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\ServiceStatusTransitionService;
use App\Modules\Accounts\Services\UnifiedAccountService;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Platform\Auth\Models\PlatformUserPermission;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\Feature\Concerns\WithdrawsGlobalAccountVisibility;
use Tests\TestCase;

/**
 * Manual account management: per-field permissions, mandatory hierarchy, and
 * server-side rejection of hierarchy pairs the UI would never offer.
 */
final class UnifiedAccountManagementTest extends TestCase
{
    use RefreshDatabase;
    use ResolvesClassificationForParty;
    use WithdrawsGlobalAccountVisibility;

    private Classification $classification;

    private Entity $entity;

    private DistributionPlace $place;

    private Classification $otherClassification;

    private Entity $otherEntity;

    private DistributionPlace $otherPlace;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classification = Classification::create(['name' => 'تصنيف أ']);
        $this->entity = $this->entity($this->classification, 'جهة أ١');
        $this->place = $this->place($this->entity, 'مكان أ١أ');

        $this->otherClassification = Classification::create(['name' => 'تصنيف ب']);
        $this->otherEntity = $this->entity($this->otherClassification, 'جهة ب١');
        $this->otherPlace = $this->place($this->otherEntity, 'مكان ب١أ');
    }

    public function test_employee_creates_account_with_complete_hierarchy(): void
    {
        $user = $this->employeeWithGlobalScope();

        $account = $this->service()->create($user, [
            'account_number' => 'M700',
            'device_type' => 'mini',
            'account_name' => 'حساب تجريبي',
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
        ]);

        $this->assertSame('M700', $account->account_number);
        $this->assertSame('manual', $account->origin);
        $this->assertSame($this->place->id, $account->distribution_place_id);
        $this->assertSame(AvailabilityStatus::Available, $account->availability_status);
        $this->assertDatabaseHas('audit_events', ['action' => 'account.created', 'result' => 'success']);
    }

    /**
     * Was "requires the complete hierarchy": a create without a Place was
     * refused `hierarchy_incomplete`. Since the owner's 2026-11 ruling an
     * account may belong to its Entity as a whole, so the boundary moved one
     * level up — the Classification and the Entity are still required, the
     * Place is not. Who may leave it empty is a scope question, covered in
     * OptionalDistributionPlaceTest.
     */
    public function test_manual_create_requires_classification_and_entity_but_not_a_place(): void
    {
        $user = $this->employeeWithGlobalScope();

        $account = $this->service()->create($user, [
            'account_number' => '701',
            'device_type' => 'standard',
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
        ]);
        $this->assertNull($account->distribution_place_id);
        $this->assertSame($this->entity->id, (int) $account->entity_id);

        $this->expectExceptionMessage('hierarchy_incomplete');
        $this->service()->create($user, [
            'account_number' => '702',
            'device_type' => 'standard',
            'classification_id' => $this->classification->id,
        ]);
    }

    public function test_entity_outside_the_selected_classification_is_rejected(): void
    {
        $user = $this->employeeWithGlobalScope();

        $this->expectExceptionMessage('entity_outside_classification');
        $this->service()->create($user, [
            'account_number' => '702',
            'device_type' => 'standard',
            'classification_id' => $this->classification->id,
            'entity_id' => $this->otherEntity->id,
            'distribution_place_id' => $this->otherPlace->id,
        ]);
    }

    public function test_place_outside_the_selected_entity_is_rejected(): void
    {
        $user = $this->employeeWithGlobalScope();

        $this->expectExceptionMessage('place_outside_entity');
        $this->service()->create($user, [
            'account_number' => '703',
            'device_type' => 'standard',
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->otherPlace->id,
        ]);
    }

    public function test_assignment_outside_the_users_scope_is_rejected(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $this->grantScope($user, 'entity_id', $this->entity->id);

        $this->expectExceptionMessage('hierarchy_outside_scope');
        $this->service()->create($user, [
            'account_number' => '704',
            'device_type' => 'standard',
            'classification_id' => $this->otherClassification->id,
            'entity_id' => $this->otherEntity->id,
            'distribution_place_id' => $this->otherPlace->id,
        ]);
    }

    public function test_billing_is_read_only_for_normal_account_management(): void
    {
        $billing = User::factory()->create(['role' => User::ROLE_BILLING]);

        $this->expectExceptionMessage('permission_denied');
        $this->service()->create($billing, [
            'account_number' => '705',
            'device_type' => 'standard',
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
        ]);
    }

    public function test_billing_holds_no_account_permission_by_default(): void
    {
        // Billing was seeded with starlink-accounts.view and
        // starlink-accounts.sensitive-fields.view. Both are revoked, and the
        // permission service refuses the whole account domain to the role.
        $billing = User::factory()->create(['role' => User::ROLE_BILLING]);
        $permissions = app(PlatformPermissionService::class);

        $this->assertFalse($permissions->allows($billing, PlatformPermissionService::ACCOUNTS_SENSITIVE_VIEW));
        $this->assertFalse($permissions->allows($billing, PlatformPermissionService::ACCOUNTS_VIEW));
    }

    public function test_employee_cannot_edit_an_account_outside_their_scope(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $this->grantScope($user, 'entity_id', $this->entity->id);
        $outside = $this->accountAt($this->otherPlace, '800');

        $this->expectExceptionMessage('account_outside_scope');
        $this->service()->setNotes($user, $outside, 'محاولة غير مسموحة');
    }

    public function test_quick_changes_are_audited_with_before_and_after(): void
    {
        $user = $this->employeeWithGlobalScope();
        $account = $this->accountAt($this->place, '801');

        // A colour stored before 2026-11-14, when the row-colour quick change
        // (and its `account.row_color_changed` audit) was retired with the
        // other ways to set one by hand. The quick changes leave it alone.
        $account->forceFill(['row_color' => '#123456'])->save();

        $this->service()->setAvailability($user, $account, AvailabilityStatus::Unavailable);
        $this->service()->setNotes($user, $account, 'ملاحظة');

        $account = $account->fresh();
        $this->assertSame(AvailabilityStatus::Unavailable, $account->availability_status);
        $this->assertSame('#123456', $account->row_color);
        $this->assertSame('ملاحظة', $account->notes);
        $this->assertDatabaseHas('audit_events', ['action' => 'account.availability_changed']);
        $this->assertDatabaseHas('audit_events', ['action' => 'account.notes_changed']);
    }

    /**
     * Replaces `test_row_color_must_be_a_six_digit_hex`, which held the
     * service's colour validation. The service no longer writes a colour at
     * all (owner, 2026-11-14), so there is nothing left to validate.
     */
    public function test_the_service_has_no_row_colour_writer(): void
    {
        $this->assertFalse(method_exists(UnifiedAccountService::class, 'setRowColor'));
    }

    /**
     * Replaces `test_operational_service_status_accepts_the_broader_levant_domain`.
     *
     * That test asserted the old boundary: `service_status` was free text and
     * `عطل كهرباء` was as valid as anything else. It is not any more. Since
     * `محجوز` came to mean "this device is in the activation inventory", the
     * column decides whether a customer can be given a device, and a value
     * nobody approved cannot be allowed to sit in a field that decides that.
     *
     * What has *not* changed is the half of the old test that mattered: a broad
     * operational value still never reaches the machine column. That assertion
     * survives below against `محظور`, which is approved and is not one of the
     * two values `booted()` mirrors.
     */
    public function test_an_approved_operational_status_is_stored_without_touching_the_machine_column(): void
    {
        $user = $this->employeeWithGlobalScope();
        $account = $this->accountAt($this->place, '803');

        $this->service()->setServiceStatus($user, $account, ServiceStatus::Blocked->value);

        $account = $account->fresh();
        $this->assertSame(ServiceStatus::Blocked->value, $account->service_status);
        $this->assertNotSame(ServiceStatus::Blocked->value, $account->inventory_service_status);
    }

    public function test_a_value_outside_the_approved_seven_is_refused(): void
    {
        $user = $this->employeeWithGlobalScope();
        $account = $this->accountAt($this->place, '805');

        $this->expectExceptionMessage(ServiceStatusTransitionService::ERR_NOT_APPROVED);
        $this->service()->setServiceStatus($user, $account, 'عطل كهرباء');
    }

    public function test_every_canonical_status_is_accepted(): void
    {
        // Restated from the pre-V2 era: `محجوز` and `غير فعال` retired
        // to legacy data, no queue transition sits behind any status any
        // more, so the vocabulary simply chains — the fresh account carries no
        // serial and no history, which is what lets `جاهز للتفعيل` pass its
        // pool rules here.
        //
        // This loop GROWS with the enum, which is why it cannot stand alone:
        // deleting a case shortens it and leaves it green. Each case that
        // carries its own business rule is named in its own test as well.
        $user = $this->employeeWithGlobalScope();
        $account = $this->accountAt($this->place, '806');
        $account->forceFill(['device_type' => 'standard'])->save();

        foreach (ServiceStatus::cases() as $index => $status) {
            $this->service()->setServiceStatus($user, $account, $status->value);
            $this->assertSame($status->value, $account->fresh()->service_status, "case {$index}");
        }
    }

    /**
     * `محجوز للنقل` on the surface the owner's report actually came from.
     *
     * `UnifiedAccountService` hands EVERY requested status to `applyLocked()`,
     * not only a pool-crossing one, so the account form is the single path
     * where the word was refused on every edit: an employee typing it got
     * `service_status_not_approved` and no way to proceed. Smart Import was
     * never the blocker — `AccountRowDiff` falls back to the raw cell text, so
     * a CSV carrying the word wrote it through as legacy data.
     *
     * Named here rather than left to `test_every_canonical_status_is_accepted`,
     * which iterates `ServiceStatus::cases()`: deleting the case makes that
     * loop shorter and still green. This one fails.
     */
    /**
     * The account price is declared financial, and that had been missed.
     *
     * `CATEGORY_*` is where this model states which workflow owns which column,
     * and the rule it exists for is "a workflow may only write the categories it
     * owns". `financial_value_amount` was in NO category — so the price, the one
     * account field that decides what a classification is billed, was outside
     * the only statement of ownership the model makes.
     *
     * The constants are documentation rather than a runtime guard, which is
     * exactly why the omission survived: nothing failed. Asserted here so the
     * next person to reshuffle them has to do it on purpose.
     *
     * The two spellings are deliberate and not a mistake: categories list
     * DATABASE columns, `SENSITIVE_FIELDS` lists the SPA's table-column key,
     * because that is the key the sensitive-field gate is written against.
     */
    public function test_the_account_price_is_declared_financial_and_sensitive(): void
    {
        $this->assertContains('financial_value_amount', StarlinkAccount::CATEGORY_FINANCIAL);
        $this->assertContains('financial_value', StarlinkAccount::SENSITIVE_FIELDS);

        $this->assertNotContains(
            'financial_value_currency',
            StarlinkAccount::CATEGORY_FINANCIAL,
            'the dropped currency column came back into a category',
        );
    }

    public function test_a_transfer_hold_is_accepted_on_the_account_form(): void
    {
        $user = $this->employeeWithGlobalScope();
        $account = $this->accountAt($this->place, '808');

        $this->service()->setServiceStatus($user, $account, 'محجوز للنقل');

        $this->assertSame('محجوز للنقل', $account->fresh()->service_status);
    }

    public function test_a_stored_legacy_value_may_be_resent_unchanged(): void
    {
        // The account form sends the whole record back. An operator editing a
        // note on a row whose status predates the vocabulary must not be
        // blocked by a value they never touched — and the value is left exactly
        // as it was found, including its spelling.
        $user = $this->employeeWithGlobalScope();
        $account = $this->accountAt($this->place, '807');
        $account->forceFill(['service_status' => 'عطل كهرباء'])->save();

        $this->service()->setServiceStatus($user, $account, 'عطل كهرباء');

        $this->assertSame('عطل كهرباء', $account->fresh()->service_status);
    }

    public function test_location_change_clears_pending_values_and_is_audited(): void
    {
        $user = $this->adminUser();
        $account = StarlinkAccount::createWithNumber(['account_number' => '804']);
        $account->forceFill([
            'pending_classification_name' => 'شركة الشام',
            'pending_classification_hash' => hash('sha256', 'شركة الشام'),
        ])->save();

        $this->service()->changeLocation(
            $user, $account,
            $this->classification->id, $this->entity->id, $this->place->id,
        );

        $account = $account->fresh();
        $this->assertSame($this->classification->id, $account->classification_id);
        $this->assertNull($account->pending_classification_hash);
        $this->assertNull($account->pending_classification_name);
        $this->assertDatabaseHas('audit_events', ['action' => 'account.location_changed']);
    }

    public function test_delete_removes_an_account_with_no_activation_history(): void
    {
        $user = $this->employeeWithGlobalScope();
        $this->grantExplicit($user, PlatformPermissionService::ACCOUNTS_DELETE);
        $account = $this->accountAt($this->place, '805');

        $this->service()->delete($user->fresh(), $account);

        $this->assertDatabaseMissing('starlink_accounts', ['account_number' => '805']);
        $this->assertDatabaseHas('audit_events', ['action' => 'account.deleted']);
    }

    public function test_delete_archives_instead_of_destroying_activation_history(): void
    {
        $user = $this->employeeWithGlobalScope();
        $this->grantExplicit($user, PlatformPermissionService::ACCOUNTS_DELETE);
        $account = $this->accountAt($this->place, '806');
        $this->attachActivationHistory($account);

        $this->service()->delete($user->fresh(), $account);

        $this->assertDatabaseHas('starlink_accounts', ['account_number' => '806']);
        $this->assertFalse($account->fresh()->is_active);
        $this->assertDatabaseHas('audit_events', ['action' => 'account.archived']);
    }

    public function test_delete_requires_the_explicit_permission(): void
    {
        $user = $this->employeeWithGlobalScope();
        $account = $this->accountAt($this->place, '807');

        $this->expectExceptionMessage('permission_denied');
        $this->service()->delete($user, $account);
    }

    private function service(): UnifiedAccountService
    {
        return app(UnifiedAccountService::class);
    }

    /** Employee scoped to classification A, which owns $this->place. */
    private function employeeWithGlobalScope(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $this->grantScope($user, 'classification_id', $this->classification->id);

        return $user->fresh();
    }

    /** Admin — holds starlink-accounts.view.all by role, so unassigned rows are visible. */
    private function adminUser(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true])->fresh();
    }

    private function entity(Classification $classification, string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();

        return $entity;
    }

    private function place(Entity $entity, string $name): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name])->save();

        return $place;
    }

    private function accountAt(DistributionPlace $place, string $number): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'classification_id' => $place->entity->classification_id,
            'entity_id' => $place->entity_id,
            'distribution_place_id' => $place->id,
        ])->save();

        return $account;
    }

    private function attachActivationHistory(StarlinkAccount $account): void
    {
        $party = IntakeParty::create(['name' => 'جهة استقبال']);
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
            'status' => ActivationStatus::Failed,
        ]);
    }

    private function grantScope(User $user, string $column, int $id): void
    {
        $this->withdrawGlobalAccountVisibility($user);

        $grant = new UserScopeGrant;
        $grant->forceFill(['user_id' => $user->id, $column => $id, 'granted_at' => now()])->save();
    }

    private function grantExplicit(User $user, string $permission): void
    {
        $permissionId = DB::table('platform_permissions')->where('key', $permission)->value('id');
        $grant = new PlatformUserPermission;
        $grant->forceFill([
            'user_id' => $user->id,
            'permission_id' => $permissionId,
            'granted_at' => now(),
        ])->save();
    }
}
