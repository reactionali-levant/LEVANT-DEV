<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Platform\Audit\AuditEvent;
use App\Platform\Auth\Services\IntakeIdentityLinkGuard;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Auth\Services\TelegramLinkService;
use App\Platform\Auth\Services\UserRoleService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Generic user administration may not leave an Intake identity disagreeing
 * with its own user.
 *
 * An active Sender or Supervisor is a user AND a row the bot matches by chat.
 * The Users page, the lookup-bot page and two CLI commands could change the
 * user's role or chat without the row, which is how a Supervisor row comes to
 * answer to a chat its person left.
 *
 * The CHAT is the person's (2026-10-16): changing it on any of those surfaces
 * moves every row linked to the user with it, in the same transaction — it
 * used to be refused and sent to the identity's own page, and in production a
 * relinked user's Operator row kept the old phone until it was deleted and
 * re-added by hand. A chat another person's identity answers to is refused.
 * The ROLE is still refused by name: which identity to retire is not guessed.
 */
final class IntakeIdentityDriftGuardTest extends TestCase
{
    use InteractsWithFreshAdmin;
    use RefreshDatabase;

    private const SENDER_CHAT = '810100';

    private const SUPERVISOR_CHAT = '810200';

    private const NEW_CHAT = '810999';

    private Classification $classification;

    private User $senderUser;

    private IntakeSender $sender;

    private User $supervisorUser;

