<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\ClassificationIntakeConfigService;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Services\Identity\IntakeIdentityManagementAuthorizer as Authorizer;
use App\Modules\StarlinkIntake\Services\OperatorClassificationAssignmentService;
use App\Platform\Auth\Models\PlatformRole;
use App\Platform\Auth\Services\PlatformPermissionService as P;
use App\Platform\Workspace\WorkspaceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Intake identity management, delegated by named permission.
 *
 * Each identity type is three authorities — its record, where it acts, its
 * Telegram chat — and a compound act needs every one it uses. Every test sends
 * what a tampered-with page could send and expects the server to decide on its
 * own; every refusal sits beside a control showing the same person succeeding
 * at what they DO hold, so a blanket refusal cannot pass for the rule working.
 *
 * The delegate is a custom role with no permissions of its own, so a person's
 * authority here is exactly the keys this file names for them. (`employee`
 * would not do: it carries the three Sender keys by role.)
 */
final class IntakeIdentityManagementPermissionsTest extends TestCase
{
    use InteractsWithFreshAdmin;
    use RefreshDatabase;

    private const OPERATORS = '/api/platform/admin/intake/operators';

    private const SUPERVISORS = '/api/platform/admin/intake/supervisor-identities';

    private const SENDERS = '/api/platform/intake/senders';

    private const CLASSIFICATIONS = '/api/accounts/master-data/admin/classifications';

    private const DELEGATE_ROLE = 'intake_delegate';

    private Classification $alpha;

    private Classification $beta;

    private Classification $gamma;

    private Entity $alphaOne;

    private Entity $alphaTwo;

    private Entity $betaOne;

    protected function setUp(): void
    {
        parent::setUp();

        $this->alpha = Classification::create(['name' => 'تصنيف ألف']);
        $this->beta = Classification::create(['name' => 'تصنيف باء']);
        $this->gamma = Classification::create(['name' => 'تصنيف جيم']);
        $this->alphaOne = $this->entity($this->alpha, 'جهة ألف ١');
        $this->alphaTwo = $this->entity($this->alpha, 'جهة ألف ٢');
        $this->betaOne = $this->entity($this->beta, 'جهة باء ١');

        $role = new PlatformRole;
        $role->forceFill([
            'key' => self::DELEGATE_ROLE, 'name' => 'مفوّض', 'is_system' => false, 'is_active' => true, 'lock_version' => 1,
        ])->save();
    }

    // ---- A: the administrator keeps everything -------------------------------------------

    public function test_a_the_administrator_holds_every_intake_management_key_by_role(): void
    {
        $admin = $this->freshAdmin();

        foreach ($this->managementKeys() as $key) {
            $this->assertTrue(app(P::class)->allows($admin, $key), "admin must hold {$key}");
        }
    }

    public function test_a_the_administrator_still_runs_every_operator_supervisor_and_sender_action(): void
    {
        // An Operator's row copies its user's linked chat (OperatorTelegramBinding).
        $operatorUser = User::factory()->create(['telegram_chat_id' => '880001']);
        $supervisorRecord = $this->linkedSupervisorRecord($this->alpha, 'sup-a@example.test');
        $sender = $this->linkedSender($this->alpha, $this->alphaOne, '700100');
        $this->freshAdmin();

        $this->getJson(self::OPERATORS)->assertOk()
            ->assertJsonPath('capabilities.can_create', true)
            // Nothing to rebind: the row follows its user (2026-10-17).
            ->assertJsonMissingPath('capabilities.can_rebind_telegram')
            ->assertJsonPath('capabilities.can_edit_classifications', true);
        $operatorId = $this->postJson(self::OPERATORS, ['user_id' => $operatorUser->id])
            ->assertStatus(201)->json('operator.id');
        $this->putJson(self::OPERATORS."/{$operatorId}/classifications", ['classification_ids' => [$this->alpha->id]])->assertOk();
        $this->patchJson(self::OPERATORS."/{$operatorId}", ['is_active' => false])->assertOk();

        $this->postJson(self::SUPERVISORS.'/invite', [
            'email' => 'new-sup@example.test', 'classification_id' => $this->beta->id, 'telegram_chat_id' => '880002',
        ])->assertStatus(201);
        $this->putJson(self::SUPERVISORS."/{$supervisorRecord->id}/classification", ['classification_id' => $this->beta->id])->assertOk();
        $this->postJson(self::SUPERVISORS."/{$supervisorRecord->id}/telegram", ['telegram_chat_id' => '880003'])->assertOk();

        $this->postJson(self::SENDERS."/{$sender->id}/entities", ['entity_id' => $this->alphaTwo->id])->assertOk();
        $this->postJson(self::SENDERS."/{$sender->id}/telegram", ['telegram_chat_id' => '880004'])->assertOk();
    }

    // ---- B: nobody else gets anything for free -------------------------------------------

    public function test_b_an_employee_without_the_keys_is_refused_and_nothing_is_written(): void
    {
        $operator = $this->operator('880010', [$this->alpha]);
        $record = $this->supervisorRecord($this->alpha, '880011');
        $candidate = User::factory()->create(['name' => 'مرشح']);
        $this->freshEmployee();

        $this->getJson(self::OPERATORS)->assertStatus(403)->assertJsonPath('code', 'permission_denied');
        $this->getJson(self::OPERATORS.'/eligible-users?search=مرشح')->assertStatus(403);
        $this->postJson(self::OPERATORS, ['user_id' => $candidate->id])->assertStatus(403);
        $this->patchJson(self::OPERATORS."/{$operator->id}", ['is_active' => false])->assertStatus(403);
        $this->putJson(self::OPERATORS."/{$operator->id}/classifications", ['classification_ids' => []])->assertStatus(403);
        $this->deleteJson(self::OPERATORS."/{$operator->id}")->assertStatus(403);
        $this->getJson(self::SUPERVISORS)->assertStatus(403);
        $this->postJson(self::SUPERVISORS.'/invite', ['email' => 'x@example.test', 'classification_id' => $this->alpha->id])->assertStatus(403);
        $this->putJson(self::SUPERVISORS."/{$record->id}/classification", ['classification_id' => $this->beta->id])->assertStatus(403);
        $this->postJson(self::SUPERVISORS."/{$record->id}/active", ['is_active' => false])->assertStatus(403);

        $this->assertSame(1, IntakeOperator::query()->count());
        $this->assertTrue((bool) $operator->fresh()->is_active);
        $this->assertSame([$this->alpha->id], $this->operatorClassificationIds($operator));
        $this->assertSame($this->alpha->id, (int) $record->fresh()->classification_id);
        $this->assertTrue((bool) $record->fresh()->is_active);
        $this->assertDatabaseCount('user_invites', 0);
    }

    public function test_b_no_role_other_than_admin_is_seeded_an_operator_or_supervisor_key(): void
    {
        $keys = [
            P::INTAKE_OPERATORS_MANAGE,
            P::INTAKE_OPERATOR_CLASSIFICATIONS_MANAGE,
            P::INTAKE_OPERATORS_TELEGRAM_MANAGE,
            P::INTAKE_SUPERVISORS_MANAGE,
            P::INTAKE_SUPERVISOR_CLASSIFICATIONS_MANAGE,
            P::INTAKE_SUPERVISORS_TELEGRAM_MANAGE,
        ];
        foreach ([User::ROLE_EMPLOYEE, User::ROLE_CLASSIFICATION_SUPERVISOR, User::ROLE_SENDER, User::ROLE_BILLING, User::ROLE_FINANCE] as $role) {
            $user = User::factory()->create(['role' => $role]);
            foreach ($keys as $key) {
                $this->assertFalse(app(P::class)->allows($user, $key), "{$role} must not hold {$key}");
            }
        }
    }

    // ---- C / D / E: an Operator's record and its Classifications are separate --------------

    public function test_c_operator_lifecycle_manages_the_record_and_not_its_classifications(): void
    {
        $operator = $this->operator('880020', [$this->alpha]);
        $this->delegate([P::INTAKE_OPERATORS_MANAGE]);

        $this->getJson(self::OPERATORS)->assertOk()
            ->assertJsonPath('capabilities.can_toggle_active', true)
            ->assertJsonPath('capabilities.can_delete', true)
            ->assertJsonPath('capabilities.can_edit_classifications', false)
            // Creating one puts the user's chat on duty, which this person may not do.
            ->assertJsonPath('capabilities.can_create', false)
            ->assertJsonMissingPath('capabilities.can_rebind_telegram')
            ->assertJsonPath('available_classifications', []);

        $this->patchJson(self::OPERATORS."/{$operator->id}", ['is_active' => false])->assertOk();
        $this->assertFalse((bool) $operator->fresh()->is_active);

        $this->putJson(self::OPERATORS."/{$operator->id}/classifications", ['classification_ids' => [$this->beta->id]])
            ->assertStatus(403)->assertJsonPath('code', 'permission_denied');
        $this->assertSame([$this->alpha->id], $this->operatorClassificationIds($operator));

        $this->deleteJson(self::OPERATORS."/{$operator->id}")->assertOk();
        $this->assertNull($operator->fresh());
    }

