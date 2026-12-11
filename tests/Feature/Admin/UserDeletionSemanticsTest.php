<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkHelper\Models\TelegramUser;
use App\Modules\StarlinkHelper\Models\UserStarlinkAccount;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Identity\SenderIdentityService;
use App\Platform\Admin\UserDeletionService;
use App\Platform\Audit\AuditEvent;
use App\Platform\Auth\Models\UserInvite;
use App\Platform\Auth\Services\PlatformPermissionService as P;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/**
 * What deleting a user may destroy, and what refuses it.
 *
 * ## The boundary, and what it replaced
 *
 * Deletion used to be refused by HISTORY: anybody who had filed a request,
 * changed one's status, imported a workbook, posted an announcement or sat on
 * a RESTRICT key could never be deleted, because removing the row would have
 * erased or broken that history. Every person who had used the platform was
 * undeletable (owner report, 2026-10-15). The tests that pinned that rule are
 * rewritten here, not removed: each now asserts the history SURVIVES a delete,
 * which is what the old refusal was protecting.
 *
 * Deletion now keeps the row as a tombstone (`UserDeletionService`) and strips
 * everything that made it somebody who can act. It is refused only by work
 * still WAITING on the person, and by an Intake identity the administrator
 * may not manage.
 */
final class UserDeletionSemanticsTest extends TestCase
{
    use RefreshDatabase;

    private const CHAT = '4100';

    // ---- live work refuses ----------------------------------------------------

    public function test_an_open_failure_question_addressed_to_them_refuses_and_changes_nothing(): void
    {
        $admin = $this->admin();
        $target = $this->disabled('billing-q@example.test');
        $target->createToken('kept', ['*']);
        $job = $this->job();
        $this->failurePrompt($job, $target, 'ready');

        $this->loginVerified($admin);
        $this->deleteJson("/api/platform/admin/users/{$target->id}")
            ->assertStatus(409)
            ->assertJsonPath('code', 'user_delete_blocked')
            ->assertJsonPath('blockers.0.type', 'activation_failure_question');

        // A refusal is whole.
        $fresh = $target->fresh();
        $this->assertNull($fresh->deleted_at);
        $this->assertSame('billing-q@example.test', $fresh->email);
        $this->assertSame(1, PersonalAccessToken::where('tokenable_id', $target->id)->count());
        $this->assertDatabaseHas('audit_events', ['action' => 'user.delete_blocked', 'result' => 'denied']);
    }

    public function test_a_running_attempt_they_hold_refuses(): void
    {
        $admin = $this->admin();
        $target = $this->disabled('holder@example.test');
        $job = $this->job();
        $job->forceFill(['held_by_user_id' => $target->id])->save();

        $this->assertBlockedBy($admin, $target, 'activation_in_progress');
    }

    public function test_a_running_attempt_whose_button_they_claimed_refuses(): void
    {
        $admin = $this->admin();
        $target = $this->disabled('claimer@example.test');
        $job = $this->job();
        $this->action($job, $target);

        $this->assertBlockedBy($admin, $target, 'activation_in_progress');
    }

    /**
     * Was «an operator identity blocks deletion». The identity alone no longer
     * does — it is retired below — but an OPEN request it owns would be left
     * with nobody working it, so that still refuses.
     */
    public function test_an_open_request_their_operator_owns_refuses(): void
    {
        $admin = $this->admin();
        $target = $this->disabled('op@example.test');
        $operator = IntakeOperator::create(['user_id' => $target->id, 'telegram_id' => '9001']);
        $submission = $this->submissionBy(null, 'DELC2345');
        $submission->forceFill(['owner_operator_id' => $operator->id])->save();

        $this->assertBlockedBy($admin, $target, 'owned_open_requests');
        $this->assertSame($operator->id, (int) $submission->fresh()->owner_operator_id);
    }

    public function test_a_supplier_handoff_they_opened_that_still_waits_refuses(): void
    {
        $admin = $this->admin();
        $target = $this->disabled('handoff@example.test');
        $this->handoff($target, decided: false);

        $this->assertBlockedBy($admin, $target, 'supplier_handoff_open');
    }

    public function test_a_supplier_task_they_opened_that_still_waits_refuses(): void
    {
        $admin = $this->admin();
        $target = $this->disabled('task@example.test');
        $this->supplierTask($target, open: true);

        $this->assertBlockedBy($admin, $target, 'supplier_task_open');
    }