    private IntakePartySupervisor $supervisor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $this->classification->id, 'name' => 'فرع الشمال'])->save();

        $this->senderUser = $this->platformUser(User::ROLE_SENDER, self::SENDER_CHAT, ['entity_id' => $entity->id]);
        $this->sender = new IntakeSender;
        $this->sender->forceFill([
            'telegram_id' => self::SENDER_CHAT,
            'label' => 'مرسل',
            'classification_id' => $this->classification->id,
            'entity_id' => $entity->id,
            'user_id' => $this->senderUser->id,
            'is_active' => true,
        ])->save();

        $this->supervisorUser = $this->platformUser(User::ROLE_CLASSIFICATION_SUPERVISOR, self::SUPERVISOR_CHAT, ['classification_id' => $this->classification->id]);
        $this->supervisor = IntakePartySupervisor::create([
            'classification_id' => $this->classification->id,
            'name' => 'المشرف',
            'telegram_id' => self::SUPERVISOR_CHAT,
            'is_active' => true,
        ]);
        $this->supervisor->forceFill(['user_id' => $this->supervisorUser->id])->save();

        $this->freshAdmin();
        $this->withSession(['2fa_verified_at' => time(), '2fa_fresh_at' => time()]);
        $this->withHeaders(['Referer' => 'http://localhost/']);
    }

    // ---- 17–18: role changes -----------------------------------------------------------

    public function test_a_generic_role_change_on_an_active_supervisor_is_refused_whole(): void
    {
        $this->patchJson("/api/platform/admin/users/{$this->supervisorUser->id}", [
            'name' => 'اسم جديد',
            'role' => User::ROLE_EMPLOYEE,
        ])->assertStatus(409)->assertJsonPath('code', IntakeIdentityLinkGuard::ERR_LINKED);

        $fresh = $this->supervisorUser->fresh();
        $this->assertSame(User::ROLE_CLASSIFICATION_SUPERVISOR, $fresh->role);
        $this->assertNotSame('اسم جديد', $fresh->name, 'the name was saved beside a refused role');
        $this->assertTrue((bool) $this->supervisor->fresh()->is_active, 'the Intake row was touched');
        $this->assertDenied('user.role.change_denied', $this->supervisorUser, IntakeIdentityLinkGuard::SUPERVISOR);
    }

    public function test_a_generic_role_change_on_an_active_sender_is_refused(): void
    {
        foreach ([User::ROLE_EMPLOYEE, User::ROLE_CLASSIFICATION_SUPERVISOR] as $role) {
            $this->patchJson("/api/platform/admin/users/{$this->senderUser->id}", ['role' => $role])
                ->assertStatus(409)->assertJsonPath('code', IntakeIdentityLinkGuard::ERR_LINKED);
        }

        $this->assertSame(User::ROLE_SENDER, $this->senderUser->fresh()->role);
        $this->assertDenied('user.role.change_denied', $this->senderUser, IntakeIdentityLinkGuard::SENDER);
    }

    public function test_role_changes_that_break_nothing_still_go_through(): void
    {
        // Somebody with no Intake identity.
        $plain = $this->platformUser(User::ROLE_EMPLOYEE, '810777', []);
        $this->patchJson("/api/platform/admin/users/{$plain->id}", ['role' => User::ROLE_SENDER])->assertOk();
        $this->assertSame(User::ROLE_SENDER, $plain->fresh()->role);

        // An unchanged role beside an unrelated edit.
        $this->patchJson("/api/platform/admin/users/{$this->supervisorUser->id}", [
            'name' => 'اسم مصحح',
            'role' => User::ROLE_CLASSIFICATION_SUPERVISOR,
        ])->assertOk();
        $this->assertSame('اسم مصحح', $this->supervisorUser->fresh()->name);
    }

    public function test_an_invitation_cannot_re_role_an_active_identity(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(IntakeIdentityLinkGuard::ERR_LINKED);

        app(UserRoleService::class)->applyInvitedRole($this->supervisorUser->fresh(), User::ROLE_SENDER);
    }

    // ---- 19–22: Telegram changes -------------------------------------------------------

    public function test_a_relink_or_unlink_on_the_users_page_moves_the_supervisor_row_with_it(): void
    {
        $this->postJson("/api/platform/admin/users/{$this->supervisorUser->id}/telegram", ['telegram_chat_id' => self::NEW_CHAT])
            ->assertOk();
        $this->assertSame(self::NEW_CHAT, $this->supervisorUser->fresh()->telegram_chat_id);
        $this->assertSame(self::NEW_CHAT, $this->supervisor->fresh()->telegram_id, 'the Intake row stayed on the old phone');
        $this->assertFollowed('user.telegram.linked', $this->supervisorUser, IntakeIdentityLinkGuard::SUPERVISOR);

        // The old phone speaks for nobody; the new one is the Supervisor.
        $this->assertNull(IntakePartySupervisor::query()->answeringTo(self::SUPERVISOR_CHAT)->first());
        $this->assertSame($this->supervisor->id, IntakePartySupervisor::query()->answeringTo(self::NEW_CHAT)->value('id'));

        $this->deleteJson("/api/platform/admin/users/{$this->supervisorUser->id}/telegram")->assertOk();
        $this->assertNull($this->supervisorUser->fresh()->telegram_chat_id);
        $this->assertSame('pending:'.$this->supervisorUser->id, $this->supervisor->fresh()->telegram_id);
        $this->assertNull(IntakePartySupervisor::query()->answeringTo(self::NEW_CHAT)->first());
    }

    public function test_a_relink_moves_the_sender_row_on_every_page(): void
    {
        $this->postJson("/api/platform/admin/users/{$this->senderUser->id}/telegram", ['telegram_chat_id' => self::NEW_CHAT])
            ->assertOk();
        $this->assertSame(self::NEW_CHAT, $this->sender->fresh()->telegram_id);

        // The lookup bot's own user page writes through the same service.
        $this->postJson("/api/telegram-account-lookup/admin/users/{$this->senderUser->id}/telegram", ['telegram_chat_id' => '810998'])
            ->assertOk();
        $this->assertSame('810998', $this->senderUser->fresh()->telegram_chat_id);
        $this->assertSame('810998', $this->sender->fresh()->telegram_id);
        $this->assertNull(IntakeSender::query()->answeringTo(self::SENDER_CHAT)->first());

        $this->deleteJson("/api/telegram-account-lookup/admin/users/{$this->senderUser->id}/telegram")->assertOk();
        $this->assertSame('pending:'.$this->senderUser->id, $this->sender->fresh()->telegram_id);
    }

    /** The one refusal left: a chat another person's identity answers to is never taken over. */
    public function test_a_chat_another_identity_answers_to_is_refused_and_nothing_moves(): void
    {
        // A compatibility Sender with no account, on the chat being linked.
        (new IntakeSender)->forceFill([
            'telegram_id' => self::NEW_CHAT, 'label' => 'قديم', 'classification_id' => $this->classification->id, 'is_active' => true,
        ])->save();

        $this->postJson("/api/platform/admin/users/{$this->supervisorUser->id}/telegram", ['telegram_chat_id' => self::NEW_CHAT])
            ->assertStatus(409)->assertJsonPath('code', TelegramLinkService::ERR_CHAT_HELD);

        $this->assertSame(self::SUPERVISOR_CHAT, $this->supervisorUser->fresh()->telegram_chat_id);
        $this->assertSame(self::SUPERVISOR_CHAT, $this->supervisor->fresh()->telegram_id);
        $this->assertTrue(
            AuditEvent::query()->where('action', 'user.telegram.change_denied')->where('result', 'denied')->get()
                ->contains(fn (AuditEvent $e): bool => (int) ($e->metadata['target_user_id'] ?? 0) === (int) $this->supervisorUser->id
                    && ($e->metadata['reason'] ?? null) === TelegramLinkService::ERR_CHAT_HELD
                    && ($e->metadata['identity'] ?? null) === IntakeIdentityLinkGuard::SENDER),
        );
    }

    public function test_re_sending_the_current_chat_is_not_refused(): void
    {
        $this->postJson("/api/platform/admin/users/{$this->supervisorUser->id}/telegram", ['telegram_chat_id' => self::SUPERVISOR_CHAT])
            ->assertOk();
        $this->assertSame(self::SUPERVISOR_CHAT, $this->supervisorUser->fresh()->telegram_chat_id);
    }

    public function test_a_relink_repairs_a_row_that_had_already_drifted(): void
    {
        // Drift that already exists: the row answers to one chat, the user to
        // another. Any relink of the user brings the row onto the user's chat.
        $this->supervisorUser->forceFill(['telegram_chat_id' => '810555'])->save();
        $this->assertNull(IntakePartySupervisor::query()->answeringTo(self::SUPERVISOR_CHAT)->first(), 'a drifted row still answered');

        $this->postJson("/api/platform/admin/users/{$this->supervisorUser->id}/telegram", ['telegram_chat_id' => self::NEW_CHAT])
            ->assertOk();
        $this->assertSame(self::NEW_CHAT, $this->supervisor->fresh()->telegram_id);
        $this->assertSame($this->supervisor->id, IntakePartySupervisor::query()->answeringTo(self::NEW_CHAT)->value('id'));
    }

    public function test_a_user_with_no_intake_identity_is_untouched_by_the_guard(): void
    {
        $plain = $this->platformUser(User::ROLE_EMPLOYEE, '810777', []);

        $this->postJson("/api/platform/admin/users/{$plain->id}/telegram", ['telegram_chat_id' => self::NEW_CHAT])->assertOk();
        $this->deleteJson("/api/platform/admin/users/{$plain->id}/telegram")->assertOk();
        $this->assertNull($plain->fresh()->telegram_chat_id);
    }

    // ---- 23–24: the dedicated flows still work -----------------------------------------

    public function test_the_supervisor_page_moves_both_sides_together(): void
    {
        $this->postJson("/api/platform/admin/intake/supervisor-identities/{$this->supervisor->id}/telegram", ['telegram_chat_id' => self::NEW_CHAT])
            ->assertOk();
        $this->assertSame(self::NEW_CHAT, $this->supervisorUser->fresh()->telegram_chat_id);
        $this->assertSame(self::NEW_CHAT, $this->supervisor->fresh()->telegram_id);

        $this->deleteJson("/api/platform/admin/intake/supervisor-identities/{$this->supervisor->id}/telegram")->assertOk();
        $this->assertNull($this->supervisorUser->fresh()->telegram_chat_id);
        $this->assertSame('pending:'.$this->supervisorUser->id, $this->supervisor->fresh()->telegram_id);

        $this->postJson("/api/platform/admin/intake/supervisor-identities/{$this->supervisor->id}/active", ['is_active' => false])
            ->assertOk();
        $this->assertFalse((bool) $this->supervisor->fresh()->is_active);
    }

    public function test_the_sender_page_moves_both_sides_together(): void
    {
        $this->postJson("/api/platform/intake/senders/{$this->sender->id}/telegram", ['telegram_chat_id' => self::NEW_CHAT])
            ->assertOk();
        $this->assertSame(self::NEW_CHAT, $this->senderUser->fresh()->telegram_chat_id);
        $this->assertSame(self::NEW_CHAT, $this->sender->fresh()->telegram_id);

        $this->deleteJson("/api/platform/intake/senders/{$this->sender->id}/telegram")->assertOk();
        $this->assertNull($this->senderUser->fresh()->telegram_chat_id);
        $this->assertSame('pending:'.$this->senderUser->id, $this->sender->fresh()->telegram_id);

        $this->postJson("/api/platform/intake/senders/{$this->sender->id}/active", ['is_active' => false])->assertOk();
        $this->assertFalse((bool) $this->sender->fresh()->is_active);
    }

    /**
     * A chat another user already holds is `telegram_id_taken` with ONE status
     * on every page: 422, as on the Users page and in the api-contract. The
     * Sender and Supervisor pages said 409 for the same refusal from the same
     * service, and the SPA read that as «تغيّرت الحالة» (FE-10).
     */
    public function test_a_chat_another_user_holds_is_422_on_the_sender_and_supervisor_pages(): void
    {
        User::factory()->create()->forceFill(['telegram_chat_id' => '777001'])->save();

        $this->postJson("/api/platform/intake/senders/{$this->sender->id}/telegram", ['telegram_chat_id' => '777001'])
            ->assertStatus(422)->assertJsonPath('code', 'telegram_id_taken');
        $this->postJson("/api/platform/admin/intake/supervisor-identities/{$this->supervisor->id}/telegram", ['telegram_chat_id' => '777001'])
            ->assertStatus(422)->assertJsonPath('code', 'telegram_id_taken');
    }

    // ---- 25: after the dedicated removal, generic changes are allowed again ------------

    public function test_a_supervisor_off_the_rota_follows_a_relink_too(): void
    {
        $this->postJson("/api/platform/admin/intake/supervisor-identities/{$this->supervisor->id}/active", ['is_active' => false])
            ->assertOk();

        $this->patchJson("/api/platform/admin/users/{$this->supervisorUser->id}", ['role' => User::ROLE_EMPLOYEE])->assertOk();
        $this->postJson("/api/platform/admin/users/{$this->supervisorUser->id}/telegram", ['telegram_chat_id' => self::NEW_CHAT])
            ->assertOk();

        $this->assertSame(User::ROLE_EMPLOYEE, $this->supervisorUser->fresh()->role);
        $this->assertSame(self::NEW_CHAT, $this->supervisorUser->fresh()->telegram_chat_id);
        // A retired row follows as well, so it can never come back on the old phone.
        $this->assertSame(self::NEW_CHAT, $this->supervisor->fresh()->telegram_id);
    }

    public function test_an_inactive_sender_follows_an_unlink_too(): void
    {
        $this->postJson("/api/platform/intake/senders/{$this->sender->id}/active", ['is_active' => false])->assertOk();

        $this->deleteJson("/api/platform/admin/users/{$this->senderUser->id}/telegram")->assertOk();
        $this->assertNull($this->senderUser->fresh()->telegram_chat_id);
        $this->assertSame('pending:'.$this->senderUser->id, $this->sender->fresh()->telegram_id);
    }

    // ---- and the row cannot come back disagreeing ----------------------------------------

    /**
     * Was: relinked while off the rota, the row kept the old chat and could
     * not be put back until the dedicated page relinked it. The row moves with
     * the user now, so it comes back on the new chat — and only there.
     */
    public function test_a_supervisor_relinked_while_off_the_rota_comes_back_on_the_new_chat(): void
    {
        $this->postJson("/api/platform/admin/intake/supervisor-identities/{$this->supervisor->id}/active", ['is_active' => false])
            ->assertOk();
        $this->postJson("/api/platform/admin/users/{$this->supervisorUser->id}/telegram", ['telegram_chat_id' => self::NEW_CHAT])
            ->assertOk();

        $this->postJson("/api/platform/admin/intake/supervisor-identities/{$this->supervisor->id}/active", ['is_active' => true])
            ->assertOk();
        $this->assertTrue((bool) $this->supervisor->fresh()->is_active);
        $this->assertSame(self::NEW_CHAT, $this->supervisor->fresh()->telegram_id);
        $this->assertNull(IntakePartySupervisor::query()->answeringTo(self::SUPERVISOR_CHAT)->first());
    }

    public function test_a_sender_whose_role_changed_while_inactive_cannot_be_put_back(): void
    {
        $this->postJson("/api/platform/intake/senders/{$this->sender->id}/active", ['is_active' => false])->assertOk();
        $this->patchJson("/api/platform/admin/users/{$this->senderUser->id}", ['role' => User::ROLE_EMPLOYEE])->assertOk();

        $this->postJson("/api/platform/intake/senders/{$this->sender->id}/active", ['is_active' => true])
            ->assertStatus(409)->assertJsonPath('code', 'role_conflict');
        // The deprecated allow-list endpoint that might have gone round it is
        // retired (2026-10-16).
        $this->patchJson("/api/platform/admin/intake/senders/{$this->sender->id}", ['is_active' => true])
            ->assertNotFound();
        $this->assertFalse((bool) $this->sender->fresh()->is_active);
    }

    // ---- the CLI --------------------------------------------------------------------------

    public function test_make_admin_refuses_an_active_intake_identity(): void
    {
        $this->artisan('platform:make-admin', ['email' => $this->supervisorUser->email])->assertFailed();
        $this->assertSame(User::ROLE_CLASSIFICATION_SUPERVISOR, $this->supervisorUser->fresh()->role);

        $plain = $this->platformUser(User::ROLE_EMPLOYEE, '810777', []);
        $this->artisan('platform:make-admin', ['email' => $plain->email])->assertSuccessful();
        $this->assertSame(User::ROLE_ADMIN, $plain->fresh()->role);
    }

    public function test_grant_telegram_moves_the_identity_and_still_refuses_to_promote_it(): void
    {
        // The chat: followed, as on every other surface.
        $this->artisan('starlink:grant-telegram', ['telegram_id' => self::NEW_CHAT, '--user-email' => $this->senderUser->email])
            ->assertSuccessful();
        $this->assertSame(self::NEW_CHAT, $this->senderUser->fresh()->telegram_chat_id);
        $this->assertSame(self::NEW_CHAT, $this->sender->fresh()->telegram_id);

        // The role: still refused while the Sender is active.
        $this->artisan('starlink:grant-telegram', ['telegram_id' => self::NEW_CHAT, '--user-email' => $this->senderUser->email, '--admin' => true])
            ->assertFailed();
        $this->assertSame(User::ROLE_SENDER, $this->senderUser->fresh()->role);
    }

    // ---- helpers ----------------------------------------------------------------------

    private function assertFollowed(string $action, User $target, string $identity): void
    {
        $this->assertTrue(
            AuditEvent::query()->where('action', $action)->where('result', 'success')->get()
                ->contains(fn (AuditEvent $e): bool => (int) ($e->metadata['target_user_id'] ?? 0) === (int) $target->id
                    && (int) ($e->metadata['intake_identities_followed'][$identity] ?? 0) === 1),
            "no {$action} audit recording the {$identity} row that followed",
        );
    }

    private function assertDenied(string $action, User $target, string $identity): void
    {
        $this->assertTrue(
            AuditEvent::query()->where('action', $action)->where('result', 'denied')->get()
                ->contains(fn (AuditEvent $e): bool => (int) ($e->metadata['target_user_id'] ?? 0) === (int) $target->id
                    && ($e->metadata['reason'] ?? null) === IntakeIdentityLinkGuard::ERR_LINKED
                    && ($e->metadata['identity'] ?? null) === $identity),
            "no denied {$action} audit naming the {$identity} identity",
        );
    }

    private function intakeAdmin(): void
    {
        $admin = User::query()->where('email', 'admin@example.test')->firstOrFail();
        app(PlatformPermissionService::class)->bootstrapGrant(
            $admin,
            PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE,
            new GrantExplicitPermissionCommand,
        );
    }

    /** @param array<string,int> $grant */
    private function platformUser(string $role, string $chat, array $grant): User
    {
        $user = User::factory()->create(['email' => $role.'-'.$chat.'@drift.test']);
        $user->forceFill(['role' => $role, 'telegram_chat_id' => $chat, 'telegram_linked_at' => now()])->save();
        if ($grant !== []) {
            (new UserScopeGrant)->forceFill($grant + ['user_id' => $user->id, 'granted_at' => now()])->save();
        }

        return $user->fresh();
    }
}