    public function test_d_operator_classifications_are_assigned_without_the_record_authority(): void
    {
        $operator = $this->operator('880021', [$this->alpha]);
        $this->delegate([P::INTAKE_OPERATOR_CLASSIFICATIONS_MANAGE]);

        $this->getJson(self::OPERATORS)->assertOk()
            ->assertJsonPath('capabilities.can_edit_classifications', true)
            ->assertJsonPath('capabilities.can_toggle_active', false)
            ->assertJsonPath('capabilities.can_delete', false)
            ->assertJsonPath('capabilities.can_create', false)
            ->assertJsonCount(3, 'available_classifications');

        $this->putJson(self::OPERATORS."/{$operator->id}/classifications", ['classification_ids' => [$this->beta->id]])->assertOk();
        $this->assertSame([$this->beta->id], $this->operatorClassificationIds($operator));

        $this->patchJson(self::OPERATORS."/{$operator->id}", ['is_active' => false])->assertStatus(403);
        $this->deleteJson(self::OPERATORS."/{$operator->id}")->assertStatus(403);
        $this->assertTrue((bool) $operator->fresh()->is_active);
    }

    public function test_e_an_operator_stays_multi_classification_under_a_delegate(): void
    {
        $operator = $this->operator('880022', []);
        $this->delegate([P::INTAKE_OPERATOR_CLASSIFICATIONS_MANAGE]);

        $this->putJson(self::OPERATORS."/{$operator->id}/classifications", [
            'classification_ids' => [$this->alpha->id, $this->beta->id, $this->gamma->id],
        ])->assertOk()->assertJsonCount(3, 'operator.classifications');

        $this->assertSame([$this->alpha->id, $this->beta->id, $this->gamma->id], $this->operatorClassificationIds($operator));
    }

    public function test_e_a_retired_classification_is_still_refused_to_a_delegate(): void
    {
        $operator = $this->operator('880023', [$this->alpha]);
        $this->gamma->forceFill(['is_active' => false])->save();
        $this->delegate([P::INTAKE_OPERATOR_CLASSIFICATIONS_MANAGE]);

        $this->putJson(self::OPERATORS."/{$operator->id}/classifications", ['classification_ids' => [$this->gamma->id]])
            ->assertStatus(404)->assertJsonPath('code', 'classification_not_found');
        $this->assertSame([$this->alpha->id], $this->operatorClassificationIds($operator));
    }

    /** I: a delegate who is an Operator does not widen their own request scope. */
    public function test_e_a_delegate_cannot_change_their_own_operator_classifications(): void
    {
        $delegate = $this->loginFresh('emp-operator@example.test', User::ROLE_EMPLOYEE, false);
        $this->override($delegate, P::INTAKE_OPERATOR_CLASSIFICATIONS_MANAGE, P::EFFECT_ALLOW);
        $own = $this->operator('880024', [$this->alpha], $delegate);
        $other = $this->operator('880025', [$this->alpha]);

        $this->putJson(self::OPERATORS."/{$own->id}/classifications", [
            'classification_ids' => [$this->alpha->id, $this->beta->id, $this->gamma->id],
        ])->assertStatus(422)->assertJsonPath('code', 'cannot_self');
        // Narrowing is refused too: the rule is "not your own set", not "not wider".
        $this->putJson(self::OPERATORS."/{$own->id}/classifications", ['classification_ids' => []])
            ->assertStatus(422)->assertJsonPath('code', 'cannot_self');

        $this->assertSame([$this->alpha->id], $this->operatorClassificationIds($own));
        $refusals = DB::table('audit_events')->where('action', 'intake.operator.classifications.change_refused')->get();
        $this->assertCount(2, $refusals);
        $this->assertSame('denied', $refusals->first()->result);
        $this->assertSame($delegate->id, (int) $refusals->first()->actor_user_id);
        $this->assertSame(0, DB::table('audit_events')->where('action', 'intake.operator.classifications.synced')->count());

        // The control: the same key still moves another Operator.
        $this->putJson(self::OPERATORS."/{$other->id}/classifications", ['classification_ids' => [$this->beta->id]])->assertOk();
        $this->assertSame([$this->beta->id], $this->operatorClassificationIds($other));
    }

    /** J: an administrator who is an Operator keeps editing their own set, as before. */
    public function test_e_an_administrator_still_changes_their_own_operator_classifications(): void
    {
        $admin = $this->freshAdmin('admin-operator@example.test');
        $own = $this->operator('880026', [$this->alpha], $admin);

        $this->putJson(self::OPERATORS."/{$own->id}/classifications", [
            'classification_ids' => [$this->alpha->id, $this->beta->id],
        ])->assertOk();

        $this->assertSame([$this->alpha->id, $this->beta->id], $this->operatorClassificationIds($own));
        $this->assertSame(0, DB::table('audit_events')->where('action', 'intake.operator.classifications.change_refused')->count());
    }

    /**
     * The exception is the administrator ROLE, not the legacy flag and not the
     * key: a non-admin holding every Intake key is still refused their own set.
     */
    public function test_e_the_self_guard_exception_is_the_administrator_role_alone(): void
    {
        $flagged = $this->loginFresh('flagged@example.test', User::ROLE_EMPLOYEE, true);
        foreach ($this->managementKeys() as $key) {
            $this->override($flagged, $key, P::EFFECT_ALLOW);
        }
        $own = $this->operator('880027', [$this->alpha], $flagged);

        $this->putJson(self::OPERATORS."/{$own->id}/classifications", ['classification_ids' => [$this->beta->id]])
            ->assertStatus(422)->assertJsonPath('code', 'cannot_self');
        $this->assertSame([$this->alpha->id], $this->operatorClassificationIds($own));
    }

    /**
     * The classification page writes the same pivot (`master-data.classifications.manage`,
     * named, not admin-only by route), so it asks the same self-guard — one
     * method, one rule, one administrator exception.
     */
    public function test_e_the_classification_page_honours_the_operator_self_guard(): void
    {
        $delegate = $this->loginFresh('emp-classifications@example.test', User::ROLE_EMPLOYEE, false);
        $this->override($delegate, P::MASTER_DATA_CLASSIFICATIONS_MANAGE, P::EFFECT_ALLOW);
        $this->onTheAccountsApi();
        $own = $this->operator('880028', [$this->alpha], $delegate);
        $other = $this->operator('880029', []);

        $this->postJson(self::CLASSIFICATIONS."/{$this->beta->id}/operators", ['operator_id' => $own->id])
            ->assertStatus(422)->assertJsonPath('code', 'cannot_self');
        $this->deleteJson(self::CLASSIFICATIONS."/{$this->alpha->id}/operators/{$own->id}")
            ->assertStatus(422)->assertJsonPath('code', 'cannot_self');
        $this->assertSame([$this->alpha->id], $this->operatorClassificationIds($own));
        $this->assertSame(2, DB::table('audit_events')
            ->where('action', 'intake.operator.classifications.change_refused')
            ->where('actor_user_id', $delegate->id)->count());

        // The control: another Operator is attached as before.
        $this->postJson(self::CLASSIFICATIONS."/{$this->beta->id}/operators", ['operator_id' => $other->id])->assertOk();
        $this->assertSame([$this->beta->id], $this->operatorClassificationIds($other));
    }

    public function test_e_an_administrator_still_attaches_their_own_operator_on_the_classification_page(): void
    {
        $admin = $this->freshAdmin('admin-classifications@example.test');
        $this->override($admin, P::MASTER_DATA_CLASSIFICATIONS_MANAGE, P::EFFECT_ALLOW);
        $this->onTheAccountsApi();
        $own = $this->operator('880034', [$this->alpha], $admin);

        $this->postJson(self::CLASSIFICATIONS."/{$this->beta->id}/operators", ['operator_id' => $own->id])->assertOk();
        $this->assertSame([$this->alpha->id, $this->beta->id], $this->operatorClassificationIds($own));
    }

    /** Creating your own Operator record is harmless because nothing can then give it branches. */
    public function test_e_a_delegate_who_creates_their_own_operator_record_still_cannot_give_it_branches(): void
    {
        $delegate = $this->delegate([P::INTAKE_OPERATORS_MANAGE, P::INTAKE_OPERATORS_TELEGRAM_MANAGE,
            P::INTAKE_OPERATOR_CLASSIFICATIONS_MANAGE, P::MASTER_DATA_CLASSIFICATIONS_MANAGE, P::ACCOUNTS_VIEW]);
        $this->onTheAccountsApi();

        $delegate->forceFill(['telegram_chat_id' => '880035'])->save();   // the Operator's chat is the user's
        $ownId = $this->postJson(self::OPERATORS, ['user_id' => $delegate->id])
            ->assertStatus(201)->json('operator.id');
        $own = IntakeOperator::query()->findOrFail($ownId);

        $this->putJson(self::OPERATORS."/{$own->id}/classifications", ['classification_ids' => [$this->alpha->id]])
            ->assertStatus(422)->assertJsonPath('code', 'cannot_self');
        $this->postJson(self::CLASSIFICATIONS."/{$this->alpha->id}/operators", ['operator_id' => $own->id])
            ->assertStatus(422)->assertJsonPath('code', 'cannot_self');

        $this->assertSame([], $this->operatorClassificationIds($own));
    }

    // ---- F / G / H: a Supervisor's identity and its one Classification are separate --------

