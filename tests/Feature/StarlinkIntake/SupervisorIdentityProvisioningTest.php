<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Services\Identity\SupervisorIdentityService;
use App\Platform\Auth\Services\TelegramLinkService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Supervisors are the sharper half of this: the record they are linked to is
 * named by every activation request they ever approved, so the one thing that
 * must never happen is a fresh row replacing an existing one.
 */
final class SupervisorIdentityProvisioningTest extends TestCase
{
    use RefreshDatabase;

    private Classification $classification;

    private Classification $otherClassification;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classification = Classification::create(['name' => 'تصنيف أ']);
        $this->otherClassification = Classification::create(['name' => 'تصنيف ب']);
        $this->admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
    }

    // ---- who may provision -------------------------------------------------------

    public function test_only_an_administrator_may_create_a_supervisor(): void
    {
        foreach ([User::ROLE_EMPLOYEE, User::ROLE_CLASSIFICATION_SUPERVISOR, User::ROLE_SENDER, User::ROLE_BILLING] as $role) {
            $actor = User::factory()->create(['role' => $role]);

            try {
                $this->service()->invite($actor, [
                    'email' => 'x@example.test',
                    'classification_id' => $this->classification->id,
                ]);
                $this->fail("role {$role} should not be able to mint approval authority");
            } catch (InvalidArgumentException $e) {
                $this->assertSame('permission_denied', $e->getMessage());
            }
        }

        $this->assertSame(0, IntakePartySupervisor::count());
    }

    public function test_a_disabled_administrator_may_not_provision(): void
    {
        $this->admin->forceFill(['disabled_at' => now()])->save();

        $this->expectExceptionMessage('permission_denied');

        $this->service()->invite($this->admin->fresh(), [
            'email' => 'x@example.test',
            'classification_id' => $this->classification->id,
        ]);
    }

    // ---- invitation ----------------------------------------------------------------

    public function test_the_invitation_forces_the_supervisor_role(): void
    {
        $result = $this->service()->invite($this->admin, [
            'email' => 'sup@example.test',
            'classification_id' => $this->classification->id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->assertSame(User::ROLE_CLASSIFICATION_SUPERVISOR, $result['invite']->role);
        $this->assertSame($this->classification->id, $result['provisioning']->classification_id);
    }

    public function test_a_deactivated_classification_cannot_be_supervised(): void
    {
        $this->classification->forceFill(['is_active' => false])->save();

        $this->expectExceptionMessage('classification_inactive');

        $this->service()->invite($this->admin, [
            'email' => 'sup@example.test',
            'classification_id' => $this->classification->id,
        ]);
    }

    public function test_adopting_a_record_from_another_classification_is_refused(): void
    {
        $foreign = $this->supervisorRow($this->otherClassification, '66001');

        $this->expectExceptionMessage('supervisor_outside_classification');

        $this->service()->invite($this->admin, [
            'email' => 'sup@example.test',
            'classification_id' => $this->classification->id,
            'intake_party_supervisor_id' => $foreign->id,
        ]);
    }

    // ---- acceptance --------------------------------------------------------------------

    public function test_acceptance_creates_exactly_one_classification_assignment(): void
    {
        $token = $this->service()->invite($this->admin, [
            'email' => 'sup@example.test',
            'classification_id' => $this->classification->id,
        ])['token'];

        $this->acceptWith($token);

        $user = User::where('email', 'sup@example.test')->firstOrFail();
        $this->assertSame(User::ROLE_CLASSIFICATION_SUPERVISOR, $user->role);

        $grants = UserScopeGrant::where('user_id', $user->id)->get();
        $this->assertCount(1, $grants);
        $this->assertSame($this->classification->id, (int) $grants->first()->classification_id);
        $this->assertNull($grants->first()->entity_id);
    }

    public function test_a_supervisor_with_no_chat_still_gets_a_row_the_bot_cannot_reach(): void
    {
        $token = $this->service()->invite($this->admin, [
            'email' => 'sup@example.test',
            'classification_id' => $this->classification->id,
        ])['token'];

        $this->acceptWith($token);

        // This used to assert the opposite — that no row was invented, because
        // there was nothing for the bot to route to. True about the bot, and
        // the wrong conclusion: the row is also what approval authority is
        // attributed to, so withholding it produced a supervisor who could read
        // their whole queue and decide nothing in it, with no repair route in
        // any surface. Reported from production.
        $this->assertSame(1, IntakePartySupervisor::count());

        $user = User::where('email', 'sup@example.test')->firstOrFail();
        $record = IntakePartySupervisor::firstOrFail();
        $this->assertSame($user->id, (int) $record->user_id);

        // The bot is no more reachable than it was: the placeholder is not a
        // chat id and no matcher accepts one. Asserted against the function
        // that decides what a chat id is, rather than by eye — the bot matches
        // on `message.chat.id`, which is always of this shape.
        $this->assertSame('pending:'.$user->id, $record->telegram_id);
        $this->expectException(InvalidArgumentException::class);
        app(TelegramLinkService::class)->normalize((string) $record->telegram_id);
    }

    public function test_acceptance_adopts_the_existing_record_and_keeps_its_primary_key(): void
    {
        $existing = $this->supervisorRow($this->classification, '66002');
        $originalId = $existing->id;

        $token = $this->service()->invite($this->admin, [
            'email' => 'sup@example.test',
            'classification_id' => $this->classification->id,
            'telegram_chat_id' => '66002',
        ])['token'];

        $this->acceptWith($token);

        $this->assertSame(1, IntakePartySupervisor::count());
        $adopted = IntakePartySupervisor::firstOrFail();
        // The id every historical approval names.
        $this->assertSame($originalId, $adopted->id);
        $this->assertSame('مشرف قائم', $adopted->name);
        $this->assertNotNull($adopted->user_id);
    }

    // ---- linking an existing user ----------------------------------------------------------

    public function test_linking_preserves_the_record_id_that_approvals_reference(): void
    {
        $record = $this->supervisorRow($this->classification, '66003');
        $user = User::factory()->create([
            'role' => User::ROLE_CLASSIFICATION_SUPERVISOR, 'telegram_chat_id' => '66003',
        ]);

        $linked = $this->service()->linkExistingUser($this->admin, $record->id, $user->id);

        $this->assertSame($record->id, $linked->id);
        $this->assertSame($user->id, (int) $linked->user_id);
        $this->assertSame(
            $this->classification->id,
            (int) UserScopeGrant::where('user_id', $user->id)->firstOrFail()->classification_id,
        );
    }

    public function test_a_mismatched_chat_id_is_a_conflict(): void
    {
        $record = $this->supervisorRow($this->classification, '66004');
        $user = User::factory()->create([
            'role' => User::ROLE_CLASSIFICATION_SUPERVISOR, 'telegram_chat_id' => '77777',
        ]);

        $this->expectExceptionMessage('telegram_conflict');

        $this->service()->linkExistingUser($this->admin, $record->id, $user->id);
    }

    public function test_a_record_cannot_be_linked_to_two_users(): void
    {
        $record = $this->supervisorRow($this->classification, '66005');
        $first = User::factory()->create([
            'role' => User::ROLE_CLASSIFICATION_SUPERVISOR, 'telegram_chat_id' => '66005',
        ]);
        $this->service()->linkExistingUser($this->admin, $record->id, $first->id);

        $second = User::factory()->create(['role' => User::ROLE_CLASSIFICATION_SUPERVISOR]);

        $this->expectExceptionMessage('supervisor_already_linked');

        $this->service()->linkExistingUser($this->admin, $record->id, $second->id);
    }

    public function test_a_user_cannot_hold_two_supervisor_records(): void
    {
        $first = $this->supervisorRow($this->classification, '66006');
        $user = User::factory()->create([
            'role' => User::ROLE_CLASSIFICATION_SUPERVISOR, 'telegram_chat_id' => '66006',
        ]);
        $this->service()->linkExistingUser($this->admin, $first->id, $user->id);

        $second = $this->supervisorRow($this->classification, '66006b');

        $this->expectExceptionMessage('user_already_linked');

        $this->service()->linkExistingUser($this->admin, $second->id, $user->id);
    }

    public function test_linking_never_re_roles_the_user(): void
    {
        $record = $this->supervisorRow($this->classification, '66007');
        $employee = User::factory()->create([
            'role' => User::ROLE_EMPLOYEE, 'telegram_chat_id' => '66007',
        ]);

        try {
            $this->service()->linkExistingUser($this->admin, $record->id, $employee->id);
            $this->fail('expected a role conflict');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('role_conflict', $e->getMessage());
        }

        $this->assertSame(User::ROLE_EMPLOYEE, $employee->fresh()->role);
        $this->assertNull($record->fresh()->user_id);
    }

    // ---- helpers ---------------------------------------------------------------------------

    private function service(): SupervisorIdentityService
    {
        return app(SupervisorIdentityService::class);
    }

    public function test_re_inviting_an_existing_supervisor_completes_instead_of_failing(): void
    {
        /*
         * The same hole the sender path had, on the same shape of unique index.
         *
         * `intake_supervisors_user_unique` allows one row per user, but
         * `attachCompatibilityRow` only looked for a row to adopt by the
         * provisioning's explicit id or by a pre-bound chat id. Re-inviting
         * somebody who already supervises a classification therefore built a
         * second row and the index refused it — as a QueryException, so
         * acceptance died with the generic `provisioning_failed`.
         *
         * `ensureCompatibilityRow` in this same service already looks a
         * supervisor up by `user_id`; this path simply did not.
         */
        $existing = User::factory()->create([
            'email' => 'again@example.test',
            'role' => User::ROLE_CLASSIFICATION_SUPERVISOR,
        ]);
        $row = IntakePartySupervisor::create([
            'classification_id' => $this->classification->id,
            'name' => 'مشرف قائم',
            'telegram_id' => 'pending:'.$existing->id,
            'is_active' => true,
        ]);
        $row->forceFill(['user_id' => $existing->id])->save();

        $token = $this->service()->invite($this->admin, [
            'email' => 'again@example.test',
            'classification_id' => $this->classification->id,
        ])['token'];

        $this->acceptWith($token);

        $this->assertSame(1, IntakePartySupervisor::where('user_id', $existing->id)->count());
        $this->assertSame(
            $row->id,
            (int) IntakePartySupervisor::where('user_id', $existing->id)->firstOrFail()->id,
            'a second supervisor row was created beside the first',
        );
    }

    /**
     * The adopted row takes the person's chat, not the one it was typed with:
     * a row that kept its old chat while its user held another went on
     * answering on that old phone (2026-10-16).
     */
    public function test_an_adopted_row_takes_the_persons_chat_not_its_old_one(): void
    {
        $existing = User::factory()->create([
            'email' => 'moved@example.test',
            'role' => User::ROLE_CLASSIFICATION_SUPERVISOR,
            'telegram_chat_id' => '66099',
        ]);
        $row = $this->supervisorRow($this->classification, '66098');
        $row->forceFill(['user_id' => $existing->id])->save();

        $token = $this->service()->invite($this->admin, [
            'email' => 'moved@example.test',
            'classification_id' => $this->classification->id,
        ])['token'];
        $this->acceptWith($token);

        $this->assertSame($row->id, (int) IntakePartySupervisor::where('user_id', $existing->id)->sole()->id);
        $this->assertSame('66099', $row->fresh()->telegram_id);
    }

    private function supervisorRow(Classification $classification, string $telegramId): IntakePartySupervisor
    {
        return IntakePartySupervisor::create([
            'classification_id' => $classification->id,
            'name' => 'مشرف قائم',
            'telegram_id' => $telegramId,
            'is_active' => true,
        ]);
    }

    private function acceptWith(string $token): void
    {
        $this->postJson('/api/platform/invite/accept', [
            'token' => $token,
            'password' => 'CorrectHorse99',
            'password_confirmation' => 'CorrectHorse99',
        ])->assertOk()->assertJsonPath('next', 'setup_2fa');
    }
}