    public function test_the_same_work_once_finished_does_not_refuse_and_stays_attributed(): void
    {
        $admin = $this->admin();
        $target = $this->disabled('finished@example.test');
        $closedJob = $this->job(ActivationStatus::Activated);
        $closedJob->forceFill(['held_by_user_id' => $target->id, 'processed_by_user_id' => $target->id])->save();
        $this->failurePrompt($this->job(ActivationStatus::Failed, 'REQF0002', '4PBA05918911', 'S2'), $target, 'consumed');
        $operator = IntakeOperator::create(['user_id' => $target->id, 'telegram_id' => '9002']);
        $done = $this->submissionBy(null, 'DELD2345');
        $done->forceFill(['owner_operator_id' => $operator->id, 'status' => IntakeSubmission::STATUS_DONE])->save();
        $this->handoff($target, decided: true);
        $this->supplierTask($target, open: false);

        $this->loginVerified($admin);
        $this->deleteJson("/api/platform/admin/users/{$target->id}")->assertOk();

        $this->assertNotNull($target->fresh()->deleted_at);
        $this->assertSame($target->id, (int) $closedJob->fresh()->processed_by_user_id);
        $this->assertSame($operator->id, (int) $done->fresh()->owner_operator_id);
        $this->assertSame(1, DB::table('intake_supplier_handoffs')->where('requested_by_user_id', $target->id)->count());
        $this->assertSame(1, DB::table('intake_supplier_tasks')->where('requested_by_user_id', $target->id)->count());
        $this->assertSame(1, DB::table('intake_activation_failure_prompts')->where('billing_user_id', $target->id)->count());
    }

    public function test_an_identity_the_administrator_may_not_manage_refuses(): void
    {
        $admin = $this->admin();
        $target = $this->disabled('withheld@example.test', User::ROLE_SENDER);
        $this->senderRowFor($target, active: true);
        // A per-person deny on the Sender record key wins over the admin role,
        // here as on the Sender page: deleting the person is not a way round it.
        $this->rowOverride($admin, P::SENDERS_MANAGE, P::EFFECT_DENY);

        $this->assertBlockedBy($admin, $target, 'identity_not_manageable');
        $this->assertTrue((bool) IntakeSender::query()->where('user_id', $target->id)->value('is_active'));
    }

    public function test_the_refusal_is_arabic_and_names_the_reasons(): void
    {
        $admin = $this->admin();
        $target = $this->disabled('reasons@example.test');
        $this->handoff($target, decided: false);

        $this->loginVerified($admin);
        $body = $this->deleteJson("/api/platform/admin/users/{$target->id}")->assertStatus(409)->json();

        // The SPA renders `message` verbatim when it is Arabic prose.
        $this->assertMatchesRegularExpression('/\p{Arabic}/u', (string) $body['message']);
        $this->assertDoesNotMatchRegularExpression('/^[a-z0-9]+(_[a-z0-9]+)+$/', trim((string) $body['message']));
        $this->assertSame([['type' => 'supplier_handoff_open', 'count' => 1]], $body['blockers']);
    }

    // ---- history does not refuse, and survives -------------------------------