    public function test_f_supervisor_lifecycle_manages_the_identity_and_not_its_classification(): void
    {
        $record = $this->linkedSupervisorRecord($this->alpha, 'sup-f@example.test');
        $this->delegate([P::INTAKE_SUPERVISORS_MANAGE]);

        $this->getJson(self::SUPERVISORS)->assertOk()
            ->assertJsonPath('capabilities.can_disable', true)
            ->assertJsonPath('capabilities.can_delete', true)
            ->assertJsonPath('capabilities.can_edit_classification', false)
            // An invitation names the Classification, so it needs both.
            ->assertJsonPath('capabilities.can_invite', false)
            ->assertJsonPath('capabilities.can_link_telegram', false)
            ->assertJsonPath('available_classifications', []);

        $this->postJson(self::SUPERVISORS."/{$record->id}/active", ['is_active' => false])->assertOk();
        $this->assertFalse((bool) $record->fresh()->is_active);

        $this->putJson(self::SUPERVISORS."/{$record->id}/classification", ['classification_id' => $this->beta->id])
            ->assertStatus(403)->assertJsonPath('code', 'permission_denied');
        $this->postJson(self::SUPERVISORS.'/invite', ['email' => 'f@example.test', 'classification_id' => $this->beta->id])
            ->assertStatus(403);

        $this->assertSame($this->alpha->id, (int) $record->fresh()->classification_id);
        $this->assertSame([$this->alpha->id], $this->classificationGrants((int) $record->user_id));
        $this->assertDatabaseCount('user_invites', 0);
    }

    public function test_g_a_supervisor_classification_is_changed_without_the_identity_authority(): void
    {
        $record = $this->linkedSupervisorRecord($this->alpha, 'sup-g@example.test');
        $this->delegate([P::INTAKE_SUPERVISOR_CLASSIFICATIONS_MANAGE]);

        $this->getJson(self::SUPERVISORS)->assertOk()
            ->assertJsonPath('capabilities.can_edit_classification', true)
            ->assertJsonPath('capabilities.can_disable', false)
            ->assertJsonPath('capabilities.can_invite', false)
            ->assertJsonCount(3, 'available_classifications');

        $this->putJson(self::SUPERVISORS."/{$record->id}/classification", ['classification_id' => $this->beta->id])->assertOk();
        $this->assertSame($this->beta->id, (int) $record->fresh()->classification_id);

        $this->postJson(self::SUPERVISORS."/{$record->id}/active", ['is_active' => false])->assertStatus(403);
        $this->deleteJson(self::SUPERVISORS."/{$record->id}")->assertStatus(403);
        $this->assertTrue((bool) $record->fresh()->is_active);
    }

    public function test_g_an_invitation_needs_the_identity_and_the_classification_authority(): void
    {
        $this->delegate([P::INTAKE_SUPERVISORS_MANAGE, P::INTAKE_SUPERVISOR_CLASSIFICATIONS_MANAGE]);

        $this->getJson(self::SUPERVISORS)->assertOk()->assertJsonPath('capabilities.can_invite', true);
        $this->postJson(self::SUPERVISORS.'/invite', ['email' => 'g@example.test', 'classification_id' => $this->beta->id])
            ->assertStatus(201);

        $this->assertDatabaseHas('user_invites', ['email' => 'g@example.test', 'role' => User::ROLE_CLASSIFICATION_SUPERVISOR]);
    }

    public function test_h_a_supervisor_keeps_exactly_one_classification(): void
    {
        $record = $this->linkedSupervisorRecord($this->alpha, 'sup-h@example.test');
        $this->delegate([P::INTAKE_SUPERVISOR_CLASSIFICATIONS_MANAGE]);

        $this->putJson(self::SUPERVISORS."/{$record->id}/classification", ['classification_id' => $this->beta->id])->assertOk();

        // Replaced, never added beside: the user holds one Classification grant.
        $this->assertSame([$this->beta->id], $this->classificationGrants((int) $record->user_id));
        $this->assertSame(1, UserScopeGrant::query()->where('user_id', $record->user_id)->count());
    }

    public function test_h_a_missing_retired_or_malformed_classification_fails_closed(): void
    {
        $record = $this->linkedSupervisorRecord($this->alpha, 'sup-h2@example.test');
        $this->gamma->forceFill(['is_active' => false])->save();
        $this->delegate([P::INTAKE_SUPERVISOR_CLASSIFICATIONS_MANAGE]);

        $this->putJson(self::SUPERVISORS."/{$record->id}/classification", ['classification_id' => $this->gamma->id])
            ->assertStatus(422)->assertJsonPath('code', 'classification_inactive');
        $this->putJson(self::SUPERVISORS."/{$record->id}/classification", ['classification_id' => 999999])
            ->assertStatus(422)->assertJsonPath('code', 'classification_inactive');
        $this->putJson(self::SUPERVISORS."/{$record->id}/classification", [])->assertStatus(422);
        $this->putJson(self::SUPERVISORS."/{$record->id}/classification", ['classification_id' => [$this->beta->id, $this->gamma->id]])
            ->assertStatus(422);

        $this->assertSame($this->alpha->id, (int) $record->fresh()->classification_id);
        $this->assertSame([$this->alpha->id], $this->classificationGrants((int) $record->user_id));
    }

    // ---- I / J / K / L: a Sender's lifecycle and its branches are separate -----------------

    public function test_i_sender_lifecycle_alone_does_not_assign_branches(): void
    {
        $sender = $this->linkedSender($this->alpha, $this->alphaOne, '700200');
        $this->delegate([P::SENDERS_MANAGE]);

        $this->getJson(self::SENDERS)->assertOk()
            ->assertJsonPath('capabilities.can_disable', true)
            ->assertJsonPath('capabilities.can_add_entity', false)
            ->assertJsonPath('capabilities.can_sync_entities', false)
            ->assertJsonPath('capabilities.can_invite', false)
            ->assertJsonPath('capabilities.can_link_telegram', false);

        $this->postJson(self::SENDERS."/{$sender->id}/active", ['is_active' => false])->assertOk();
        $this->assertFalse((bool) $sender->fresh()->is_active);

        $this->postJson(self::SENDERS."/{$sender->id}/entities", ['entity_id' => $this->alphaTwo->id])
            ->assertStatus(403)->assertJsonPath('code', 'permission_denied');
        $this->putJson(self::SENDERS."/{$sender->id}/entities", ['entity_ids' => [$this->alphaTwo->id]])->assertStatus(403);
        $this->deleteJson(self::SENDERS."/{$sender->id}/entities/{$this->alphaOne->id}")->assertStatus(403);
        $this->postJson(self::SENDERS."/{$sender->id}/entity", ['entity_id' => $this->alphaTwo->id])->assertStatus(403);
        $this->postJson(self::SENDERS.'/invite', ['email' => 'i@example.test', 'entity_ids' => [$this->alphaOne->id]])->assertStatus(403);
        // Adding an existing user chooses their branches too, and so does the
        // selector that serves it.
        $existing = User::factory()->create(['name' => 'مرسل جديد', 'role' => User::ROLE_SENDER]);
        $this->getJson(self::SENDERS.'/eligible-users?search='.urlencode('مرسل'))->assertStatus(403);
        $this->postJson(self::SENDERS.'/from-user', ['user_id' => $existing->id, 'entity_ids' => [$this->alphaOne->id]])
            ->assertStatus(403);

        $this->assertSame([$this->alphaOne->id], $this->entityGrants((int) $sender->user_id));
        $this->assertSame([], $this->entityGrants((int) $existing->id));
        $this->assertDatabaseCount('user_invites', 0);
    }

    public function test_j_sender_branches_are_assigned_without_the_lifecycle_authority(): void
    {
        $sender = $this->linkedSender($this->alpha, $this->alphaOne, '700201');
        $this->delegate([P::SENDERS_ENTITIES_MANAGE]);

        $this->getJson(self::SENDERS)->assertOk()
            ->assertJsonPath('capabilities.can_add_entity', true)
            ->assertJsonPath('capabilities.can_remove_entity', true)
            ->assertJsonPath('capabilities.can_disable', false)
            ->assertJsonPath('capabilities.can_delete', false)
            ->assertJsonPath('capabilities.can_invite', false)
            ->assertJsonPath('capabilities.can_link_telegram', false);

        $this->postJson(self::SENDERS."/{$sender->id}/entities", ['entity_id' => $this->alphaTwo->id])->assertOk();
        $this->deleteJson(self::SENDERS."/{$sender->id}/entities/{$this->alphaOne->id}")->assertOk();
        $this->assertSame([$this->alphaTwo->id], $this->entityGrants((int) $sender->user_id));

        $this->postJson(self::SENDERS."/{$sender->id}/active", ['is_active' => false])->assertStatus(403);
        $this->deleteJson(self::SENDERS."/{$sender->id}")->assertStatus(403);
        $this->assertTrue((bool) $sender->fresh()->is_active);
    }

    public function test_k_a_sender_still_holds_several_branches(): void
    {
        $sender = $this->linkedSender($this->alpha, $this->alphaOne, '700202');
        $this->delegate([P::SENDERS_ENTITIES_MANAGE]);

        $this->putJson(self::SENDERS."/{$sender->id}/entities", [
            'entity_ids' => [$this->alphaOne->id, $this->alphaTwo->id],
        ])->assertOk();

        $this->assertSame([$this->alphaOne->id, $this->alphaTwo->id], $this->entityGrants((int) $sender->user_id));
    }

