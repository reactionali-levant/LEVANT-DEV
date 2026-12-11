<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\EntityDistributionPlaceAssignment;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\WithdrawsGlobalAccountVisibility;
use Tests\TestCase;

/**
 * PATCH /api/accounts/starlink-accounts/{id} — the Accounts table's Edit action.
 *
 * The rule this file exists to hold: an account's EXISTING hierarchy, however
 * incomplete history left it, must never freeze an edit to an unrelated field.
 * Historical rows carry null classifications, classification-only rows, and
 * status words that predate the vocabulary; an operator changing a serial or
 * a status is not thereby volunteering to repair any of that.
 *
 * The other half is the one that must not be traded away for it: a hierarchy a
 * request ACTUALLY submits is still validated as a coherent unit, and a
 * structurally impossible combination cannot be newly authored here.
 */
final class AccountEditWorkflowTest extends TestCase
{
    use RefreshDatabase;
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

    // -- A: an incomplete existing hierarchy must not freeze unrelated edits ---

    public function test_an_account_with_no_hierarchy_at_all_can_still_have_a_field_edited(): void
    {
        $account = $this->account('900');
        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'account_name' => 'اسم جديد',
        ])->assertOk()->assertJsonPath('account.account_name', 'اسم جديد');

        $account->refresh();
        $this->assertNull($account->classification_id);
        $this->assertNull($account->entity_id);
        $this->assertNull($account->distribution_place_id);
    }

    public function test_an_account_with_only_a_classification_can_still_have_a_field_edited(): void
    {
        $account = $this->account('901');
        $account->forceFill(['classification_id' => $this->classification->id])->save();

        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'account_name' => 'اسم جديد',
        ])->assertOk();

        $account->refresh();
        $this->assertSame('اسم جديد', $account->account_name);
        $this->assertSame($this->classification->id, $account->classification_id);
        $this->assertNull($account->entity_id);
        $this->assertNull($account->distribution_place_id);
    }

    /**
     * The reported defect, in the shape the browser produced it.
     *
     * The edit drawer hydrated the account's hierarchy into three selects and
     * posted whatever they held on every save. On a classification-only row
     * that is a PARTIAL trio, which the endpoint read as a move and refused —
     * so changing a serial meant repairing master data first.
     */
    public function test_a_partial_hierarchy_echoed_back_unchanged_does_not_block_the_edit(): void
    {
        $account = $this->account('902');
        $account->forceFill(['classification_id' => $this->classification->id])->save();

        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'serial_number' => '4PBA00000001',
            'classification_id' => $this->classification->id,
            'entity_id' => null,
            'distribution_place_id' => null,
        ])->assertOk();

        $account->refresh();
        $this->assertSame('4PBA00000001', $account->serial_number);
        $this->assertSame($this->classification->id, $account->classification_id);
        $this->assertNull($account->entity_id);
    }

    public function test_a_service_status_change_succeeds_on_an_account_with_no_hierarchy(): void
    {
        $account = $this->account('903');
        $account->forceFill(['service_status' => 'إيقاف مؤقت'])->save();

        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'service_status' => 'فعال',
        ])->assertOk()->assertJsonPath('account.service_status', 'فعال');

        $this->assertSame('فعال', $account->refresh()->service_status);
    }

    /**
     * A legacy status word the row already carries is not a change, and must not
     * be re-validated as one when the operator edits something else.
     */
    public function test_a_legacy_status_resent_unchanged_does_not_block_an_unrelated_edit(): void
    {
        $account = $this->account('904');
        $account->forceFill(['service_status' => 'حالة قديمة'])->save();

        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'service_status' => 'حالة قديمة',
            'account_name' => 'اسم',
        ])->assertOk();

        $account->refresh();
        $this->assertSame('اسم', $account->account_name);
        $this->assertSame('حالة قديمة', $account->service_status);
    }

    /**
     * `جاهز للتفعيل` on a serial-bearing row is inventory that lies, and the
     * transition service refuses to write it. A row that ALREADY sits in that
     * state is history, not a new claim — echoing it back while editing an
     * ownership field must not be read as claiming the pool again.
     */
    public function test_an_inconsistent_stored_status_resent_unchanged_does_not_block_an_unrelated_edit(): void
    {
        $account = $this->account('905');
        $account->forceFill([
            'service_status' => 'جاهز للتفعيل',
            'serial_number' => '4PBA00000905',
        ])->saveQuietly();

        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'service_status' => 'جاهز للتفعيل',
            'ownership_type' => 'ملكية',
        ])->assertOk();

        $this->assertSame('ملكية', $account->refresh()->ownership_type);
    }

    // -- B: absent is not null; unchanged is not a write ----------------------

    public function test_omitted_hierarchy_keys_are_not_read_as_a_clear(): void
    {
        $account = $this->accountAt($this->place, '910');
        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'account_name' => 'اسم',
        ])->assertOk();

        $account->refresh();
        $this->assertSame($this->classification->id, $account->classification_id);
        $this->assertSame($this->entity->id, $account->entity_id);
        $this->assertSame($this->place->id, $account->distribution_place_id);
    }

    /**
     * A hierarchy echoed back unchanged is not a move.
     *
     * `changeLocation()` is a domain act: it demands its own permission, writes
     * `account.location_changed`, and clears the `pending_*` names an import
     * left for a human to map. Running it because a form posts everything would
     * repair — silently — records nobody chose to repair.
     */
    public function test_an_unchanged_hierarchy_is_not_a_location_change(): void
    {
        $account = $this->accountAt($this->place, '911');
        $account->forceFill(['pending_entity_name' => 'اسم غير محلول'])->save();

        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'account_name' => 'اسم',
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
        ])->assertOk();

        $this->assertSame('اسم غير محلول', $account->refresh()->pending_entity_name);
        $this->assertDatabaseMissing('audit_events', ['action' => 'account.location_changed']);
    }

    public function test_an_unrelated_edit_needs_no_location_permission(): void
    {
        $account = $this->accountAt($this->place, '912');
        $this->loginAs(User::ROLE_ADMIN);
        $this->revokeFromRole(User::ROLE_ADMIN, PlatformPermissionService::ACCOUNTS_UPDATE_LOCATION);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'account_name' => 'اسم',
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
        ])->assertOk();

        $this->assertSame('اسم', $account->refresh()->account_name);
    }

    // -- C: a submitted hierarchy is still validated as a unit ----------------

    public function test_an_entity_without_a_classification_is_refused(): void
    {
        $account = $this->account('920');
        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'classification_id' => null,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => null,
        ])->assertStatus(422)->assertJsonPath('code', 'hierarchy_incomplete');

        $this->assertNull($account->refresh()->entity_id);
    }

    public function test_a_place_without_an_entity_is_refused(): void
    {
        $account = $this->account('921');
        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'classification_id' => $this->classification->id,
            'entity_id' => null,
            'distribution_place_id' => $this->place->id,
        ])->assertStatus(422)->assertJsonPath('code', 'hierarchy_incomplete');

        $this->assertNull($account->refresh()->distribution_place_id);
    }

    /**
     * Absent is not null. A request that names one level and stays silent about
     * the other two has not said what it wants the row to become, so it is
     * refused rather than completed with nulls the caller never sent.
     */
    public function test_a_hierarchy_naming_only_some_of_its_levels_is_refused(): void
    {
        $account = $this->accountAt($this->place, '922');
        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'classification_id' => $this->otherClassification->id,
        ])->assertStatus(422)->assertJsonPath('code', 'hierarchy_incomplete');

        $this->assertSame($this->classification->id, $account->refresh()->classification_id);
    }

    public function test_an_entity_outside_the_submitted_classification_is_refused(): void
    {
        $account = $this->accountAt($this->place, '923');
        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'classification_id' => $this->classification->id,
            'entity_id' => $this->otherEntity->id,
            'distribution_place_id' => $this->otherPlace->id,
        ])->assertStatus(422)->assertJsonPath('code', 'entity_outside_classification');

        $this->assertSame($this->entity->id, $account->refresh()->entity_id);
    }

    /**
     * A stale descendant cannot survive a parent change: the entity moves with
     * the classification or the whole submission is refused.
     */
    public function test_changing_the_classification_cannot_leave_a_stale_entity(): void
    {
        $account = $this->accountAt($this->place, '924');
        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'classification_id' => $this->otherClassification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
        ])->assertStatus(422)->assertJsonPath('code', 'entity_outside_classification');

        $this->assertSame($this->classification->id, $account->refresh()->classification_id);
    }

    public function test_changing_the_entity_cannot_leave_a_stale_place(): void
    {
        $second = $this->entity($this->classification, 'جهة أ٢');
        $this->place($second, 'مكان أ٢أ');

        $account = $this->accountAt($this->place, '925');
        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'classification_id' => $this->classification->id,
            'entity_id' => $second->id,
            'distribution_place_id' => $this->place->id,
        ])->assertStatus(422)->assertJsonPath('code', 'place_outside_entity');

        $this->assertSame($this->entity->id, $account->refresh()->entity_id);
    }

    /**
     * `entity_distribution_place_assignments` is the authority, not
     * `distribution_places.entity_id`.
     *
     * A place shared with a second entity has one origin column and two
     * assignment rows; reading the column would refuse a destination the admin
     * screen offers. The control below asserts the rule still bites when no
     * active assignment exists.
     */
    public function test_a_shared_place_is_accepted_through_the_assignment_table(): void
    {
        $second = $this->entity($this->classification, 'جهة أ٣');
        EntityDistributionPlaceAssignment::query()->create([
            'entity_id' => $second->id,
            'distribution_place_id' => $this->place->id,
            'is_active' => true,
        ]);

        $account = $this->accountAt($this->place, '926');
        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'classification_id' => $this->classification->id,
            'entity_id' => $second->id,
            'distribution_place_id' => $this->place->id,
        ])->assertOk();

        $this->assertSame($second->id, $account->refresh()->entity_id);
    }

    public function test_a_retired_assignment_no_longer_admits_the_place(): void
    {
        $second = $this->entity($this->classification, 'جهة أ٤');
        EntityDistributionPlaceAssignment::query()->create([
            'entity_id' => $second->id,
            'distribution_place_id' => $this->place->id,
            'is_active' => false,
        ]);

        $account = $this->accountAt($this->place, '927');
        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'classification_id' => $this->classification->id,
            'entity_id' => $second->id,
            'distribution_place_id' => $this->place->id,
        ])->assertStatus(422)->assertJsonPath('code', 'place_outside_entity');
    }

    public function test_a_complete_hierarchy_change_succeeds(): void
    {
        $account = $this->account('928');
        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
        ])->assertOk();

        $account->refresh();
        $this->assertSame($this->place->id, $account->distribution_place_id);
        $this->assertDatabaseHas('audit_events', ['action' => 'account.location_changed']);
    }

    /**
     * Clearing is said out loud — all three levels named as null — and is the
     * only shape that detaches a row. It is a different act from a move and
     * carries its own audit action.
     */
    public function test_a_deliberate_full_clear_detaches_the_account(): void
    {
        $account = $this->accountAt($this->place, '929');
        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'classification_id' => null,
            'entity_id' => null,
            'distribution_place_id' => null,
        ])->assertOk();

        $account->refresh();
        $this->assertNull($account->classification_id);
        $this->assertNull($account->entity_id);
        $this->assertNull($account->distribution_place_id);
        $this->assertDatabaseHas('audit_events', ['action' => 'account.location_cleared']);
    }

    public function test_a_real_hierarchy_change_still_requires_the_location_permission(): void
    {
        $account = $this->account('930');
        $this->loginAs(User::ROLE_ADMIN);
        $this->revokeFromRole(User::ROLE_ADMIN, PlatformPermissionService::ACCOUNTS_UPDATE_LOCATION);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
        ])->assertStatus(403)->assertJsonPath('code', 'permission_denied');

        $this->assertNull($account->refresh()->classification_id);
    }

    // -- D: identity, identifiers and blank cells -----------------------------

    public function test_a_secondary_identifier_held_by_another_account_is_refused_not_a_server_error(): void
    {
        $this->account('940')->forceFill(['kit_number' => 'KIT-1'])->save();
        $account = $this->account('941');

        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'kit_number' => 'KIT-1',
        ])->assertStatus(422)->assertJsonPath('code', 'account_identifier_conflict');

        $this->assertNull($account->refresh()->kit_number);
    }

    public function test_an_account_may_resend_its_own_identifier_unchanged(): void
    {
        $account = $this->account('942');
        $account->forceFill(['serial_number' => '4PBA00000942', 'kit_number' => 'KIT-2'])->save();

        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'serial_number' => '4PBA00000942',
            'kit_number' => 'KIT-2',
            'account_name' => 'اسم',
        ])->assertOk();

        $this->assertSame('اسم', $account->refresh()->account_name);
    }

    public function test_a_serial_held_by_another_account_is_refused(): void
    {
        $this->account('943')->forceFill(['serial_number' => '4PBA00000943'])->save();
        $account = $this->account('944');

        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'serial_number' => '4pba00000943',
        ])->assertStatus(422)->assertJsonPath('code', 'account_identifier_conflict');
    }

    /**
     * An emptied box clears the column. `''` is not a value the estate stores:
     * it sorts and filters as its own distinct entry, and on the identifier
     * columns two of them collide on a unique index where two NULLs do not.
     */
    public function test_an_emptied_free_text_field_stores_null_not_an_empty_string(): void
    {
        $account = $this->account('945');
        $account->forceFill(['account_name' => 'اسم', 'ownership_type' => 'ملكية'])->save();

        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'account_name' => '',
            'ownership_type' => '   ',
        ])->assertOk();

        $account->refresh();
        $this->assertNull($account->account_name);
        $this->assertNull($account->ownership_type);
    }

    public function test_the_account_number_and_device_type_cannot_be_edited(): void
    {
        $account = $this->account('946');
        $before = $account->device_type?->value;

        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'account_number' => '999999',
            'device_type' => 'mini',
        ])->assertOk();

        $account->refresh();
        $this->assertSame('946', $account->account_number);
        $this->assertSame($before, $account->device_type?->value);
    }

    /**
     * Columns another workflow owns cannot be forged into a generic edit. Each
     * of these has its own endpoint, its own permission, or no client writer at
     * all; the edit form is not a side door to any of them.
     */
    public function test_fields_owned_by_other_workflows_cannot_be_forged_into_the_edit(): void
    {
        $account = $this->accountAt($this->place, '947');
        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'notes' => 'ملاحظة مهربة',
            'row_color' => '#ff0000',
            'is_active' => false,
            'origin' => 'import',
            'availability_status' => 'unavailable',
            'activated_at' => '2020-01-01T00:00:00Z',
            'created_by_user_id' => 1,
            'financial_value_amount' => 999,
        ])->assertOk();

        $account->refresh();
        $this->assertNull($account->notes);
        $this->assertNull($account->row_color);
        $this->assertTrue((bool) $account->is_active);
        $this->assertNull($account->activated_at);
        $this->assertNull($account->financial_value_amount);
    }

    public function test_financial_fields_require_the_sensitive_permission(): void
    {
        $account = $this->accountAt($this->place, '948');
        $this->loginAs(User::ROLE_ADMIN);
        $this->revokeFromRole(User::ROLE_ADMIN, PlatformPermissionService::ACCOUNTS_SENSITIVE_VIEW);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'billing_account' => 'bg.7',
        ])->assertStatus(403)->assertJsonPath('code', 'permission_denied');

        $this->assertNull($account->refresh()->billing_account);
    }

    public function test_a_payment_due_date_round_trips_without_shifting(): void
    {
        $account = $this->account('949');
        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'payment_due_date' => '2026-03-01',
        ])->assertOk()->assertJsonPath('account.payment_due_date', '2026-03-01');
    }

    // -- E: authorization -----------------------------------------------------

    public function test_an_account_outside_the_actors_scope_is_not_editable(): void
    {
        $outside = $this->accountAt($this->otherPlace, '950');
        $user = $this->loginAs(User::ROLE_EMPLOYEE);
        $this->grantScope($user, 'classification_id', $this->classification->id);

        $this->patchJson("/api/accounts/starlink-accounts/{$outside->id}", [
            'account_name' => 'اسم',
        ])->assertStatus(404)->assertJsonPath('code', 'account_not_found');

        $this->assertNull($outside->refresh()->account_name);
    }

    public function test_a_hierarchy_outside_the_actors_scope_is_refused(): void
    {
        $account = $this->accountAt($this->place, '951');
        $user = $this->loginAs(User::ROLE_EMPLOYEE);
        $this->grantScope($user, 'classification_id', $this->classification->id);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'classification_id' => $this->otherClassification->id,
            'entity_id' => $this->otherEntity->id,
            'distribution_place_id' => $this->otherPlace->id,
        ])->assertStatus(403)->assertJsonPath('code', 'hierarchy_outside_scope');

        $this->assertSame($this->classification->id, $account->refresh()->classification_id);
    }

    public function test_editing_requires_authentication(): void
    {
        $account = $this->account('952');

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", ['account_name' => 'اسم'])
            ->assertUnauthorized();
    }

    // -- Helpers --------------------------------------------------------------

    private function loginAs(string $role): User
    {
        $user = User::factory()->create([
            'role' => $role,
            'is_admin' => $role === User::ROLE_ADMIN,
            'password' => 'CorrectHorse99',
        ]);

        $svc = app(TwoFactorService::class);
        $payload = $svc->beginSetup($user);
        $svc->confirmSetup($user, $this->totpCodeFor($payload['secret']));

        $user = $user->fresh();
        $this->actingAs($user);
        $this->withSession(['2fa_verified_at' => time()]);
        $this->withHeaders(['Referer' => 'http://localhost/']);

        return $user;
    }

    private function revokeFromRole(string $role, string $permission): void
    {
        $id = DB::table('platform_permissions')->where('key', $permission)->value('id');
        DB::table('platform_role_permissions')->where('role', $role)->where('permission_id', $id)->delete();
    }

    private function totpCodeFor(string $secret): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $b32 = strtoupper((string) preg_replace('/[^A-Z2-7]/i', '', $secret));
        $out = '';
        $buf = 0;
        $bits = 0;
        for ($i = 0, $n = strlen($b32); $i < $n; $i++) {
            $buf = ($buf << 5) | (int) strpos($alphabet, $b32[$i]);
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($buf >> $bits) & 0xFF);
            }
        }
        $counter = (int) floor(time() / 30);
        $binary = pack('N*', 0).pack('N*', $counter);
        $hash = hash_hmac('sha1', $binary, $out, true);
        $offset = ord($hash[19]) & 0xF;
        $code = ((ord($hash[$offset]) & 0x7F) << 24
            | (ord($hash[$offset + 1]) & 0xFF) << 16
            | (ord($hash[$offset + 2]) & 0xFF) << 8
            | (ord($hash[$offset + 3]) & 0xFF)) % 1_000_000;

        return str_pad((string) $code, 6, '0', STR_PAD_LEFT);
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

    private function account(string $number): StarlinkAccount
    {
        return StarlinkAccount::createWithNumber(['account_number' => $number]);
    }

    private function accountAt(DistributionPlace $place, string $number): StarlinkAccount
    {
        $account = $this->account($number);
        $account->forceFill([
            'classification_id' => $place->entity->classification_id,
            'entity_id' => $place->entity_id,
            'distribution_place_id' => $place->id,
        ])->save();

        return $account;
    }

    private function grantScope(User $user, string $column, int $id): void
    {
        $this->withdrawGlobalAccountVisibility($user);

        $grant = new UserScopeGrant;
        $grant->forceFill(['user_id' => $user->id, $column => $id, 'granted_at' => now()])->save();
    }
}