    /**
     * Was «a RESTRICT reference is refused as a conflict». The 500 it fixed
     * cannot return — the row is never removed — and the reconciliation it
     * protected is kept, attributed.
     */
    public function test_a_restrict_reference_no_longer_refuses_and_is_kept(): void
    {
        $admin = $this->admin();
        $target = $this->disabled('recon@example.test');
        DB::table('intake_activation_reconciliations')->insert([
            'activation_delivery_id' => null, 'completion_delivery_id' => null, 'actor_user_id' => $target->id,
            'previous_status' => 'sending', 'decision' => 'confirmed_delivered', 'evidence_note' => 'قرار مطابقة',
            'reconciled_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->loginVerified($admin);
        $this->deleteJson("/api/platform/admin/users/{$target->id}")->assertOk();

        $this->assertSame($target->id, (int) DB::table('intake_activation_reconciliations')->value('actor_user_id'));
    }

    /** Was «request history blocks deletion». It is now kept, named. */
    public function test_request_authorship_and_status_attribution_survive_and_still_name_them(): void
    {
        $admin = $this->admin();
        $target = $this->disabled('filer@example.test');
        $filed = $this->submissionBy($target, 'DELB2345');
        $other = $this->submissionBy(null, 'DELE2345');
        $other->forceFill(['status_updated_by_user_id' => $target->id])->save();
        $name = $target->name;

        $this->loginVerified($admin);
        $this->deleteJson("/api/platform/admin/users/{$target->id}")->assertOk();

        $this->assertSame(2, IntakeSubmission::count());
        $this->assertSame($target->id, (int) $filed->fresh()->created_by_user_id);
        $this->assertSame($target->id, (int) $other->fresh()->status_updated_by_user_id);
        $this->assertSame($name, $filed->fresh()->createdByUser?->name, 'the history no longer names them');
    }

    /** Was «import history blocks deletion». A cascade would have erased it; a tombstone keeps it. */
    public function test_import_history_and_announcements_survive(): void
    {
        $admin = $this->admin();
        $target = $this->disabled('imp@example.test');
        DB::table('account_import_batches')->insert([
            'reference' => 'IMP-DEL-1', 'actor_user_id' => $target->id, 'mode' => 'upsert', 'status' => 'applied',
            'storage_key' => 'imports/none.xlsx', 'file_hash' => str_repeat('a', 64), 'original_filename' => 'accounts.xlsx',
            'summary' => '{}', 'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('intake_announcements')->insert([
            'created_by_user_id' => $target->id, 'text' => 'إعلان', 'status' => 'sent',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->loginVerified($admin);
        $this->deleteJson("/api/platform/admin/users/{$target->id}")->assertOk();

        $this->assertSame(1, DB::table('account_import_batches')->where('actor_user_id', $target->id)->count());
        $this->assertSame(1, DB::table('intake_announcements')->where('created_by_user_id', $target->id)->count());
    }

    // ---- what goes with the account -------------------------------------------

    public function test_they_cannot_sign_in_again(): void
    {
        $admin = $this->admin();
        $target = $this->disabled('gone@example.test');
        $target->forceFill(['password' => 'CorrectHorse99'])->save();

        $this->loginVerified($admin);
        $this->deleteJson("/api/platform/admin/users/{$target->id}")->assertOk();
        $tombstone = $target->fresh();

        $this->assertStringEndsWith('@'.UserDeletionService::TOMBSTONE_DOMAIN, $tombstone->email);
        $this->assertFalse(Hash::check('CorrectHorse99', $tombstone->password), 'the old password still opens the account');
        $this->assertTrue($tombstone->isDisabled());
        $this->assertTrue($tombstone->isDeleted());

        auth()->guard('web')->logout();
        $this->flushSession();
        $this->postJson('/api/platform/login', ['email' => 'gone@example.test', 'password' => 'CorrectHorse99'])
            ->assertStatus(422)->assertJsonPath('code', 'invalid_credentials');
        $this->postJson('/api/platform/login', ['email' => $tombstone->email, 'password' => 'CorrectHorse99'])
            ->assertStatus(422)->assertJsonPath('code', 'invalid_credentials');
    }

    public function test_tokens_pairing_codes_and_sessions_are_ended(): void
    {
        config()->set('session.driver', 'database');
        $admin = $this->admin();
        $target = $this->disabled('tokens@example.test');
        $target->createToken('extension', ['*']);
        DB::table('pairing_codes')->insert([
            'user_id' => $target->id, 'code_hash' => hash('sha256', 'pair'), 'expires_at' => now()->addMinutes(5),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('sessions')->insert([
            'id' => Str::random(40), 'user_id' => $target->id, 'ip_address' => '127.0.0.1', 'user_agent' => 'test',
            'payload' => base64_encode('x'), 'last_activity' => time(),
        ]);

        $this->loginVerified($admin);
        $body = $this->deleteJson("/api/platform/admin/users/{$target->id}")->assertOk()->json();

        $this->assertSame(0, PersonalAccessToken::where('tokenable_id', $target->id)->count());
        $this->assertSame(0, DB::table('pairing_codes')->where('user_id', $target->id)->count());
        $this->assertSame(0, DB::table('sessions')->where('user_id', $target->id)->count());
        $this->assertContains(['type' => 'sign_in_tokens', 'count' => 2], $body['removed']);
    }

    public function test_two_factor_and_the_telegram_link_are_removed(): void
    {
        $admin = $this->admin();
        $target = $this->disabled('tg@example.test');
        $this->enrol($target);
        $target->forceFill(['telegram_chat_id' => self::CHAT, 'telegram_linked_at' => now()])->save();
        TelegramUser::create(['telegram_id' => self::CHAT, 'user_id' => $target->id]);

        $this->loginVerified($admin);
        $this->deleteJson("/api/platform/admin/users/{$target->id}")->assertOk();

        $tombstone = $target->fresh();
        $this->assertNull($tombstone->telegram_chat_id);
        $this->assertFalse($tombstone->hasTwoFactorEnrolled());
        $this->assertSame(0, DB::table('user_two_factor')->where('user_id', $target->id)->count());
        $this->assertSame(0, DB::table('recovery_codes')->where('user_id', $target->id)->count());
        $this->assertSame(0, TelegramUser::where('user_id', $target->id)->count());
    }

    /** Was «a user with only scope grants is deleted»: still true, as a tombstone. */
    public function test_grants_explicit_permissions_and_mailbox_access_are_removed(): void
    {
        $admin = $this->admin();
        $target = $this->disabled('plain@example.test');
        $entity = $this->entity();
        (new UserScopeGrant)->forceFill([
            'user_id' => $target->id, 'scope_key' => 'e:'.$entity->id, 'entity_id' => $entity->id, 'granted_at' => now(),
        ])->save();
        $this->rowOverride($target, P::ACTIVATIONS_RECOVER, P::EFFECT_ALLOW);
        UserStarlinkAccount::create(['user_id' => $target->id, 'pattern' => 'foo@example.test', 'pattern_lc' => 'foo@example.test', 'is_wildcard' => false]);

        $this->loginVerified($admin);
        $body = $this->deleteJson("/api/platform/admin/users/{$target->id}")->assertOk()->json();

        $this->assertSame(0, UserScopeGrant::where('user_id', $target->id)->count());
        $this->assertSame(0, DB::table('platform_user_permissions')->where('user_id', $target->id)->count());
        $this->assertSame(0, UserStarlinkAccount::where('user_id', $target->id)->count());
        $this->assertEqualsCanonicalizing(
            ['scope_grants', 'explicit_permissions', 'account_access'],
            array_column($body['removed'], 'type'),
        );
    }

    /**
     * A retired identity of a deleted user cannot be put back on duty.
     *
     * Its row keeps the `pending:` placeholder, which reads as "no chat" — the
     * same as the tombstone's — so the Sender page's agreement check passed and
     * reactivating it cleared the tombstone's `disabled_at`. The check now
     * refuses a deleted user outright; the Sender page answers that the
     * person is not found.
     */
    public function test_a_retired_identity_of_a_deleted_user_cannot_be_put_back_on_duty(): void
    {
        $admin = $this->admin();
        $target = $this->disabled('revived@example.test', User::ROLE_SENDER);
        $sender = $this->senderRowFor($target, active: true);

        $this->loginVerified($admin);
        $this->deleteJson("/api/platform/admin/users/{$target->id}")->assertOk();

        try {
            app(SenderIdentityService::class)->setActive($admin->fresh(), $sender->id, true);
            $this->fail('a deleted user\'s Sender identity went back on duty');
        } catch (\InvalidArgumentException $refused) {
            $this->assertSame('user_not_found', $refused->getMessage());
        }

        $this->assertFalse((bool) $sender->fresh()->is_active);
        $this->assertNotNull($target->fresh()->disabled_at);
    }

    /**
     * The deleted flag, not only the disabled one, keeps a tombstone out:
     * whatever clears `disabled_at`, the account still cannot act.
     */
    public function test_a_tombstone_stays_unable_to_act_if_its_disabled_flag_is_cleared(): void
    {
        $admin = $this->admin();
        $target = $this->disabled('cleared@example.test', User::ROLE_SENDER);

        $this->loginVerified($admin);
        $this->deleteJson("/api/platform/admin/users/{$target->id}")->assertOk();
        $target->fresh()->forceFill(['disabled_at' => null])->save();

        $tombstone = $target->fresh();
        $this->assertTrue($tombstone->isDisabled());
        $permissions = app(P::class);
        $roleKeys = $permissions->roleKeys(User::ROLE_SENDER);
        $this->assertNotSame([], $roleKeys, 'the control: the Sender role confers something');
        foreach ($roleKeys as $key) {
            $this->assertFalse($permissions->allows($tombstone, $key), "the tombstone still holds {$key}");
        }
    }

    public function test_a_role_confers_nothing_on_a_tombstone(): void
    {
        $admin = $this->admin();
        $target = $this->disabled('role@example.test', User::ROLE_ADMIN);
        $target->forceFill(['is_admin' => true])->save();

        $this->loginVerified($admin);
        $this->deleteJson("/api/platform/admin/users/{$target->id}")->assertOk();

        $tombstone = $target->fresh();
        $this->assertFalse((bool) $tombstone->is_admin);
        $this->assertFalse(app(P::class)->allows($tombstone, P::ACCOUNTS_VIEW_ALL));
        // The control: the same role on a living admin still confers it.
        $this->assertTrue(app(P::class)->allows($admin->fresh(), P::ACCOUNTS_VIEW_ALL));
    }

    /** Was «a pending invitation they issued is removed with them and disclosed». Unchanged, plus: an accepted one is history. */
    public function test_pending_invitations_they_issued_are_removed_and_accepted_ones_kept(): void
    {
        $admin = $this->admin();
        $target = $this->disabled('inviter@example.test');
        $this->invite($target, 'pending@example.test', accepted: false);
        $this->invite($target, 'accepted@example.test', accepted: true);

        $this->loginVerified($admin);
        $body = $this->deleteJson("/api/platform/admin/users/{$target->id}")->assertOk()->json();

        $this->assertSame(['accepted@example.test'], UserInvite::query()->pluck('email')->all());
        $this->assertContains(['type' => 'pending_invites', 'count' => 1], $body['removed']);
    }

    // ---- Intake identities and conversations -----------------------------------

    /** Was «a sender identity blocks deletion instead of leaving an orphan row». It is retired instead — kept, linked, inactive. */
    public function test_their_intake_identities_are_retired_through_their_own_services(): void
    {
        $admin = $this->admin();
        $target = $this->disabled('identities@example.test', User::ROLE_SENDER);
        $target->forceFill(['telegram_chat_id' => self::CHAT, 'telegram_linked_at' => now()])->save();
        $sender = $this->senderRowFor($target, active: true);
        $operator = IntakeOperator::create(['user_id' => $target->id, 'telegram_id' => self::CHAT]);

        $this->loginVerified($admin);
        $body = $this->deleteJson("/api/platform/admin/users/{$target->id}")->assertOk()->json();

        $sender = $sender->fresh();
        $operator = $operator->fresh();
        $this->assertFalse((bool) $sender->is_active);
        $this->assertFalse((bool) $operator->is_active);
        $this->assertSame($target->id, (int) $sender->user_id, 'an orphan allow-list row was left behind');
        $this->assertSame('pending:'.$target->id, $sender->telegram_id);
        $this->assertSame('pending:'.$target->id, $operator->telegram_id);
        $this->assertEqualsCanonicalizing(['intake_sender', 'intake_operator'], array_column($body['retired'], 'type'));
        // Each through its own service, under its own audit name.
        $this->assertDatabaseHas('audit_events', ['action' => 'sender.disabled']);
        $this->assertDatabaseHas('audit_events', ['action' => 'sender.telegram.unlinked']);
        $this->assertDatabaseHas('audit_events', ['action' => 'intake.operator.updated']);
    }

    /**
     * An Operator row that drifted onto a chat before the rows followed their
     * user (2026-10-16), whose user has none. Unlinking the user moves every
     * row with the user's chat — and with no chat to unlink it moves nothing,
     * so only the Operator's own release frees that chat for somebody else.
     */
    public function test_a_drifted_operator_row_releases_its_chat_when_its_user_has_none(): void
    {
        $admin = $this->admin();
        $target = $this->disabled('operator-only@example.test', User::ROLE_EMPLOYEE);
        $operator = IntakeOperator::create(['user_id' => $target->id, 'telegram_id' => self::CHAT]);
        $this->assertNull($target->fresh()->telegram_chat_id, 'control: the user holds no chat');

        $this->loginVerified($admin);
        $body = $this->deleteJson("/api/platform/admin/users/{$target->id}")->assertOk()->json();

        $operator = $operator->fresh();
        $this->assertFalse((bool) $operator->is_active);
        $this->assertSame('pending:'.$target->id, $operator->telegram_id, 'the deleted Operator still holds the chat');
        $this->assertSame(['intake_operator'], array_column($body['retired'], 'type'));
        $this->assertTrue((bool) AuditEvent::query()->where('action', 'intake.operator.updated')->get()
            ->contains(fn (AuditEvent $e): bool => ($e->metadata['telegram_released'] ?? false) === true));
    }

    public function test_a_supervisor_identity_is_retired_too(): void
    {
        $admin = $this->admin();
        $target = $this->disabled('sup@example.test', User::ROLE_CLASSIFICATION_SUPERVISOR);
        $target->forceFill(['telegram_chat_id' => self::CHAT, 'telegram_linked_at' => now()])->save();
        $supervisor = IntakePartySupervisor::create([
            'classification_id' => Classification::create(['name' => 'تصنيف المشرف'])->id,
            'name' => 'مشرف', 'telegram_id' => self::CHAT, 'is_active' => true,
        ]);
        $supervisor->forceFill(['user_id' => $target->id])->save();

        $this->loginVerified($admin);
        $this->deleteJson("/api/platform/admin/users/{$target->id}")->assertOk();

        $this->assertFalse((bool) $supervisor->fresh()->is_active);
        $this->assertSame('pending:'.$target->id, $supervisor->fresh()->telegram_id);
        $this->assertDatabaseHas('audit_events', ['action' => 'supervisor.disabled']);
    }

    public function test_an_unfinished_conversation_is_cleaned_and_their_requests_are_not(): void
    {
        $admin = $this->admin();
        $target = $this->disabled('draft@example.test');
        $target->forceFill(['telegram_chat_id' => self::CHAT, 'telegram_linked_at' => now()])->save();
        IntakeConversation::create([
            'telegram_id' => self::CHAT, 'command' => 'fault', 'step' => 'ask_identifier', 'collected' => [], 'expires_at' => now()->addMinutes(10),
        ]);
        $filed = $this->submissionBy($target, 'DELF2345');
        $filed->forceFill(['sender_telegram_id' => self::CHAT])->save();

        $this->loginVerified($admin);
        $this->deleteJson("/api/platform/admin/users/{$target->id}")->assertOk();

        $this->assertSame(0, IntakeConversation::where('telegram_id', self::CHAT)->count());
        $this->assertNotNull($filed->fresh(), 'a submitted request was cleaned with the draft');
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $filed->fresh()->status);
    }

    // ---- never chosen again, and their address and chat are free ------------

    public function test_they_are_gone_from_every_list_and_every_per_person_page(): void
    {
        $admin = $this->admin();
        $target = $this->disabled('hidden@example.test');

        $this->loginVerified($admin);
        $this->deleteJson("/api/platform/admin/users/{$target->id}")->assertOk();

        $this->assertNotContains($target->id, array_column($this->getJson('/api/platform/admin/users')->assertOk()->json('users'), 'id'));
        $this->getJson("/api/platform/admin/users/{$target->id}")->assertNotFound();
        $this->getJson("/api/platform/admin/users/{$target->id}/deletion-impact")->assertNotFound();
        $this->postJson("/api/platform/admin/users/{$target->id}/enable")->assertNotFound();
        $this->postJson("/api/platform/admin/users/{$target->id}/reset-password")->assertNotFound();
        $this->deleteJson("/api/platform/admin/users/{$target->id}")->assertNotFound();
        // Asked by somebody who may manage explicit permissions, so the answer
        // is about the person and not about the asker.
        $this->rowOverride($admin, P::PERMISSIONS_MANAGE, P::EFFECT_ALLOW);
        $this->getJson("/api/platform/admin/users/{$target->id}/explicit-permissions")->assertNotFound();
        $this->postJson("/api/platform/admin/users/{$target->id}/explicit-permissions", ['permission' => P::ACTIVATIONS_RECOVER])
            ->assertNotFound();
        // A refused page revived nothing.
        $this->assertNotNull($target->fresh()->deleted_at);
        $this->assertNotNull($target->fresh()->disabled_at);
    }

    public function test_they_cannot_be_chosen_for_an_identity(): void
    {
        $admin = $this->admin();
        $target = $this->disabled('picker@example.test');
        $target->forceFill(['name' => 'Picker Person'])->save();
        // The control: a living person by the same name IS offered.
        $living = User::factory()->create(['email' => 'picker-two@example.test', 'name' => 'Picker Other', 'role' => User::ROLE_EMPLOYEE]);

        $this->loginVerified($admin);
        $this->deleteJson("/api/platform/admin/users/{$target->id}")->assertOk();

        $offered = array_column($this->getJson('/api/platform/admin/intake/operators/eligible-users?search=Picker')->assertOk()->json('users'), 'id');
        $this->assertContains($living->id, $offered);
        $this->assertNotContains($target->id, $offered);
        $this->assertNotContains($target->id, array_column($this->getJson('/api/platform/admin/users?q=Picker')->assertOk()->json('users'), 'id'));
    }

    public function test_their_address_and_chat_can_be_given_to_somebody_new(): void
    {
        $admin = $this->admin();
        $target = $this->disabled('reuse@example.test');
        $target->forceFill(['telegram_chat_id' => self::CHAT, 'telegram_linked_at' => now()])->save();

        $this->loginVerified($admin);
        $this->deleteJson("/api/platform/admin/users/{$target->id}")->assertOk();

        $this->postJson('/api/platform/admin/users/invite', ['email' => 'reuse@example.test', 'role' => User::ROLE_EMPLOYEE])
            ->assertCreated();
        $newcomer = User::factory()->create(['email' => 'newcomer@example.test', 'role' => User::ROLE_EMPLOYEE]);
        $this->postJson("/api/platform/admin/users/{$newcomer->id}/telegram", ['telegram_chat_id' => self::CHAT])->assertOk();
        $this->assertSame(self::CHAT, $newcomer->fresh()->telegram_chat_id);
    }

    // ---- the preview -----------------------------------------------------------

    public function test_the_preview_is_the_answer_the_delete_acts_on_and_changes_nothing(): void
    {
        $admin = $this->admin();
        $target = $this->disabled('preview@example.test');
        $target->createToken('t', ['*']);
        $handoff = $this->handoff($target, decided: false);

        $this->loginVerified($admin);
        $this->getJson("/api/platform/admin/users/{$target->id}/deletion-impact")->assertOk()
            ->assertJsonPath('impact.can_delete', false)
            ->assertJsonPath('impact.blockers', [['type' => 'supplier_handoff_open', 'count' => 1]])
            ->assertJsonPath('impact.removed', [['type' => 'sign_in_tokens', 'count' => 1]]);
        $this->assertNull($target->fresh()->deleted_at);

        DB::table('intake_supplier_handoffs')->where('id', $handoff)->update(['active_slot' => null, 'status' => 'declined']);
        $this->getJson("/api/platform/admin/users/{$target->id}/deletion-impact")->assertOk()
            ->assertJsonPath('impact.can_delete', true)
            ->assertJsonPath('impact.blockers', []);
        $this->assertSame(1, PersonalAccessToken::where('tokenable_id', $target->id)->count(), 'the preview removed something');
    }

    // ---- unchanged guards ----------------------------------------------------

    public function test_the_existing_guards_are_unchanged(): void
    {
        $admin = $this->admin();
        $enabled = User::factory()->create(['email' => 'live@example.test', 'role' => User::ROLE_EMPLOYEE]);

        $this->loginVerified($admin);
        $this->deleteJson("/api/platform/admin/users/{$enabled->id}")
            ->assertStatus(422)->assertJsonPath('code', 'must_disable_first');
        $this->deleteJson("/api/platform/admin/users/{$admin->id}")
            ->assertStatus(422)->assertJsonPath('code', 'cannot_self');
        $this->assertNull($enabled->fresh()->deleted_at);
    }

    public function test_a_non_admin_cannot_delete_a_user(): void
    {
        $employee = User::factory()->create(['email' => 'emp@example.test', 'role' => User::ROLE_EMPLOYEE]);
        $this->enrol($employee);
        $target = $this->disabled('victim@example.test');

        $this->loginVerified($employee->fresh());
        $this->deleteJson("/api/platform/admin/users/{$target->id}")->assertStatus(403);
        $this->getJson("/api/platform/admin/users/{$target->id}/deletion-impact")->assertStatus(403);

        $this->assertNull($target->fresh()->deleted_at);
    }

    public function test_the_last_permission_manager_still_cannot_be_disabled_so_cannot_be_deleted(): void
    {
        $admin = $this->admin();
        $manager = User::factory()->create(['email' => 'manager@example.test', 'role' => User::ROLE_EMPLOYEE]);
        $this->rowOverride($manager, P::PERMISSIONS_MANAGE, P::EFFECT_ALLOW);

        $this->loginVerified($admin);
        $this->postJson("/api/platform/admin/users/{$manager->id}/disable")
            ->assertStatus(409)->assertJsonPath('code', 'last_permission_manager');
        $this->deleteJson("/api/platform/admin/users/{$manager->id}")
            ->assertStatus(422)->assertJsonPath('code', 'must_disable_first');
        $this->assertNull($manager->fresh()->deleted_at);
    }

    // ---- fixtures ------------------------------------------------------------

    private function assertBlockedBy(User $admin, User $target, string $type): void
    {
        $this->loginVerified($admin);
        $this->deleteJson("/api/platform/admin/users/{$target->id}")
            ->assertStatus(409)
            ->assertJsonPath('code', 'user_delete_blocked')
            ->assertJsonPath('blockers', [['type' => $type, 'count' => 1]]);

        $this->assertNull($target->fresh()->deleted_at);
        $this->assertNotSame(UserDeletionService::TOMBSTONE_DOMAIN, Str::after((string) $target->fresh()->email, '@'));
    }

    private function job(
        ActivationStatus $status = ActivationStatus::Pending,
        string $reference = 'REQF0001',
        string $serial = '4PBA05918910',
        string $accountNumber = 'S1',
    ): IntakeActivationJob {
        $classification = Classification::query()->firstOrCreate(['name' => 'شركة الشام']);
        $account = StarlinkAccount::createWithNumber(['account_number' => $accountNumber]);
        $submission = IntakeSubmission::create([
            'reference' => $reference, 'command' => 'new_activation', 'identifier_type' => 'serial',
            'identifier_value' => $serial, 'holder_name' => 'Ahmad Ali', 'entity' => 'الفرع',
            'distribution_place' => 'المستودع', 'device_type' => 'standard', 'sender_telegram_id' => '500',
            'classification_id' => $classification->id, 'priority' => 'normal', 'status' => 'pending',
            'approval_status' => 'approved', 'package' => '100gb',
        ]);

        return IntakeActivationJob::create([
            'submission_id' => $submission->id, 'attempt_number' => 1, 'starlink_account_id' => $account->id,
            'classification_id' => $classification->id, 'classification_name_snapshot' => 'شركة الشام',
            'device_type' => DeviceType::Standard, 'package' => '100gb', 'identifier_type' => 'serial',
            'identifier_value' => $serial, 'customer_name' => 'Ahmad Ali', 'entity' => 'الفرع',
            'distribution_place' => 'المستودع', 'status' => $status,
        ]);
    }

    private function failurePrompt(IntakeActivationJob $job, User $billing, string $status): void
    {
        DB::table('intake_activation_failure_prompts')->insert([
            'activation_job_id' => $job->id, 'billing_user_id' => $billing->id, 'telegram_user_id' => '900',
            'status' => $status, 'active_slot' => in_array($status, ['sending', 'ready'], true) ? 1 : null,
            'expires_at' => now()->addMinutes(10), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function action(IntakeActivationJob $job, User $claimer): void
    {
        DB::table('intake_activation_actions')->insert([
            'activation_job_id' => $job->id, 'token_hash' => hash('sha256', 'claim'.$job->id), 'action' => 'activate',
            'expires_at' => now()->addHour(), 'claimed_by_user_id' => $claimer->id, 'claimed_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function handoff(User $requester, bool $decided): int
    {
        $submission = $this->submissionBy(null, 'HND'.random_int(10000, 99999));

        return (int) DB::table('intake_supplier_handoffs')->insertGetId([
            'submission_id' => $submission->id, 'command_revision' => 0, 'reason_code' => 'other',
            'status' => $decided ? 'declined' : 'active', 'active_slot' => $decided ? null : 1,
            'requested_by_user_id' => $requester->id, 'action_token_hash' => hash('sha256', Str::random(16)),
            'decided_at' => $decided ? now() : null, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function supplierTask(User $requester, bool $open): void
    {
        DB::table('intake_supplier_tasks')->insert([
            'public_id' => Str::lower((string) Str::ulid()), 'type' => 'payment', 'account_number' => '700',
            'status' => $open ? 'open' : 'done', 'open_slot' => $open ? 1 : null, 'channel' => 'web',
            'requested_by_user_id' => $requester->id, 'action_token_hash' => hash('sha256', Str::random(16)),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function invite(User $inviter, string $email, bool $accepted): void
    {
        $invite = UserInvite::create([
            'email' => $email, 'name' => 'p', 'role' => User::ROLE_SENDER,
            'token_hash' => hash('sha256', $email), 'invited_by_user_id' => $inviter->id, 'expires_at' => now()->addDay(),
        ]);
        if ($accepted) {
            $invite->forceFill(['accepted_at' => now()])->save();
        }
    }

    private function submissionBy(?User $user, string $reference): IntakeSubmission
    {
        $submission = IntakeSubmission::create([
            'reference' => $reference,
            'command' => 'fault',
            'identifier_type' => 'account_number',
            'identifier_value' => '700',
            'sender_telegram_id' => '4001',
            'status' => 'pending',
        ]);
        // Not fillable — attribution is service-written, so the fixture writes
        // it the way the services do.
        if ($user !== null) {
            $submission->forceFill(['created_by_user_id' => $user->id])->save();
        }

        return $submission;
    }

    private function entity(): Entity
    {
        $classification = Classification::create(['name' => 'تصنيف المرسل']);
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => 'جهة المرسل'])->save();

        return $entity;
    }

    private function senderRowFor(User $user, bool $active): IntakeSender
    {
        $entity = $this->entity();
        $sender = new IntakeSender;
        $sender->forceFill([
            'user_id' => $user->id,
            'classification_id' => $entity->classification_id,
            'entity_id' => $entity->id,
            'telegram_id' => $user->telegram_chat_id ?? '4002',
            'label' => 'مرسل',
            'is_active' => $active,
        ])->save();

        return $sender;
    }

    private function rowOverride(User $user, string $permission, string $effect): void
    {
        DB::table('platform_permissions')->insertOrIgnore(['key' => $permission, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('platform_user_permissions')->updateOrInsert(
            ['user_id' => $user->id, 'permission_id' => DB::table('platform_permissions')->where('key', $permission)->value('id')],
            ['effect' => $effect, 'granted_at' => now(), 'created_at' => now(), 'updated_at' => now()],
        );
    }

    private function disabled(string $email, string $role = User::ROLE_EMPLOYEE): User
    {
        $user = User::factory()->create(['email' => $email, 'role' => $role]);
        $user->forceFill(['disabled_at' => now()])->save();

        return $user->fresh();
    }

    private function admin(): User
    {
        $user = User::factory()->create([
            'email' => 'admin@example.test',
            'role' => User::ROLE_ADMIN,
            'is_admin' => true,
            'password' => 'CorrectHorse99',
        ]);
        $this->enrol($user);

        return $user->fresh();
    }

    private function enrol(User $user): void
    {
        $service = app(TwoFactorService::class);
        $payload = $service->beginSetup($user);
        $service->confirmSetup($user, $this->codeFor($payload['secret']));
    }

    private function loginVerified(User $user): void
    {
        $this->actingAs($user);
        $this->withSession(['2fa_verified_at' => time()]);
    }

    private function codeFor(string $secret): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $b32 = strtoupper((string) preg_replace('/[^A-Z2-7]/i', '', $secret));
        $out = '';
        $buffer = 0;
        $bits = 0;
        for ($i = 0, $n = strlen($b32); $i < $n; $i++) {
            $buffer = ($buffer << 5) | (int) strpos($alphabet, $b32[$i]);
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($buffer >> $bits) & 0xFF);
            }
        }
        $hash = hash_hmac('sha1', pack('N*', 0).pack('N*', (int) floor(time() / 30)), $out, true);
        $offset = ord($hash[strlen($hash) - 1]) & 0x0F;
        $value = ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | (ord($hash[$offset + 3]) & 0xFF);

        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }
}