    public function test_l_a_forged_entity_from_another_classification_is_refused(): void
    {
        $sender = $this->linkedSender($this->alpha, $this->alphaOne, '700203');
        $this->delegate([P::SENDERS_ENTITIES_MANAGE]);

        $this->postJson(self::SENDERS."/{$sender->id}/entities", ['entity_id' => $this->betaOne->id])
            ->assertStatus(422)->assertJsonPath('code', 'entities_must_share_classification');
        $this->putJson(self::SENDERS."/{$sender->id}/entities", ['entity_ids' => [$this->alphaOne->id, $this->betaOne->id]])
            ->assertStatus(422);

        $this->assertSame([$this->alphaOne->id], $this->entityGrants((int) $sender->user_id));
    }

    public function test_l_a_bounded_supervisor_cannot_reach_another_classification_s_sender(): void
    {
        $foreignSender = $this->linkedSender($this->beta, $this->betaOne, '700204');
        $this->supervisorOf($this->alpha);

        $this->postJson(self::SENDERS."/{$foreignSender->id}/entities", ['entity_id' => $this->betaOne->id])
            ->assertStatus(404)->assertJsonPath('code', 'sender_not_found');
        $this->postJson(self::SENDERS."/{$foreignSender->id}/telegram", ['telegram_chat_id' => '700999'])
            ->assertStatus(404);

        $this->assertSame([$this->betaOne->id], $this->entityGrants((int) $foreignSender->user_id));
    }

    // ---- M / N: Telegram is its own authority, bounded by the type -------------------------

    public function test_m_without_the_telegram_key_no_chat_is_bound_for_any_type(): void
    {
        $sender = $this->linkedSender($this->alpha, $this->alphaOne, '700300');
        $record = $this->linkedSupervisorRecord($this->alpha, 'sup-m@example.test');
        $candidate = User::factory()->create();
        $this->delegate([P::SENDERS_MANAGE, P::SENDERS_ENTITIES_MANAGE, P::INTAKE_SUPERVISORS_MANAGE,
            P::INTAKE_SUPERVISOR_CLASSIFICATIONS_MANAGE, P::INTAKE_OPERATORS_MANAGE]);

        $this->postJson(self::SENDERS."/{$sender->id}/telegram", ['telegram_chat_id' => '700399'])->assertStatus(403);
        $this->deleteJson(self::SENDERS."/{$sender->id}/telegram")->assertStatus(403);
        $this->postJson(self::SUPERVISORS."/{$record->id}/telegram", ['telegram_chat_id' => '700398'])->assertStatus(403);
        $this->deleteJson(self::SUPERVISORS."/{$record->id}/telegram")->assertStatus(403);
        $this->postJson(self::OPERATORS, ['user_id' => $candidate->id])->assertStatus(403);
        // A chat named on an invitation binds it too.
        $this->postJson(self::SENDERS.'/invite', [
            'email' => 'm1@example.test', 'entity_ids' => [$this->alphaOne->id], 'telegram_chat_id' => '700396',
        ])->assertStatus(403);
        $this->postJson(self::SUPERVISORS.'/invite', [
            'email' => 'm2@example.test', 'classification_id' => $this->beta->id, 'telegram_chat_id' => '700395',
        ])->assertStatus(403);

        $this->assertSame('700300', $sender->fresh()->telegram_id);
        $this->assertSame(0, IntakeOperator::query()->count());
        $this->assertDatabaseCount('user_invites', 0);

        // The control: the same invitations without a chat are this person's to send.
        $this->postJson(self::SENDERS.'/invite', ['email' => 'm1@example.test', 'entity_ids' => [$this->alphaOne->id]])
            ->assertStatus(201);
        $this->postJson(self::SUPERVISORS.'/invite', ['email' => 'm2@example.test', 'classification_id' => $this->beta->id])
            ->assertStatus(201);
    }

    /**
     * Relaying an Operator's customers into a chat is Telegram authority; the
     * relay's switch and title are the record's (restored 2026-10-22 — the
     * split this endpoint had until 2026-10-16, when every relay key was
     * refused because conversations went to the Classification's Intake
     * Group).
     *
     * The Operator's OWN chat stays unwritable: since 2026-10-17 the row's chat
     * is its user's and no Operator endpoint writes one, so `telegram_id` is
     * refused by name — for everybody, every key held or not.
     */
    public function test_m_relaying_an_operator_s_customers_into_a_chat_is_telegram_authority(): void
    {
        $operator = $this->operator('880030', [$this->alpha]);

        // The record key alone: the switch and the title, never the chat —
        // and the page is told so.
        $this->delegate([P::INTAKE_OPERATORS_MANAGE]);
        $this->getJson(self::OPERATORS)->assertOk()
            ->assertJsonPath('capabilities.can_toggle_relay', true)
            ->assertJsonPath('capabilities.can_edit_relay', false);
        $this->patchJson(self::OPERATORS."/{$operator->id}", ['relay_chat_id' => '-100777'])->assertStatus(403);
        $this->patchJson(self::OPERATORS."/{$operator->id}", ['relay_chat_id' => null])->assertStatus(403);
        $this->assertNull($operator->fresh()->relay_chat_id);
        $this->patchJson(self::OPERATORS."/{$operator->id}", ['relay_enabled' => false, 'relay_chat_title' => 'مجموعة'])->assertOk();
        $this->assertSame([false, 'مجموعة'], [(bool) $operator->fresh()->relay_enabled, $operator->fresh()->relay_chat_title]);

        // With the chat key as well, the chat is named — and checked.
        $this->delegate([P::INTAKE_OPERATORS_MANAGE, P::INTAKE_OPERATORS_TELEGRAM_MANAGE], 'delegate-chat@example.test');
        $this->getJson(self::OPERATORS)->assertOk()->assertJsonPath('capabilities.can_edit_relay', true);
        $this->patchJson(self::OPERATORS."/{$operator->id}", ['relay_chat_id' => 'not-a-chat'])
            ->assertStatus(422)->assertJsonValidationErrors('relay_chat_id');
        $this->patchJson(self::OPERATORS."/{$operator->id}", ['relay_chat_id' => '-100778'])->assertOk();
        $this->assertSame('-100778', $operator->fresh()->relay_chat_id);

        // Its own chat is never written here, whoever asks.
        $this->patchJson(self::OPERATORS."/{$operator->id}", ['telegram_id' => '880039', 'is_active' => false])
            ->assertStatus(422)->assertJsonPath('code', 'validation_error')->assertJsonValidationErrors('telegram_id');
        $this->assertSame('880030', $operator->fresh()->telegram_id);
        $this->assertTrue((bool) $operator->fresh()->is_active, 'a refused PATCH applied half of itself');

        // The control: the record's own switch is the record's.
        $this->patchJson(self::OPERATORS."/{$operator->id}", ['is_active' => false])->assertOk();
    }

    public function test_n_with_each_type_s_chat_key_and_record_key_its_chats_are_bound(): void
    {
        $sender = $this->linkedSender($this->alpha, $this->alphaOne, '700310');
        $record = $this->linkedSupervisorRecord($this->alpha, 'sup-n@example.test');
        $candidate = User::factory()->create(['telegram_chat_id' => '700317']);   // an Operator's chat is its user's
        $this->delegate([P::SENDERS_MANAGE, P::SENDERS_TELEGRAM_MANAGE, P::INTAKE_SUPERVISORS_MANAGE,
            P::INTAKE_SUPERVISORS_TELEGRAM_MANAGE, P::INTAKE_OPERATORS_MANAGE, P::INTAKE_OPERATORS_TELEGRAM_MANAGE]);

        $this->postJson(self::SENDERS."/{$sender->id}/telegram", ['telegram_chat_id' => '700319'])->assertOk();
        $this->postJson(self::SUPERVISORS."/{$record->id}/telegram", ['telegram_chat_id' => '700318'])->assertOk();
        // The Operator's chat key puts the user's own chat on duty; it names none.
        $this->postJson(self::OPERATORS, ['user_id' => $candidate->id])->assertStatus(201);

        $this->assertSame('700319', $sender->fresh()->telegram_id);
        $this->assertSame('700318', $record->fresh()->telegram_id);
        $this->assertSame('700317', IntakeOperator::query()->where('user_id', $candidate->id)->value('telegram_id'));
    }

    /**
     * A–C of the split: each type's chat key, held beside EVERY type's record
     * key, binds that type's chats and no other's. The record keys are all
     * present on purpose — the refusals cannot be explained by a missing
     * record key, only by the chat key being another type's.
     *
     * @return array<string,array{string,string}> the chat key held, the type it belongs to
     */
    public static function chatKeys(): array
    {
        return [
            'A: the Operator chat key' => [P::INTAKE_OPERATORS_TELEGRAM_MANAGE, 'operator'],
            'B: the Supervisor chat key' => [P::INTAKE_SUPERVISORS_TELEGRAM_MANAGE, 'supervisor'],
            'C: the Sender chat key' => [P::SENDERS_TELEGRAM_MANAGE, 'sender'],
        ];
    }

