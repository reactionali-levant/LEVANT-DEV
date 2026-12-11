<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\ClassificationIntakeConfigService;
use App\Modules\Accounts\Services\UserAssignmentService;
use App\Modules\StarlinkIntake\Models\IntakeGroup;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Every operation the retired Intake Parties page offered, now on the
 * classification.
 *
 * The point of this file is the acceptance question: after the redirect, can an
 * authorised administrator still do everything they could before? A capability
 * that only disappeared from the navigation would pass a "no duplicate page"
 * check and fail here.
 */
final class ClassificationIntakeConfigTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/accounts/master-data/admin/classifications';

    // ---- group ------------------------------------------------------------

    public function test_an_administrator_can_attach_and_detach_the_telegram_group(): void
    {
        $this->adminWithClassificationsPermission();
        $classification = Classification::create(['name' => 'شركة الشام']);
        $group = $this->group();

        $this->postJson(self::BASE."/{$classification->id}/intake-group", ['intake_group_id' => $group->id])
            ->assertOk()
            ->assertJsonPath('intake.group.id', $group->id)
            ->assertJsonPath('intake.routing_ready', true);

        $this->assertSame($group->id, (int) $classification->fresh()->intake_group_id);

        $this->postJson(self::BASE."/{$classification->id}/intake-group", ['intake_group_id' => null])
            ->assertOk()
            ->assertJsonPath('intake.group', null)
            ->assertJsonPath('intake.routing_ready', false);
    }

    public function test_an_unknown_group_is_refused(): void
    {
        $this->adminWithClassificationsPermission();
        $classification = Classification::create(['name' => 'شركة الشام']);

        $this->postJson(self::BASE."/{$classification->id}/intake-group", ['intake_group_id' => 9999])
            ->assertStatus(422)->assertJsonPath('code', 'intake_group_not_found');
    }

    // ---- senders ----------------------------------------------------------

    public function test_an_administrator_can_attach_and_detach_a_sender(): void
    {
        $this->adminWithClassificationsPermission();
        $classification = Classification::create(['name' => 'شركة الشام']);
        $sender = IntakeSender::create(['telegram_id' => '700100', 'label' => 'مرسل', 'is_active' => true]);

        $this->postJson(self::BASE."/{$classification->id}/senders", ['sender_id' => $sender->id])
            ->assertOk()
            ->assertJsonPath('intake.senders.0.id', $sender->id);
        $this->assertSame($classification->id, (int) $sender->fresh()->classification_id);

        $this->deleteJson(self::BASE."/{$classification->id}/senders/{$sender->id}")
            ->assertOk()
            ->assertJsonPath('intake.senders', []);

        // Detaching must not destroy the allow-list entry or its history.
        $this->assertDatabaseHas('intake_senders', ['id' => $sender->id, 'classification_id' => null]);
    }

    // ---- supervisors ------------------------------------------------------

    public function test_an_administrator_can_add_update_and_disable_a_supervisor(): void
    {
        $this->adminWithClassificationsPermission();
        $classification = Classification::create(['name' => 'شركة الشام']);

        $created = $this->postJson(self::BASE."/{$classification->id}/supervisors", [
            'user_id' => $this->supervisorUser('المشرف', '700200')->id,
        ])->assertOk()->json('supervisor');

        $this->assertSame('المشرف', $created['name']);
        $this->assertTrue($created['is_active']);
        $this->assertSame($classification->id, (int) IntakePartySupervisor::query()->findOrFail($created['id'])->classification_id);

        // A user-backed record's name is its user's; only the rota flag moves here.
        $this->patchJson(self::BASE."/{$classification->id}/supervisors/{$created['id']}", ['is_active' => false])
            ->assertOk()->assertJsonPath('supervisor.is_active', false);
        $this->patchJson(self::BASE."/{$classification->id}/supervisors/{$created['id']}", ['is_active' => true])
            ->assertOk()->assertJsonPath('supervisor.is_active', true);

        $this->deleteJson(self::BASE."/{$classification->id}/supervisors/{$created['id']}")
            ->assertOk()->assertJsonPath('supervisor.is_active', false);

        // Disabled, not deleted: approvals it already granted stay attributable.
        $this->assertDatabaseHas('intake_party_supervisors', ['id' => $created['id'], 'is_active' => false]);
    }

    public function test_a_duplicate_supervisor_telegram_id_is_refused(): void
    {
        $this->adminWithClassificationsPermission();
        $classification = Classification::create(['name' => 'شركة الشام']);

        // A compatibility row from before Supervisors had accounts holds the chat.
        $this->legacySupervisor($classification, 'أول', '700200');
        $person = $this->supervisorUser('ثانٍ', '700200');

        $this->postJson(self::BASE."/{$classification->id}/supervisors", ['user_id' => $person->id])
            ->assertStatus(422)->assertJsonPath('code', 'supervisor_already_exists');
    }

    // ---- supervisors are people the platform already knows ------------------
    //
    // The page used to ask an administrator to retype a name and a Telegram id
    // the system already stores against a user, which invents a second identity
    // source for the same person: a typo produced a supervisor the bot could
    // never match, and nothing tied the record to the user who would sign in to
    // approve. Selecting the user instead makes `user_id` the identity and
    // derives the rest from it.

    public function test_a_supervisor_added_by_user_takes_that_users_identity(): void
    {
        $this->adminWithClassificationsPermission();
        $classification = Classification::create(['name' => 'شركة الشام']);
        $person = $this->supervisorUser('سامر', '700900');

        $created = $this->postJson(self::BASE."/{$classification->id}/supervisors", [
            'user_id' => $person->id,
        ])->assertOk()->json('supervisor');

        $this->assertSame('سامر', $created['name'], 'the name was not taken from the user');
        $this->assertSame('700900', $created['telegram_id'], 'the chat id was not taken from the user');

        $row = IntakePartySupervisor::query()->findOrFail($created['id']);
        $this->assertSame($person->id, (int) $row->user_id, 'the record was not linked to the platform user');
        $this->assertSame($classification->id, (int) $row->classification_id);
    }

    public function test_a_user_without_a_telegram_chat_gets_the_reserved_placeholder(): void
    {
        // `telegram_id` is NOT NULL and is the bot's own key. The placeholder is
        // the established shape — no real chat can collide with it and no
        // matcher accepts it, so the record exists to be attributed without
        // becoming reachable.
        $this->adminWithClassificationsPermission();
        $classification = Classification::create(['name' => 'شركة الشام']);
        $person = User::factory()->create([
            'name' => 'بلا تيليجرام', 'telegram_chat_id' => null,
            'role' => User::ROLE_CLASSIFICATION_SUPERVISOR,
        ]);

        $created = $this->postJson(self::BASE."/{$classification->id}/supervisors", [
            'user_id' => $person->id,
        ])->assertOk()->json('supervisor');

        $this->assertSame('pending:'.$person->id, $created['telegram_id']);
    }

    public function test_the_same_user_cannot_be_made_supervisor_twice(): void
    {
        $this->adminWithClassificationsPermission();
        $classification = Classification::create(['name' => 'شركة الشام']);
        $person = $this->supervisorUser('سامر', '700900');

        $this->postJson(self::BASE."/{$classification->id}/supervisors", ['user_id' => $person->id])->assertOk();
        $this->postJson(self::BASE."/{$classification->id}/supervisors", ['user_id' => $person->id])
            ->assertStatus(422)->assertJsonPath('code', 'supervisor_user_already_linked');

        $this->assertSame(1, IntakePartySupervisor::query()->where('user_id', $person->id)->count());
    }

    public function test_a_user_supervising_elsewhere_is_not_offered_a_second_record(): void
    {
        // One record per person, estate-wide. A second one would split their
        // approval history across two primary keys with nothing saying they are
        // the same person.
        $this->adminWithClassificationsPermission();
        $mine = Classification::create(['name' => 'شركة الشام']);
        $other = Classification::create(['name' => 'شركة الفرات']);
        $person = $this->supervisorUser('سامر', '700900');

        $this->postJson(self::BASE."/{$other->id}/supervisors", ['user_id' => $person->id])->assertOk();
        $this->postJson(self::BASE."/{$mine->id}/supervisors", ['user_id' => $person->id])
            ->assertStatus(422)->assertJsonPath('code', 'supervisor_user_already_linked');
    }

    public function test_a_disabled_user_cannot_be_made_a_supervisor(): void
    {
        $this->adminWithClassificationsPermission();
        $classification = Classification::create(['name' => 'شركة الشام']);
        $person = $this->supervisorUser('موقوف', '700901');
        $person->forceFill(['disabled_at' => now()])->save();

        $this->postJson(self::BASE."/{$classification->id}/supervisors", ['user_id' => $person->id])
            ->assertStatus(422)->assertJsonPath('code', 'supervisor_user_not_found');
    }

    public function test_the_options_endpoint_offers_assignable_users_and_hides_linked_ones(): void
    {
        $this->adminWithClassificationsPermission();
        $classification = Classification::create(['name' => 'شركة الشام']);
        $free = $this->supervisorUser('متاح', '700902');
        $taken = $this->supervisorUser('مرتبط', '700903');
        $disabled = $this->supervisorUser('موقوف', '700904');
        $disabled->forceFill(['disabled_at' => now()])->save();

        $this->postJson(self::BASE."/{$classification->id}/supervisors", ['user_id' => $taken->id])->assertOk();

        $users = $this->getJson(self::BASE."/{$classification->id}/intake-options")
            ->assertOk()->json('options.assignable_users');
        $ids = array_column($users, 'id');

        $this->assertContains($free->id, $ids, 'a free user was not offered');
        $this->assertNotContains($taken->id, $ids, 'a user who already supervises was offered again');
        $this->assertNotContains($disabled->id, $ids, 'a disabled user was offered');

        // Enough to tell two people apart, and nothing sensitive.
        $offered = collect($users)->firstWhere('id', $free->id);
        $this->assertSame('متاح', $offered['name']);
        $this->assertSame($free->email, $offered['email']);
        $this->assertSame('700902', $offered['telegram_chat_id']);
        $this->assertArrayNotHasKey('password', $offered);
    }

    // ---- adding a supervisor actually makes them one -------------------------
    //
    // "Add Supervisor" has to mean it. Creating the identity row and leaving the
    // person unable to approve is a button that reports success and does half a
    // job — the approval path needs BOTH a `user_scope_grants` row and the
    // record, and only the record was being written here.

    public function test_a_supervisor_added_here_can_pass_the_real_approval_authorization(): void
    {
        $this->adminWithClassificationsPermission();
        $classification = Classification::create(['name' => 'شركة الشام']);
        $person = $this->supervisorUser('سامر', '700920');

        $this->postJson(self::BASE."/{$classification->id}/supervisors", ['user_id' => $person->id])->assertOk();

        // The real gate, not a re-implementation of it: exactly what
        // SupervisorApprovalController::context() resolves before it will let
        // anybody decide anything.
        $this->assertSame(
            $classification->id,
            app(UserAssignmentService::class)->classificationIdFor($person->fresh()),
            'the supervisor has no usable classification assignment, so every decision would be refused',
        );
        $this->assertTrue(
            IntakePartySupervisor::query()
                ->where('user_id', $person->id)
                ->where('classification_id', $classification->id)
                ->where('is_active', true)->exists(),
            'the approval record the controller looks for is missing',
        );
    }

    public function test_a_supervisor_cannot_reach_another_classification(): void
    {
        // The scope is exactly one branch. The grant names theirs, so the
        // resolver can never answer with somebody else's.
        $this->adminWithClassificationsPermission();
        $mine = Classification::create(['name' => 'شركة الشام']);
        $other = Classification::create(['name' => 'شركة الفرات']);
        $person = $this->supervisorUser('سامر', '700921');

        $this->postJson(self::BASE."/{$mine->id}/supervisors", ['user_id' => $person->id])->assertOk();

        $this->assertNotSame(
            $other->id,
            app(UserAssignmentService::class)->classificationIdFor($person->fresh()),
        );
        $this->assertSame(0, UserScopeGrant::query()
            ->where('user_id', $person->id)->where('classification_id', $other->id)->count());
    }

    public function test_only_the_classification_scope_is_granted(): void
    {
        /*
         * Exactly one grant, at the classification level, and nothing else.
         *
         * No admin flag, no explicit permissions, no entity or place grant, no
         * `view.all`. Becoming a supervisor of one branch is not a promotion.
         */
        $this->adminWithClassificationsPermission();
        $classification = Classification::create(['name' => 'شركة الشام']);
        $person = $this->supervisorUser('سامر', '700922');

        $this->postJson(self::BASE."/{$classification->id}/supervisors", ['user_id' => $person->id])->assertOk();

        $grants = UserScopeGrant::query()->where('user_id', $person->id)->get();
        $this->assertCount(1, $grants);
        $this->assertSame($classification->id, (int) $grants->first()->classification_id);
        $this->assertNull($grants->first()->entity_id);
        $this->assertNull($grants->first()->distribution_place_id);

        $person = $person->fresh();
        $this->assertFalse((bool) $person->is_admin, 'adding a supervisor made somebody an administrator');
        $this->assertSame(User::ROLE_CLASSIFICATION_SUPERVISOR, $person->role, 'the role was changed');
        $this->assertSame(0, DB::table('platform_user_permissions')->where('user_id', $person->id)->count());
    }

    public function test_provisioning_the_same_supervisor_twice_does_not_duplicate_the_grant(): void
    {
        // A user who already carries the right grant keeps exactly one. The
        // approval resolver fails closed on a DUPLICATED assignment, so a second
        // row would lock them out rather than doubling their access.
        $this->adminWithClassificationsPermission();
        $classification = Classification::create(['name' => 'شركة الشام']);
        $person = $this->supervisorUser('سامر', '700923');
        (new UserScopeGrant)->forceFill([
            'user_id' => $person->id, 'classification_id' => $classification->id, 'granted_at' => now(),
        ])->save();

        $this->postJson(self::BASE."/{$classification->id}/supervisors", ['user_id' => $person->id])->assertOk();

        $this->assertSame(1, UserScopeGrant::query()->where('user_id', $person->id)->count());
        $this->assertSame(
            $classification->id,
            app(UserAssignmentService::class)->classificationIdFor($person->fresh()),
        );
    }

    public function test_a_failed_provisioning_rolls_the_supervisor_back(): void
    {
        /*
         * All of it or none of it.
         *
         * A record without a grant is a supervisor who cannot decide; a grant
         * without a record is scope nobody asked for. The classification is
         * deactivated between the check and the write, which is the condition
         * the provisioning refuses on — and the identity row must not survive
         * it.
         */
        $this->adminWithClassificationsPermission();
        $classification = Classification::create(['name' => 'شركة الشام']);
        $person = $this->supervisorUser('سامر', '700924');
        $classification->forceFill(['is_active' => false])->save();

        $this->postJson(self::BASE."/{$classification->id}/supervisors", ['user_id' => $person->id])
            ->assertStatus(422);

        $this->assertSame(0, IntakePartySupervisor::query()->where('user_id', $person->id)->count(),
            'the supervisor record survived a failed provisioning');
        $this->assertSame(0, UserScopeGrant::query()->where('user_id', $person->id)->count(),
            'a scope grant survived a failed provisioning');
    }

    public function test_a_disabled_supervisor_cannot_approve(): void
    {
        // Taking somebody off the rota has to stop them deciding. `is_active`
        // is what ActivationApprovalService checks, so disabling is sufficient
        // and the grant is left alone — it may serve another capability, and
        // deleting it is not this action's business.
        $this->adminWithClassificationsPermission();
        $classification = Classification::create(['name' => 'شركة الشام']);
        $person = $this->supervisorUser('سامر', '700925');

        $created = $this->postJson(self::BASE."/{$classification->id}/supervisors", ['user_id' => $person->id])
            ->assertOk()->json('supervisor');
        $this->deleteJson(self::BASE."/{$classification->id}/supervisors/{$created['id']}")->assertOk();

        $this->assertFalse(
            IntakePartySupervisor::query()
                ->where('user_id', $person->id)->where('is_active', true)->exists(),
            'a deactivated supervisor still presents as approvable',
        );
    }

    public function test_users_who_cannot_become_supervisors_are_counted_and_explained(): void
    {
        /*
         * Not offered, but not silently vanished either.
         *
         * `users.role` is one exclusive column and permissions resolve by
         * joining on it, so converting an employee would strip every
         * role-granted permission they hold. No canonical service converts a
         * role — `invite()`, `finalizeInvitation()`, `linkExistingUser()` and
         * `provisionClassificationScope()` each refuse a non-supervisor. So
         * this page cannot make one, and the honest answer is to say how many
         * people are ineligible and why, rather than showing a short list that
         * looks complete.
         */
        $this->adminWithClassificationsPermission();
        $classification = Classification::create(['name' => 'شركة الشام']);
        $this->supervisorUser('مشرف', '700930');
        User::factory()->create(['name' => 'موظف', 'role' => User::ROLE_EMPLOYEE]);
        User::factory()->create(['name' => 'محاسب', 'role' => User::ROLE_BILLING]);

        $options = $this->getJson(self::BASE."/{$classification->id}/intake-options")
            ->assertOk()->json('options');

        $this->assertSame(
            ['مشرف'],
            array_column($options['assignable_users'], 'name'),
            'only holders of the supervisor role may be selected',
        );
        $this->assertGreaterThanOrEqual(
            2,
            $options['ineligible_user_count'],
            'the people this page cannot add were not reported at all',
        );
        $this->assertSame('role_conflict', $options['ineligible_reason']);
    }

    public function test_a_user_who_is_not_a_supervisor_is_neither_offered_nor_accepted(): void
    {
        /*
         * Becoming a supervisor USER is an invitation — it creates the account
         * with the role. This page decides which branch an existing supervisor
         * covers, and never promotes somebody into the role: changing a role
         * here would silently take away whatever the person's current one
         * grants them, and `replaceAssignment` would delete grants serving it.
         */
        $this->adminWithClassificationsPermission();
        $classification = Classification::create(['name' => 'شركة الشام']);
        $employee = User::factory()->create([
            'name' => 'موظف', 'telegram_chat_id' => '700926', 'role' => User::ROLE_EMPLOYEE,
        ]);

        $offered = $this->getJson(self::BASE."/{$classification->id}/intake-options")
            ->assertOk()->json('options.assignable_users');
        $this->assertNotContains($employee->id, array_column($offered, 'id'));

        $this->postJson(self::BASE."/{$classification->id}/supervisors", ['user_id' => $employee->id])
            ->assertStatus(422)->assertJsonPath('code', 'supervisor_user_role_conflict');
    }

    public function test_a_user_backed_supervisors_identity_cannot_be_edited_by_hand(): void
    {
        /*
         * The drift this whole change exists to prevent.
         *
         * Once `user_id` is set the name and the chat id are copies of the
         * user's, and editing either one independently recreates exactly the
         * two-identities-for-one-person problem selecting a user removed — a
         * record whose chat id no longer matches the account it names is a
         * supervisor the bot cannot match and the web cannot attribute.
         *
         * Refused in the service, not just hidden in the SPA: a hidden control
         * is not a rule.
         */
        $this->adminWithClassificationsPermission();
        $classification = Classification::create(['name' => 'شركة الشام']);
        $person = $this->supervisorUser('سامر', '700910');

        $created = $this->postJson(self::BASE."/{$classification->id}/supervisors", ['user_id' => $person->id])
            ->assertOk()->json('supervisor');

        $this->patchJson(self::BASE."/{$classification->id}/supervisors/{$created['id']}", ['name' => 'اسم آخر'])
            ->assertStatus(422)->assertJsonPath('code', 'supervisor_identity_is_user_backed');
        $this->patchJson(self::BASE."/{$classification->id}/supervisors/{$created['id']}", ['telegram_id' => '999999'])
            ->assertStatus(422)->assertJsonPath('code', 'supervisor_identity_is_user_backed');

        $row = IntakePartySupervisor::query()->findOrFail($created['id']);
        $this->assertSame('سامر', $row->name, 'the copied name drifted from the user');
        $this->assertSame('700910', $row->telegram_id, 'the copied chat id drifted from the user');
    }

    public function test_a_user_backed_supervisor_can_still_be_taken_off_the_rota(): void
    {
        // The control. Refusing identity edits must not freeze the record:
        // `is_active` is not identity, and disabling is how somebody leaves.
        $this->adminWithClassificationsPermission();
        $classification = Classification::create(['name' => 'شركة الشام']);
        $person = $this->supervisorUser('سامر', '700911');

        $created = $this->postJson(self::BASE."/{$classification->id}/supervisors", ['user_id' => $person->id])
            ->assertOk()->json('supervisor');

        $this->patchJson(self::BASE."/{$classification->id}/supervisors/{$created['id']}", ['is_active' => false])
            ->assertOk()->assertJsonPath('supervisor.is_active', false);
        $this->deleteJson(self::BASE."/{$classification->id}/supervisors/{$created['id']}")
            ->assertOk()->assertJsonPath('supervisor.is_active', false);
    }

    public function test_a_legacy_supervisor_can_still_be_repaired_by_hand(): void
    {
        /*
         * The other control, and why this is a rule about linked records rather
         * than about editing.
         *
         * The estate carries pre-selector rows with no `user_id`. Their typed
         * name and chat id are the ONLY identity they have, so correcting a
         * mistyped one is the only repair available — and creating a fresh
         * record instead would detach every approval the old one is named in.
         */
        $this->adminWithClassificationsPermission();
        $classification = Classification::create(['name' => 'شركة الشام']);
        $legacy = $this->legacySupervisor($classification, 'المشرف', '700912');

        $this->patchJson(self::BASE."/{$classification->id}/supervisors/{$legacy->id}", [
            'name' => 'المشرف المصحح', 'telegram_id' => '700913',
        ])->assertOk()->assertJsonPath('supervisor.name', 'المشرف المصحح');

        $row = $legacy->fresh();
        $this->assertSame('700913', $row->telegram_id);
        $this->assertNull($row->user_id);

        // But not onto a chat a person holds: that would be a second identity
        // for one phone (2026-10-16). Their own row is linked on the
        // Supervisor page instead.
        $this->supervisorUser('سامر', '700914');
        $this->patchJson(self::BASE."/{$classification->id}/supervisors/{$legacy->id}", ['telegram_id' => '700914'])
            ->assertStatus(409)->assertJsonPath('code', 'intake_chat_in_use');
        $this->assertSame('700913', $legacy->fresh()->telegram_id);
    }

    public function test_the_config_says_which_supervisors_are_user_backed(): void
    {
        // The SPA hides the manual editor on this flag, so it has to be in the
        // payload rather than inferred from a shape.
        $this->adminWithClassificationsPermission();
        $classification = Classification::create(['name' => 'شركة الشام']);
        $person = $this->supervisorUser('سامر', '700914');

        $this->legacySupervisor($classification, 'قديم', '700915');
        $supervisors = $this->postJson(self::BASE."/{$classification->id}/supervisors", ['user_id' => $person->id])
            ->assertOk()->json('intake.supervisors');

        $byName = collect($supervisors)->keyBy('name');
        $this->assertTrue($byName['سامر']['is_user_backed'], 'a linked supervisor was not marked user-backed');
        $this->assertFalse($byName['قديم']['is_user_backed'], 'a legacy supervisor was marked user-backed');
    }

    public function test_only_a_supervisor_manager_receives_the_assignable_user_directory(): void
    {
        /*
         * `assignable_users` is a platform-wide list of people — name, email
         * and Telegram id. Adding it to an existing options payload must not
         * turn "may view a classification" into "may read the employee
         * directory".
         *
         * It does not: the endpoint already required
         * `master-data.classifications.manage`, which is EXPLICIT_ONLY and is
         * the same permission the supervisor writes demand. This pins that,
         * because the field's exposure now rides on it.
         */
        $actor = $this->adminWithClassificationsPermission();
        $classification = Classification::create(['name' => 'شركة الشام']);
        $this->getJson(self::BASE."/{$classification->id}/intake-options")
            ->assertOk()->assertJsonStructure(['options' => ['assignable_users']]);

        // The same administrator, the same classification, with only the
        // explicit grant taken away. Still an admin, and still refused — the
        // key is EXPLICIT_ONLY and no role confers it.
        DB::table('platform_user_permissions')->where('user_id', $actor->id)->delete();

        $this->getJson(self::BASE."/{$classification->id}/intake-options")->assertStatus(403);
    }

    /**
     * Was: the typed name and chat id still made a Supervisor, for the
     * deprecated party endpoint and older clients. Retired on 2026-10-16 — it
     * made a record with no account behind it, a second editable Telegram id
     * for a person or for nobody. Refused here and in the service the party
     * endpoint calls; nothing is written.
     */
    public function test_the_retired_typed_name_and_telegram_payload_writes_nothing(): void
    {
        $this->adminWithClassificationsPermission();
        $classification = Classification::create(['name' => 'شركة الشام']);

        $this->postJson(self::BASE."/{$classification->id}/supervisors", [
            'name' => 'المشرف', 'telegram_id' => '700905',
        ])->assertStatus(422)->assertJsonPath('code', 'validation_error');

        try {
            app(ClassificationIntakeConfigService::class)->addSupervisor(
                User::query()->where('email', User::ROLE_ADMIN.'-intake-cfg@example.test')->firstOrFail(),
                $classification,
                ['name' => 'المشرف', 'telegram_id' => '700905'],
            );
            $this->fail('the service took a typed Supervisor');
        } catch (\InvalidArgumentException $refused) {
            $this->assertSame('supervisor_requires_user', $refused->getMessage());
        }
        $this->assertSame(0, IntakePartySupervisor::query()->count());
    }

    public function test_a_supervisor_from_another_classification_cannot_be_touched(): void
    {
        $this->adminWithClassificationsPermission();
        $mine = Classification::create(['name' => 'شركة الشام']);
        $other = Classification::create(['name' => 'شركة الفرات']);
        $supervisor = new IntakePartySupervisor;
        $supervisor->forceFill([
            'classification_id' => $other->id, 'name' => 'مشرف', 'telegram_id' => '700300', 'is_active' => true,
        ])->save();

        $this->deleteJson(self::BASE."/{$mine->id}/supervisors/{$supervisor->id}")
            ->assertStatus(422)->assertJsonPath('code', 'supervisor_not_found');
        $this->assertTrue((bool) $supervisor->fresh()->is_active);
    }

    // ---- operators --------------------------------------------------------

    public function test_an_administrator_can_attach_and_detach_an_operator(): void
    {
        $this->adminWithClassificationsPermission();
        $classification = Classification::create(['name' => 'شركة الشام']);
        $operator = IntakeOperator::create(['user_id' => User::factory()->create()->id, 'telegram_id' => '90001']);

        $this->postJson(self::BASE."/{$classification->id}/operators", ['operator_id' => $operator->id])
            ->assertOk()->assertJsonPath('intake.operators.0.id', $operator->id);

        // Attaching twice must not create a duplicate assignment.
        $this->postJson(self::BASE."/{$classification->id}/operators", ['operator_id' => $operator->id])->assertOk();
        $this->assertSame(1, DB::table('intake_operator_party')
            ->where('classification_id', $classification->id)->count());

        $this->deleteJson(self::BASE."/{$classification->id}/operators/{$operator->id}")
            ->assertOk()->assertJsonPath('intake.operators', []);
    }

    // ---- the detail payload -----------------------------------------------

    public function test_the_detail_endpoint_returns_the_whole_intake_configuration(): void
    {
        $this->adminWithClassificationsPermission();
        $classification = Classification::create(['name' => 'شركة الشام']);
        $group = $this->group();
        $classification->forceFill(['intake_group_id' => $group->id])->save();
        IntakeSender::create([
            'telegram_id' => '700100', 'label' => 'مرسل',
            'classification_id' => $classification->id, 'is_active' => true,
        ]);
        $supervisor = new IntakePartySupervisor;
        $supervisor->forceFill([
            'classification_id' => $classification->id, 'name' => 'مشرف',
            'telegram_id' => '700200', 'is_active' => true,
        ])->save();

        $intake = $this->getJson(self::BASE."/{$classification->id}")->assertOk()->json('intake');

        $this->assertSame($group->id, $intake['group']['id']);
        $this->assertSame('-1001234', $intake['group']['telegram_chat_id']);
        $this->assertCount(1, $intake['senders']);
        $this->assertCount(1, $intake['supervisors']);
        $this->assertTrue($intake['routing_ready']);
    }

    public function test_a_non_classification_level_gets_no_intake_block(): void
    {
        $this->adminWithClassificationsPermission();
        $classification = Classification::create(['name' => 'شركة الشام']);
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => 'جهة'])->save();

        $this->assertNull($this->getJson('/api/accounts/master-data/admin/entities/'.$entity->id)
            ->assertOk()->json('intake'));
    }

    // ---- permission separation --------------------------------------------

    public function test_a_hierarchy_manager_cannot_configure_telegram_routing(): void
    {
        // Holds entities/places by role, but not the explicit classifications
        // permission that intake configuration requires.
        $this->loginAs(User::ROLE_ADMIN, grantClassifications: false);
        $classification = Classification::create(['name' => 'شركة الشام']);
        $group = $this->group();

        // 403 from the controller gate, which refuses before the record is even
        // resolved. The service re-checks independently, so a direct service call
        // is refused too — see test_the_service_refuses_a_caller_the_controller_never_saw.
        $this->postJson(self::BASE."/{$classification->id}/intake-group", ['intake_group_id' => $group->id])
            ->assertStatus(403);
        $this->assertNull($classification->fresh()->intake_group_id);

        $this->postJson(self::BASE."/{$classification->id}/supervisors", ['user_id' => $this->supervisorUser('م', '700200')->id])
            ->assertStatus(403);
        $this->assertSame(0, IntakePartySupervisor::query()->count());
    }

    public function test_the_capability_flags_match_what_the_endpoints_allow(): void
    {
        $this->loginAs(User::ROLE_ADMIN, grantClassifications: false);
        $classification = Classification::create(['name' => 'شركة الشام']);

        $capabilities = $this->getJson(self::BASE."/{$classification->id}")->assertOk()->json('capabilities');

        // Hidden controls and refused endpoints must agree, or the UI lies.
        $this->assertFalse($capabilities['can_manage_group']);
        $this->assertFalse($capabilities['can_manage_senders']);
        $this->assertFalse($capabilities['can_manage_supervisors']);
        $this->assertFalse($capabilities['can_manage_operators']);
        // Hierarchy administration is a separate responsibility and still held.
        $this->assertTrue($capabilities['can_create_entity']);
    }

    public function test_billing_cannot_configure_anything(): void
    {
        $this->loginAs(User::ROLE_BILLING, grantClassifications: false);
        $classification = Classification::create(['name' => 'شركة الشام']);

        $this->postJson(self::BASE."/{$classification->id}/supervisors", ['user_id' => $this->supervisorUser('م', '700200')->id])
            ->assertStatus(403);
        $this->postJson(self::BASE."/{$classification->id}/intake-group", ['intake_group_id' => null])
            ->assertStatus(403);
    }

    public function test_an_ordinary_employee_cannot_reach_the_admin_endpoints(): void
    {
        $this->loginAs(User::ROLE_EMPLOYEE, grantClassifications: false);
        $classification = Classification::create(['name' => 'شركة الشام']);

        // The hierarchy itself is readable — the account pickers already show
        // these names. What an employee must not get is the routing
        // configuration, the scope-grant holders, or any control at all.
        // Both sections come back withheld: same shape, no contents, and a
        // flag saying which of "not allowed" and "nothing there" applies.
        $this->getJson(self::BASE."/{$classification->id}")
            ->assertOk()
            ->assertJsonPath('intake', null)
            ->assertJsonPath('intake_withheld', true)
            ->assertJsonPath('users', ['direct' => [], 'inherited' => []])
            ->assertJsonPath('users_withheld', true)
            ->assertJsonPath('capabilities.can_manage_group', false)
            ->assertJsonPath('capabilities.can_manage_senders', false)
            ->assertJsonPath('capabilities.can_manage_supervisors', false)
            ->assertJsonPath('capabilities.can_manage_operators', false)
            ->assertJsonPath('capabilities.can_manage_user_grants', false);

        $this->postJson(self::BASE."/{$classification->id}/operators", ['operator_id' => 1])->assertStatus(403);
        $this->postJson(self::BASE."/{$classification->id}/supervisors", ['user_id' => $this->supervisorUser('م', '700900')->id])->assertStatus(403);
        $this->postJson(self::BASE."/{$classification->id}/intake-group", ['intake_group_id' => null])->assertStatus(403);
    }

    public function test_every_mutation_is_audited(): void
    {
        $this->adminWithClassificationsPermission();
        $classification = Classification::create(['name' => 'شركة الشام']);
        $group = $this->group();

        $this->postJson(self::BASE."/{$classification->id}/intake-group", ['intake_group_id' => $group->id])->assertOk();
        $this->postJson(self::BASE."/{$classification->id}/supervisors", ['user_id' => $this->supervisorUser('م', '700200')->id])->assertOk();

        foreach (['classification.intake_group.changed', 'classification.supervisor.added'] as $action) {
            $this->assertDatabaseHas('audit_events', ['module' => 'accounts', 'action' => $action, 'result' => 'success']);
        }
    }

    // ---- fixtures ---------------------------------------------------------

    private function group(): IntakeGroup
    {
        return IntakeGroup::create([
            'name' => 'مجموعة الاستقبال', 'telegram_chat_id' => '-1001234',
            'thread_new_activation' => 11, 'is_active' => true,
        ]);
    }

    /**
     * Somebody who already holds the supervisor role.
     *
     * The role comes from the invitation that created the account; this page
     * only decides which branch they cover.
     */
    private function supervisorUser(string $name, string $chatId): User
    {
        return User::factory()->create([
            'name' => $name,
            'telegram_chat_id' => $chatId,
            'role' => User::ROLE_CLASSIFICATION_SUPERVISOR,
        ]);
    }

    /** A compatibility Supervisor from before Supervisors had accounts: a typed name and chat, no user. */
    private function legacySupervisor(Classification $classification, string $name, string $chatId): IntakePartySupervisor
    {
        $supervisor = new IntakePartySupervisor;
        $supervisor->forceFill([
            'classification_id' => $classification->id, 'name' => $name,
            'telegram_id' => $chatId, 'is_active' => true,
        ])->save();

        return $supervisor->fresh();
    }

    private function adminWithClassificationsPermission(): User
    {
        return $this->loginAs(User::ROLE_ADMIN, grantClassifications: true);
    }

    private function loginAs(string $role, bool $grantClassifications): User
    {
        $user = User::factory()->create([
            'email' => $role.'-intake-cfg@example.test',
            'role' => $role,
            'is_admin' => $role === User::ROLE_ADMIN,
            'password' => 'CorrectHorse99',
        ]);

        if ($grantClassifications) {
            $permissionId = DB::table('platform_permissions')
                ->where('key', PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE)->value('id');
            DB::table('platform_user_permissions')->insert([
                'user_id' => $user->id, 'permission_id' => $permissionId,
                'granted_by_user_id' => $user->id, 'granted_at' => now(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $service = app(TwoFactorService::class);
        $payload = $service->beginSetup($user);
        $service->confirmSetup($user, $this->totpCodeFor($payload['secret']));

        $user = $user->fresh();
        $this->actingAs($user);
        $this->withSession(['2fa_verified_at' => time()]);
        $this->withHeaders(['Referer' => 'http://localhost/']);

        return $user;
    }

    private function totpCodeFor(string $secret): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $b32 = strtoupper((string) preg_replace('/[^A-Z2-7]/i', '', $secret));
        $out = '';
        $buf = 0;
        $bits = 0;
        for ($i = 0, $n = strlen($b32); $i < $n; $i++) {
            $buf = ($buf << 5) | strpos($alphabet, $b32[$i]);
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($buf >> $bits) & 0xFF);
            }
        }
        $h = hash_hmac('sha1', pack('N*', 0).pack('N*', (int) floor(time() / 30)), $out, true);
        $o = ord($h[strlen($h) - 1]) & 0x0F;
        $v = ((ord($h[$o]) & 0x7F) << 24) | ((ord($h[$o + 1]) & 0xFF) << 16)
            | ((ord($h[$o + 2]) & 0xFF) << 8) | (ord($h[$o + 3]) & 0xFF);

        return str_pad((string) ($v % 1000000), 6, '0', STR_PAD_LEFT);
    }
}