    #[DataProvider('chatKeys')]
    public function test_n_a_type_s_chat_key_binds_that_type_s_chats_and_no_other_s(string $chatKey, string $type): void
    {
        $sender = $this->linkedSender($this->alpha, $this->alphaOne, '700320');
        $record = $this->linkedSupervisorRecord($this->alpha, 'sup-n2@example.test');
        $operator = $this->operator('880032', []);
        $candidate = User::factory()->create(['telegram_chat_id' => '700327']);   // an Operator's chat is its user's
        $this->delegate([P::SENDERS_MANAGE, P::SENDERS_ENTITIES_MANAGE, P::INTAKE_SUPERVISORS_MANAGE,
            P::INTAKE_SUPERVISOR_CLASSIFICATIONS_MANAGE, P::INTAKE_OPERATORS_MANAGE, $chatKey]);

        $attempts = [
            'sender' => [
                fn () => $this->postJson(self::SENDERS."/{$sender->id}/telegram", ['telegram_chat_id' => '700329']),
                fn () => $this->postJson(self::SENDERS.'/invite', [
                    'email' => 'n1@example.test', 'entity_ids' => [$this->alphaOne->id], 'telegram_chat_id' => '700326',
                ]),
            ],
            'supervisor' => [
                fn () => $this->postJson(self::SUPERVISORS."/{$record->id}/telegram", ['telegram_chat_id' => '700328']),
                fn () => $this->postJson(self::SUPERVISORS.'/invite', [
                    'email' => 'n2@example.test', 'classification_id' => $this->beta->id, 'telegram_chat_id' => '700325',
                ]),
            ],
            'operator' => [
                fn () => $this->postJson(self::OPERATORS, ['user_id' => $candidate->id]),
            ],
        ];

        foreach ($attempts as $attemptType => $calls) {
            foreach ($calls as $call) {
                $response = $call();
                if ($attemptType === $type) {
                    $this->assertContains($response->status(), [200, 201], "{$attemptType}: its own chat key must work");
                } else {
                    $response->assertStatus(403)->assertJsonPath('code', 'permission_denied');
                }
            }
        }

        // Nothing of the other two types moved.
        if ($type !== 'sender') {
            $this->assertSame('700320', $sender->fresh()->telegram_id);
        }
        if ($type !== 'supervisor') {
            $this->assertSame('pending:'.$record->user_id, $record->fresh()->telegram_id);
        }
        if ($type !== 'operator') {
            $this->assertSame('880032', $operator->fresh()->telegram_id);
            $this->assertSame(1, IntakeOperator::query()->count());
        }
    }

    /** D: every chat key needs its type's record key; on its own it binds nothing. */
    public function test_n_a_chat_key_without_its_record_key_binds_nothing(): void
    {
        $sender = $this->linkedSender($this->alpha, $this->alphaOne, '700330');
        $record = $this->linkedSupervisorRecord($this->alpha, 'sup-n3@example.test');
        $operator = $this->operator('880033', []);
        $candidate = User::factory()->create();
        // All three chat keys, and every key except the three record keys.
        $this->delegate([P::SENDERS_TELEGRAM_MANAGE, P::INTAKE_SUPERVISORS_TELEGRAM_MANAGE, P::INTAKE_OPERATORS_TELEGRAM_MANAGE,
            P::SENDERS_ENTITIES_MANAGE, P::INTAKE_SUPERVISOR_CLASSIFICATIONS_MANAGE, P::INTAKE_OPERATOR_CLASSIFICATIONS_MANAGE]);

        $this->postJson(self::SENDERS."/{$sender->id}/telegram", ['telegram_chat_id' => '700339'])->assertStatus(403);
        $this->deleteJson(self::SENDERS."/{$sender->id}/telegram")->assertStatus(403);
        $this->postJson(self::SUPERVISORS."/{$record->id}/telegram", ['telegram_chat_id' => '700338'])->assertStatus(403);
        $this->deleteJson(self::SUPERVISORS."/{$record->id}/telegram")->assertStatus(403);
        $this->postJson(self::OPERATORS, ['user_id' => $candidate->id])->assertStatus(403);
        $this->patchJson(self::OPERATORS."/{$operator->id}", ['is_active' => false])->assertStatus(403);

        $this->assertSame('700330', $sender->fresh()->telegram_id);
        $this->assertSame('pending:'.$record->user_id, $record->fresh()->telegram_id);
        $this->assertSame('880033', $operator->fresh()->telegram_id);
        $this->assertSame(1, IntakeOperator::query()->count());
    }

    public function test_n_the_pages_offer_chat_controls_exactly_where_the_server_accepts_them(): void
    {
        $this->delegate([P::SENDERS_MANAGE, P::SENDERS_TELEGRAM_MANAGE,
            P::INTAKE_SUPERVISOR_CLASSIFICATIONS_MANAGE, P::INTAKE_SUPERVISORS_TELEGRAM_MANAGE,
            P::INTAKE_OPERATOR_CLASSIFICATIONS_MANAGE, P::INTAKE_OPERATORS_TELEGRAM_MANAGE]);

        // The Sender chat key with the Sender record key: offered for Senders.
        $this->getJson(self::SENDERS)->assertOk()
            ->assertJsonPath('capabilities.can_link_telegram', true)
            ->assertJsonPath('capabilities.can_unlink_telegram', true);
        // The other two types' chat keys with only their Classification keys:
        // neither page offers a chat control, because neither endpoint would
        // accept it without the record key.
        $this->getJson(self::SUPERVISORS)->assertOk()
            ->assertJsonPath('capabilities.can_link_telegram', false)
            ->assertJsonPath('capabilities.can_unlink_telegram', false);
        $this->getJson(self::OPERATORS)->assertOk()
            ->assertJsonPath('capabilities.can_create', false)
            ->assertJsonMissingPath('capabilities.can_rebind_telegram');
    }

    // ---- O / P: the menu and the SPA routes follow the server ------------------------------

    public function test_o_navigation_offers_exactly_the_identity_pages_a_person_may_open(): void
    {
        $operatorsOnly = $this->delegate([P::INTAKE_OPERATORS_MANAGE], 'o1@example.test');
        $this->assertSame(['intake_operators'], $this->intakeEntries($operatorsOnly));

        $supervisorClassifications = $this->delegate([P::INTAKE_SUPERVISOR_CLASSIFICATIONS_MANAGE], 'o2@example.test');
        $this->assertSame(['supervisor_identities'], $this->intakeEntries($supervisorClassifications));

        $senderBranches = $this->delegate([P::SENDERS_ENTITIES_MANAGE], 'o3@example.test');
        $this->assertSame(['senders'], $this->intakeEntries($senderBranches));

        $nothing = $this->delegate([P::INTAKE_OPERATORS_TELEGRAM_MANAGE, P::INTAKE_SUPERVISORS_TELEGRAM_MANAGE,
            P::SENDERS_TELEGRAM_MANAGE], 'o4@example.test');
        $this->assertSame([], $this->intakeEntries($nothing), 'chat keys alone open no page');

        $employee = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $this->assertSame(['senders'], $this->intakeEntries($employee));

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        $this->assertSame(['intake_operators', 'senders', 'supervisor_identities'], $this->intakeEntries($admin));
    }

    public function test_p_the_spa_routes_follow_the_workspace_entry_not_the_admin_flag(): void
    {
        $source = (string) file_get_contents(resource_path('js/app.tsx'));

        foreach ([
            '/admin/intake/operators' => 'intake_operators',
            '/admin/intake/supervisor-identities' => 'supervisor_identities',
            '/senders' => 'senders',
        ] as $path => $entry) {
            $this->assertMatchesRegularExpression(
                '#path="'.preg_quote($path, '#').'"\s*element=\{<RequireAuth><RequireWorkspaceEntry entry="'.$entry.'">#',
                $source,
                "{$path} must be guarded by the server's `{$entry}` entry",
            );
        }
        // The control: an admin-only page keeps its admin guard.
        $this->assertMatchesRegularExpression('#path="/admin/intake/groups"\s*element=\{<RequireAuth><RequireAdmin>#', $source);
    }

    public function test_p_a_delegate_who_is_not_an_administrator_reaches_the_endpoints(): void
    {
        $user = $this->delegate([P::INTAKE_OPERATORS_MANAGE, P::INTAKE_SUPERVISORS_MANAGE]);
        $this->assertFalse($user->isAdmin());

        $this->getJson(self::OPERATORS)->assertOk();
        $this->getJson(self::SUPERVISORS)->assertOk();
    }

    // ---- Q: what a forged request cannot do ---------------------------------------------------

    public function test_q_a_forged_request_changes_nothing_its_keys_do_not_cover(): void
    {
        $operator = $this->operator('880040', [$this->alpha]);
        $record = $this->linkedSupervisorRecord($this->alpha, 'sup-q@example.test');
        $this->delegate([P::INTAKE_OPERATORS_MANAGE, P::INTAKE_SUPERVISORS_MANAGE]);

        // Branch ids smuggled into the record's own writes are not read.
        $this->patchJson(self::OPERATORS."/{$operator->id}", [
            'is_active' => true, 'classification_ids' => [$this->beta->id, $this->gamma->id],
        ])->assertOk();
        $this->postJson(self::SUPERVISORS."/{$record->id}/active", [
            'is_active' => true, 'classification_id' => $this->beta->id,
        ])->assertOk();

        $this->assertSame([$this->alpha->id], $this->operatorClassificationIds($operator));
        $this->assertSame($this->alpha->id, (int) $record->fresh()->classification_id);
        $this->assertSame([$this->alpha->id], $this->classificationGrants((int) $record->user_id));
    }

    public function test_q_a_refused_caller_cannot_probe_which_user_ids_exist(): void
    {
        $this->delegate([P::INTAKE_OPERATOR_CLASSIFICATIONS_MANAGE]);

        // The same refusal for an id that exists and one that does not: the
        // permission is decided before `exists:users,id` runs.
        $real = User::factory()->create();
        $this->postJson(self::OPERATORS, ['user_id' => $real->id])
            ->assertStatus(403)->assertJsonPath('code', 'permission_denied');
        $this->postJson(self::OPERATORS, ['user_id' => 987654])
            ->assertStatus(403)->assertJsonPath('code', 'permission_denied');
    }

    public function test_q_a_refused_caller_cannot_probe_which_operator_ids_exist(): void
    {
        $operator = $this->operator('880044', [$this->alpha]);
        $this->delegate([P::INTAKE_OPERATORS_MANAGE]);

        // Refused before the operator is looked up: a missing id and a real
        // one answer alike.
        foreach ([$operator->id, 987654] as $id) {
            $this->putJson(self::OPERATORS."/{$id}/classifications", ['classification_ids' => []])
                ->assertStatus(403)->assertJsonPath('code', 'permission_denied');
        }
        $this->assertSame([$this->alpha->id], $this->operatorClassificationIds($operator));
    }

    public function test_q_the_assignment_service_refuses_on_its_own(): void
    {
        // Not only the controller: any caller of the service is decided by it.
        $operator = $this->operator('880045', [$this->alpha]);
        $lifecycleOnly = $this->delegate([P::INTAKE_OPERATORS_MANAGE]);

        try {
            app(OperatorClassificationAssignmentService::class)
                ->sync($lifecycleOnly, $operator, [$this->beta->id]);
            $this->fail('the service must refuse a caller without the classification key');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('permission_denied', $e->getMessage());
        }
        $this->assertSame([$this->alpha->id], $this->operatorClassificationIds($operator));

        // The control: the same call from a holder of the key goes through.
        $holder = $this->delegate([P::INTAKE_OPERATOR_CLASSIFICATIONS_MANAGE], 'holder@example.test');
        app(OperatorClassificationAssignmentService::class)
            ->sync($holder, $operator, [$this->beta->id]);
        $this->assertSame([$this->beta->id], $this->operatorClassificationIds($operator));
    }

    public function test_q_an_act_that_names_no_authority_is_refused_even_to_an_administrator(): void
    {
        $authorizer = app(Authorizer::class);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);

        $this->assertFalse($authorizer->allows($admin, Authorizer::OPERATOR));
        $this->assertTrue($authorizer->allows($admin, Authorizer::OPERATOR, lifecycle: true));
    }

    public function test_q_the_operator_selector_is_a_bounded_search_not_a_directory(): void
    {
        $existing = User::factory()->create(['name' => 'سامر مشغّل']);
        $this->operator('880043', [], $existing);
        $eligible = User::factory()->create(['name' => 'سامر موظف']);
        $linked = User::factory()->create(['name' => 'سامر مربوط', 'telegram_chat_id' => '880045']);
        User::factory()->create(['name' => 'سامر معطّل', 'disabled_at' => now()]);
        $this->delegate([P::INTAKE_OPERATORS_MANAGE, P::INTAKE_OPERATORS_TELEGRAM_MANAGE]);

        $this->getJson(self::OPERATORS.'/eligible-users')->assertStatus(422);
        $this->getJson(self::OPERATORS.'/eligible-users?search=س')->assertStatus(422);

        $answer = $this->getJson(self::OPERATORS.'/eligible-users?search='.urlencode('سامر'))->assertOk();
        $this->assertEqualsCanonicalizing([$eligible->id, $linked->id], array_column($answer->json('users'), 'id'));
        $this->assertSame(2, $answer->json('total'));
        // Whether there is a chat to copy — never the chat itself.
        $this->assertSame(['id', 'name', 'email', 'telegram_linked'], array_keys($answer->json('users.0')));
        $linkedness = array_column($answer->json('users'), 'telegram_linked', 'id');
        $this->assertSame([$eligible->id => false, $linked->id => true], [$eligible->id => $linkedness[$eligible->id], $linked->id => $linkedness[$linked->id]]);
        $this->assertStringNotContainsString('880045', $answer->getContent());
    }

    public function test_q_nobody_chooses_the_classification_their_own_approvals_are_for(): void
    {
        $other = $this->linkedSupervisorRecord($this->beta, 'other-sup@example.test');
        $self = $this->loginFresh('self-sup@example.test', User::ROLE_CLASSIFICATION_SUPERVISOR, false);
        (new UserScopeGrant)->forceFill(['user_id' => $self->id, 'classification_id' => $this->alpha->id, 'granted_at' => now()])->save();
        $own = $this->supervisorRecord($this->alpha, 'pending:'.$self->id);
        $own->forceFill(['user_id' => $self->id])->save();
        $this->override($self, P::INTAKE_SUPERVISOR_CLASSIFICATIONS_MANAGE, P::EFFECT_ALLOW);

        $this->putJson(self::SUPERVISORS."/{$own->id}/classification", ['classification_id' => $this->gamma->id])
            ->assertStatus(422)->assertJsonPath('code', 'cannot_self');
        $this->assertSame($this->alpha->id, (int) $own->fresh()->classification_id);
        $this->assertSame([$this->alpha->id], $this->classificationGrants($self->id));
        $this->assertDatabaseHas('audit_events', [
            'action' => 'supervisor.classification.change_refused', 'result' => 'denied', 'actor_user_id' => $self->id,
        ]);

        // The control: the same key moves somebody else.
        $this->putJson(self::SUPERVISORS."/{$other->id}/classification", ['classification_id' => $this->gamma->id])->assertOk();
        $this->assertSame($this->gamma->id, (int) $other->fresh()->classification_id);
    }

    public function test_q_nobody_links_themselves_to_a_supervisor_record(): void
    {
        $self = $this->loginFresh('self-link@example.test', User::ROLE_CLASSIFICATION_SUPERVISOR, false);
        $self->forceFill(['telegram_chat_id' => '880090'])->save();
        $record = $this->supervisorRecord($this->beta, '880090');
        $this->override($self, P::INTAKE_SUPERVISORS_MANAGE, P::EFFECT_ALLOW);

        $this->postJson(self::SUPERVISORS."/{$record->id}/link-user", ['user_id' => $self->id])
            ->assertStatus(422)->assertJsonPath('code', 'cannot_self');
        $this->assertNull($record->fresh()->user_id);
        $this->assertSame([], $this->classificationGrants($self->id));
    }

    public function test_q_a_sender_holding_a_sender_key_cannot_widen_their_own_branches(): void
    {
        $someoneElse = $this->linkedSender($this->alpha, $this->alphaOne, '700601');
        $self = $this->loginFresh('self-sender@example.test', User::ROLE_SENDER, false);
        $own = $this->linkedSender($this->alpha, $this->alphaOne, '700600', $self);
        $this->override($self, P::SENDERS_ENTITIES_MANAGE, P::EFFECT_ALLOW);

        $this->postJson(self::SENDERS."/{$own->id}/entities", ['entity_id' => $this->alphaTwo->id])
            ->assertStatus(422)->assertJsonPath('code', 'cannot_self');
        $this->putJson(self::SENDERS."/{$own->id}/entities", ['entity_ids' => [$this->alphaOne->id, $this->alphaTwo->id]])
            ->assertStatus(422)->assertJsonPath('code', 'cannot_self');
        $this->assertSame([$this->alphaOne->id], $this->entityGrants($self->id));

        // The control: the key still works on another Sender.
        $this->postJson(self::SENDERS."/{$someoneElse->id}/entities", ['entity_id' => $this->alphaTwo->id])->assertOk();
    }

    public function test_q_a_wildcard_in_a_selector_term_is_a_character(): void
    {
        User::factory()->create(['name' => 'زيد', 'email' => 'zaid@example.test']);
        $underscored = User::factory()->create(['name' => 'x_y', 'email' => 'xy@example.test']);
        User::factory()->create(['name' => 'زيد مرسل', 'email' => 'zaid.sender@example.test', 'role' => User::ROLE_SENDER]);
        $this->delegate([P::INTAKE_OPERATORS_MANAGE, P::INTAKE_OPERATORS_TELEGRAM_MANAGE, P::SENDERS_MANAGE, P::SENDERS_ENTITIES_MANAGE]);

        foreach (['__', '%%', '_%'] as $wildcard) {
            $this->getJson(self::OPERATORS.'/eligible-users?search='.urlencode($wildcard))
                ->assertOk()->assertJsonPath('total', 0)->assertJsonPath('users', []);
            $this->getJson(self::SENDERS.'/eligible-users?search='.urlencode($wildcard))
                ->assertOk()->assertJsonPath('users', []);
        }

        // The control: a literal underscore still finds the name that has one.
        $this->getJson(self::OPERATORS.'/eligible-users?search='.urlencode('x_'))
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('users.0.id', $underscored->id);
    }

    /** The classification page's "add supervisor" is a third door to the same authority. */
    public function test_q_nobody_adds_themselves_as_a_supervisor_from_the_classification_page(): void
    {
        $self = $this->loginFresh('self-add@example.test', User::ROLE_CLASSIFICATION_SUPERVISOR, false);
        $self->forceFill(['telegram_chat_id' => '880091'])->save();
        $this->override($self, P::MASTER_DATA_CLASSIFICATIONS_MANAGE, P::EFFECT_ALLOW);
        $this->override($self, P::ACCOUNTS_VIEW, P::EFFECT_ALLOW);
        $this->onTheAccountsApi();

        $this->postJson(self::CLASSIFICATIONS."/{$this->beta->id}/supervisors", ['user_id' => $self->id])
            ->assertStatus(422)->assertJsonPath('code', 'cannot_self');

        $this->assertSame(0, IntakePartySupervisor::query()->where('user_id', $self->id)->count());
        $this->assertSame([], $this->classificationGrants($self->id));
        $this->assertDatabaseHas('audit_events', [
            'action' => 'classification.supervisor.add_refused', 'result' => 'denied', 'actor_user_id' => $self->id,
        ]);
    }

    public function test_q_the_classification_page_refuses_a_self_add_at_the_service(): void
    {
        // Whatever the page lets through, the service decides on its own.
        $self = User::factory()->create(['role' => User::ROLE_CLASSIFICATION_SUPERVISOR, 'telegram_chat_id' => '880092']);
        $this->override($self, P::MASTER_DATA_CLASSIFICATIONS_MANAGE, P::EFFECT_ALLOW);
        $other = User::factory()->create(['role' => User::ROLE_CLASSIFICATION_SUPERVISOR, 'telegram_chat_id' => '880093']);
        $service = app(ClassificationIntakeConfigService::class);

        try {
            $service->addSupervisor($self, $this->beta, ['user_id' => $self->id]);
            $this->fail('adding oneself as a supervisor must be refused');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('cannot_self', $e->getMessage());
        }
        $this->assertSame(0, IntakePartySupervisor::query()->where('user_id', $self->id)->count());
        $this->assertSame([], $this->classificationGrants($self->id));
        $this->assertDatabaseHas('audit_events', [
            'action' => 'classification.supervisor.add_refused', 'result' => 'denied', 'actor_user_id' => $self->id,
        ]);

        // The control: the same actor adds somebody else.
        $service->addSupervisor($self, $this->beta, ['user_id' => $other->id]);
        $this->assertSame([$this->beta->id], $this->classificationGrants($other->id));
    }

    // ---- R: fresh 2FA on every write ---------------------------------------------------------

    public function test_r_a_delegate_with_a_stale_second_factor_writes_nothing(): void
    {
        $operator = $this->operator('880050', [$this->alpha]);
        $record = $this->linkedSupervisorRecord($this->alpha, 'sup-r@example.test');
        $this->delegate($this->managementKeys());
        // Verified sixteen minutes ago: still a 2FA session, no longer fresh.
        // Set before every write, because the refusal also forgets the stale
        // stamp — the next request would otherwise be refused for a different
        // reason and prove nothing about this one.
        $stale = fn () => $this->withSession(['2fa_verified_at' => time() - (16 * 60)]);

        $stale()->putJson(self::OPERATORS."/{$operator->id}/classifications", ['classification_ids' => [$this->beta->id]])
            ->assertStatus(403)->assertJsonPath('code', '2fa_fresh_required');
        $stale()->patchJson(self::OPERATORS."/{$operator->id}", ['is_active' => false])
            ->assertStatus(403)->assertJsonPath('code', '2fa_fresh_required');
        $stale()->putJson(self::SUPERVISORS."/{$record->id}/classification", ['classification_id' => $this->beta->id])
            ->assertStatus(403)->assertJsonPath('code', '2fa_fresh_required');
        $stale()->postJson(self::SUPERVISORS."/{$record->id}/telegram", ['telegram_chat_id' => '880051'])
            ->assertStatus(403)->assertJsonPath('code', '2fa_fresh_required');

        $this->assertSame([$this->alpha->id], $this->operatorClassificationIds($operator));
        $this->assertTrue((bool) $operator->fresh()->is_active);
        $this->assertSame($this->alpha->id, (int) $record->fresh()->classification_id);

        // Reads stay open on a stale factor, like every other read.
        $stale()->getJson(self::OPERATORS)->assertOk();
    }

    // ---- S: a named deny beats the role -------------------------------------------------------

    public function test_s_a_named_deny_withholds_a_key_an_administrator_holds_by_role(): void
    {
        $operator = $this->operator('880060', [$this->alpha]);
        $record = $this->linkedSupervisorRecord($this->alpha, 'sup-s@example.test');
        $admin = $this->freshAdmin();
        $this->override($admin, P::INTAKE_OPERATOR_CLASSIFICATIONS_MANAGE, P::EFFECT_DENY);
        $this->override($admin, P::INTAKE_SUPERVISOR_CLASSIFICATIONS_MANAGE, P::EFFECT_DENY);

        $this->getJson(self::OPERATORS)->assertOk()
            ->assertJsonPath('capabilities.can_edit_classifications', false)
            ->assertJsonPath('capabilities.can_toggle_active', true);
        $this->putJson(self::OPERATORS."/{$operator->id}/classifications", ['classification_ids' => [$this->beta->id]])
            ->assertStatus(403);
        $this->putJson(self::SUPERVISORS."/{$record->id}/classification", ['classification_id' => $this->beta->id])
            ->assertStatus(403);

        $this->assertSame([$this->alpha->id], $this->operatorClassificationIds($operator));
        $this->assertSame($this->alpha->id, (int) $record->fresh()->classification_id);

        // The control: what was not denied still works.
        $this->postJson(self::SUPERVISORS."/{$record->id}/active", ['is_active' => false])->assertOk();
    }

    public function test_s_a_named_deny_on_sender_branches_beats_the_carried_role_grant(): void
    {
        $sender = $this->linkedSender($this->alpha, $this->alphaOne, '700400');
        $employee = $this->freshEmployee();
        $this->assertTrue(app(P::class)->allows($employee, P::SENDERS_ENTITIES_MANAGE), 'control: the employee role carries it');
        $this->override($employee, P::SENDERS_ENTITIES_MANAGE, P::EFFECT_DENY);

        $this->postJson(self::SENDERS."/{$sender->id}/entities", ['entity_id' => $this->alphaTwo->id])->assertStatus(403);
        $this->assertSame([$this->alphaOne->id], $this->entityGrants((int) $sender->user_id));

        // The lifecycle the deny did not touch is still theirs.
        $this->postJson(self::SENDERS."/{$sender->id}/active", ['is_active' => false])->assertOk();
    }

    public function test_s_a_denied_administrator_loses_the_menu_entry_too(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        $this->override($admin, P::INTAKE_OPERATORS_MANAGE, P::EFFECT_DENY);
        $this->override($admin, P::INTAKE_OPERATOR_CLASSIFICATIONS_MANAGE, P::EFFECT_DENY);

        $this->assertNotContains('intake_operators', $this->intakeEntries($admin));
        $this->assertContains('supervisor_identities', $this->intakeEntries($admin));
    }

    // ---- T: nothing else under /admin opens ----------------------------------------------------

    public function test_t_holding_every_intake_key_opens_no_other_admin_endpoint(): void
    {
        $this->delegate($this->managementKeys());

        foreach ([
            '/api/platform/admin/users',
            '/api/platform/admin/intake/groups',
            '/api/platform/admin/intake/parties',
            '/api/platform/admin/intake/party-supervisors',
            '/api/platform/admin/intake/submissions',
            '/api/platform/admin/intake/bot-settings/admins',
            '/api/platform/admin/audit',
        ] as $path) {
            $this->getJson($path)->assertStatus(403);
        }
        // The retired second Sender administration answers nobody at all.
        $this->postJson('/api/platform/admin/intake/senders', ['telegram_id' => '880070', 'label' => 'x'])->assertNotFound();
        $this->postJson('/api/platform/admin/intake/party-supervisors', [])->assertStatus(403);
        $this->assertSame(0, IntakeSender::query()->count());

        // The control: the pages these keys are for answer the same session.
        $this->getJson(self::OPERATORS)->assertOk();
        $this->getJson(self::SUPERVISORS)->assertOk();
    }

    // ---- U: the delegate is who the audit names -------------------------------------------------

    public function test_u_every_delegated_write_is_audited_once_against_the_delegate(): void
    {
        $operator = $this->operator('880080', [$this->alpha]);
        $record = $this->linkedSupervisorRecord($this->alpha, 'sup-u@example.test');
        $candidate = User::factory()->create(['telegram_chat_id' => '880081']);   // an Operator's chat is its user's
        $delegate = $this->delegate($this->managementKeys());

        $this->putJson(self::OPERATORS."/{$operator->id}/classifications", ['classification_ids' => [$this->beta->id]])->assertOk();
        $this->patchJson(self::OPERATORS."/{$operator->id}", ['is_active' => false])->assertOk();
        $this->postJson(self::OPERATORS, ['user_id' => $candidate->id])->assertStatus(201);
        $this->putJson(self::SUPERVISORS."/{$record->id}/classification", ['classification_id' => $this->beta->id])->assertOk();
        $this->postJson(self::SUPERVISORS."/{$record->id}/telegram", ['telegram_chat_id' => '880082'])->assertOk();

        foreach ([
            'intake.operator.classifications.synced',
            'intake.operator.updated',
            'intake.operator.added',
            'supervisor.classification.changed',
            'supervisor.telegram.linked',
        ] as $action) {
            $rows = DB::table('audit_events')->where('action', $action)->get();
            $this->assertCount(1, $rows, "{$action} must be written exactly once");
            $this->assertSame($delegate->id, (int) $rows->first()->actor_user_id, "{$action} must name the delegate");
            $this->assertSame('success', $rows->first()->result);
        }
    }

    // ---- V: a Supervisor's own Sender management is unchanged ----------------------------------

    public function test_v_a_classification_supervisor_still_manages_senders_inside_its_own_branch_only(): void
    {
        $own = $this->linkedSender($this->alpha, $this->alphaOne, '700500');
        $foreign = $this->linkedSender($this->beta, $this->betaOne, '700501');
        $this->supervisorOf($this->alpha);

        $listed = array_column($this->getJson(self::SENDERS)->assertOk()->json('senders'), 'id');
        $this->assertSame([$own->id], $listed);

        $this->postJson(self::SENDERS."/{$own->id}/entities", ['entity_id' => $this->alphaTwo->id])->assertOk();
        $this->postJson(self::SENDERS."/{$own->id}/telegram", ['telegram_chat_id' => '700598'])->assertOk();
        $this->postJson(self::SENDERS."/{$foreign->id}/active", ['is_active' => false])->assertStatus(404);
        $this->assertTrue((bool) $foreign->fresh()->is_active);

        // And no Supervisor or Operator administration came with the role.
        $this->getJson(self::SUPERVISORS)->assertStatus(403);
        $this->getJson(self::OPERATORS)->assertStatus(403);
    }

    public function test_a_supervisor_can_replace_a_senders_entity_through_the_page_endpoint(): void
    {
        $sender = $this->linkedSender($this->alpha, $this->alphaOne, '700601');
        $actor = $this->supervisorOf($this->alpha);
        $before = $sender->user->only(['role', 'email', 'telegram_chat_id', 'password']);

        $this->getJson(self::SENDERS)->assertOk()
            ->assertJsonPath('capabilities.can_sync_entities', true)
            ->assertJsonPath('scope.is_fixed', true);

        $this->putJson(self::SENDERS."/{$sender->id}/entities", [
            'entity_ids' => [$this->alphaTwo->id],
        ])->assertOk();

        $this->assertSame([$this->alphaTwo->id], $this->entityGrants((int) $sender->user_id));
        $this->assertSame($this->alphaTwo->id, $sender->fresh()->entity_id);
        $this->assertSame($this->alpha->id, $sender->fresh()->classification_id);
        $this->assertSame($before, $sender->user->fresh()->only(array_keys($before)));
        $events = DB::table('audit_events')->where('action', 'sender.entities.synced')->get();
        $this->assertCount(1, $events);
        $this->assertSame($actor->id, (int) $events->first()->actor_user_id);
        $this->assertSame('success', $events->first()->result);
    }

    public function test_a_supervisor_transfer_refuses_foreign_destination_and_foreign_sender(): void
    {
        $own = $this->linkedSender($this->alpha, $this->alphaOne, '700602');
        $foreign = $this->linkedSender($this->beta, $this->betaOne, '700603');
        $this->supervisorOf($this->alpha);

        $this->putJson(self::SENDERS."/{$own->id}/entities", [
            'entity_ids' => [$this->betaOne->id],
        ])->assertStatus(422);
        $this->putJson(self::SENDERS."/{$foreign->id}/entities", [
            'entity_ids' => [$this->alphaTwo->id],
        ])->assertStatus(404);

        $this->assertSame([$this->alphaOne->id], $this->entityGrants((int) $own->user_id));
        $this->assertSame([$this->betaOne->id], $this->entityGrants((int) $foreign->user_id));
        $this->assertDatabaseMissing('audit_events', ['action' => 'sender.entities.synced', 'result' => 'success']);
    }

    public function test_a_supervisor_transfer_respects_a_personal_permission_deny(): void
    {
        $sender = $this->linkedSender($this->alpha, $this->alphaOne, '700604');
        $actor = $this->supervisorOf($this->alpha);
        $this->override($actor, P::SENDERS_ENTITIES_MANAGE, P::EFFECT_DENY);

        $this->getJson(self::SENDERS)->assertOk()
            ->assertJsonPath('capabilities.can_sync_entities', false);
        $this->putJson(self::SENDERS."/{$sender->id}/entities", [
            'entity_ids' => [$this->alphaTwo->id],
        ])->assertStatus(403);
        $this->assertSame([$this->alphaOne->id], $this->entityGrants((int) $sender->user_id));
    }

    // ---- fixtures ---------------------------------------------------------------------------------

    /** @return list<string> */
    private function managementKeys(): array
    {
        return [
            P::SENDERS_MANAGE,
            P::SENDERS_ENTITIES_MANAGE,
            P::SENDERS_TELEGRAM_MANAGE,
            P::INTAKE_OPERATORS_MANAGE,
            P::INTAKE_OPERATOR_CLASSIFICATIONS_MANAGE,
            P::INTAKE_OPERATORS_TELEGRAM_MANAGE,
            P::INTAKE_SUPERVISORS_MANAGE,
            P::INTAKE_SUPERVISOR_CLASSIFICATIONS_MANAGE,
            P::INTAKE_SUPERVISORS_TELEGRAM_MANAGE,
        ];
    }

    /**
     * A logged-in, 2FA-fresh person whose authority is exactly these keys.
     *
     * @param  list<string>  $keys
     */
    private function delegate(array $keys, string $email = 'delegate@example.test'): User
    {
        $user = $this->loginFresh($email, self::DELEGATE_ROLE, false);
        foreach ($keys as $key) {
            $this->override($user, $key, P::EFFECT_ALLOW);
        }

        return $user->fresh();
    }

    /** The accounts module's session routes answer a first-party (stateful) request only. */
    private function onTheAccountsApi(): void
    {
        $this->withHeaders(['Referer' => 'http://localhost/']);
    }

    private function override(User $user, string $key, string $effect): void
    {
        DB::table('platform_user_permissions')->updateOrInsert(
            ['user_id' => $user->id, 'permission_id' => DB::table('platform_permissions')->where('key', $key)->value('id')],
            ['effect' => $effect, 'granted_at' => now(), 'created_at' => now(), 'updated_at' => now()],
        );
    }

    /** @return list<string> */
    private function intakeEntries(User $user): array
    {
        $navigation = app(WorkspaceService::class)->for($user->fresh())['navigation'];
        $keys = array_column(array_filter($navigation, static fn (array $i): bool => ($i['section'] ?? null) === 'intake'), 'key');
        $keys = array_values(array_diff($keys, ['intake']));
        sort($keys);

        return $keys;
    }

    /** @param  list<Classification>  $classifications */
    private function operator(string $telegramId, array $classifications, ?User $user = null): IntakeOperator
    {
        $operator = IntakeOperator::create([
            'user_id' => ($user ?? User::factory()->create())->id,
            'telegram_id' => $telegramId,
            'is_active' => true,
            'relay_enabled' => true,
        ]);
        foreach ($classifications as $classification) {
            DB::table('intake_operator_party')->insert([
                'intake_operator_id' => $operator->id,
                'classification_id' => $classification->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $operator;
    }

    /** @return list<int> */
    private function operatorClassificationIds(IntakeOperator $operator): array
    {
        return DB::table('intake_operator_party')
            ->where('intake_operator_id', $operator->id)->whereNotNull('classification_id')
            ->orderBy('classification_id')->pluck('classification_id')
            ->map(static fn ($id): int => (int) $id)->all();
    }

    private function supervisorRecord(Classification $classification, string $telegramId): IntakePartySupervisor
    {
        return IntakePartySupervisor::create([
            'classification_id' => $classification->id,
            'name' => 'مشرف', 'telegram_id' => $telegramId, 'is_active' => true,
        ]);
    }

    private function linkedSupervisorRecord(Classification $classification, string $email): IntakePartySupervisor
    {
        $user = User::factory()->create(['email' => $email, 'role' => User::ROLE_CLASSIFICATION_SUPERVISOR]);
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id, 'classification_id' => $classification->id, 'granted_at' => now(),
        ])->save();
        $record = $this->supervisorRecord($classification, 'pending:'.$user->id);
        $record->forceFill(['user_id' => $user->id])->save();

        return $record->fresh();
    }

    /** @return list<int> */
    private function classificationGrants(int $userId): array
    {
        return UserScopeGrant::query()->where('user_id', $userId)->whereNotNull('classification_id')
            ->orderBy('classification_id')->pluck('classification_id')
            ->map(static fn ($id): int => (int) $id)->all();
    }

    private function linkedSender(Classification $classification, Entity $entity, string $telegramId, ?User $user = null): IntakeSender
    {
        $user ??= User::factory()->create(['email' => "sender-{$telegramId}@example.test", 'role' => User::ROLE_SENDER]);
        $user->forceFill(['telegram_chat_id' => $telegramId])->save();
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id, 'entity_id' => $entity->id, 'granted_at' => now(),
        ])->save();

        $sender = new IntakeSender;
        $sender->forceFill([
            'telegram_id' => $telegramId,
            'label' => 'مرسل',
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
            'user_id' => $user->id,
            'is_active' => true,
        ])->save();

        return $sender->fresh();
    }

    /** @return list<int> */
    private function entityGrants(int $userId): array
    {
        return UserScopeGrant::query()->where('user_id', $userId)->whereNotNull('entity_id')
            ->orderBy('entity_id')->pluck('entity_id')
            ->map(static fn ($id): int => (int) $id)->all();
    }

    private function supervisorOf(Classification $classification): User
    {
        $user = $this->loginFresh('bounded-sup@example.test', User::ROLE_CLASSIFICATION_SUPERVISOR, false);
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id, 'classification_id' => $classification->id, 'granted_at' => now(),
        ])->save();

        return $user;
    }

    private function entity(Classification $classification, string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();

        return $entity->fresh();
    }
}
