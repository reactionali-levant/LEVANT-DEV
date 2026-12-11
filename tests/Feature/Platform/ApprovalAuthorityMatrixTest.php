<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Who may approve a request, and over which branch.
 *
 * Phase B item six, the last in the risk order. An approval moves a request
 * forward and stamps a name against the decision, so the two questions are
 * whether the caller may decide at all and whether they may decide about *this*
 * submission.
 *
 * ## There is no classification parameter
 *
 * `SupervisorApprovalController::context()` derives the branch from the actor's
 * own assignment and the query says
 * `where('classification_id', $classificationId)`. Nothing in the request names
 * a classification, so the interesting attacks are not forged bodies — they are
 * the states an assignment can be in.
 *
 * Those states are already fail-closed by `UserAssignmentService`: missing,
 * duplicated, wrong-level or pointing at a deactivated record all resolve to no
 * branch rather than to every branch. This file exercises them through the
 * endpoint, because "the resolver fails closed" and "the endpoint refuses" are
 * different claims and only the second one protects a request.
 *
 * ## Deciding and reading are separate
 *
 * A supervisor whose compatibility record is missing or deactivated can still
 * read its own branch and decide nothing. That is deliberate, and it is the kind
 * of half-state a role check alone would get wrong in either direction.
 */
final class ApprovalAuthorityMatrixTest extends TestCase
{
    use RefreshDatabase;

    private Classification $mine;

    private Classification $theirs;

    private Entity $entity;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mine = Classification::create(['name' => 'شركة الشام']);
        $this->theirs = Classification::create(['name' => 'شركة أخرى']);

        // A real entity inside `mine`, used by the wrong-level case. A fabricated
        // id would fail the foreign key and prove nothing about assignment levels.
        $this->entity = new Entity;
        $this->entity->forceFill(['classification_id' => $this->mine->id, 'name' => 'جهة'])->save();
    }

    /**
     * @return array<string,array{0:string}>
     */
    public static function rolesThatCannotApprove(): array
    {
        return [
            // Including admin: approving is a supervisor's act over their own
            // branch, and an administrator holds no branch.
            'admin' => [User::ROLE_ADMIN],
            'employee' => [User::ROLE_EMPLOYEE],
            'billing' => [User::ROLE_BILLING],
            'sender' => [User::ROLE_SENDER],
            'operator' => ['operator'],
        ];
    }

    #[DataProvider('rolesThatCannotApprove')]
    public function test_only_a_classification_supervisor_reaches_the_approval_surface(string $role): void
    {
        $submission = $this->submission($this->mine);
        $this->login($role);

        $this->getJson('/api/platform/intake/approvals')->assertStatus(403);
        $this->postJson('/api/platform/intake/approvals/'.$submission->id.'/approve', ['revision' => 0])->assertStatus(403);
        // Valid bodies, deliberately — `revision` included on both. Each action
        // runs `$request->validate()` before it authorizes, so a short reason
        // or a missing revision answers 422 and would prove nothing about who
        // may call the endpoint.
        //
        // There was a test here pinning that 422. It has been removed: it
        // asserted an incidental consequence of statement order rather than a
        // policy anybody decided, so it would have failed the day somebody
        // improved the ordering — turning a fix into a broken build. The
        // observation belongs in review, not in a test that outranks it.
        $this->postJson('/api/platform/intake/approvals/'.$submission->id.'/reject', ['reason' => 'not allowed', 'revision' => 0])
            ->assertStatus(403);
    }

    public function test_a_supervisor_reads_only_its_own_branch(): void
    {
        $mine = $this->submission($this->mine);
        $theirs = $this->submission($this->theirs);

        $this->supervisorOf($this->mine);

        $body = (string) $this->getJson('/api/platform/intake/approvals')->assertOk()->getContent();

        $this->assertStringContainsString('"id":'.$mine->id, $body);
        $this->assertStringNotContainsString('"id":'.$theirs->id, $body, 'another branch appeared in the queue');
    }

    public function test_a_supervisor_cannot_decide_another_branchs_submission(): void
    {
        // Guessing the id is the only way to reach it, since the queue never
        // shows it. 404 rather than 403 — a distinct code would confirm the
        // submission exists.
        $theirs = $this->submission($this->theirs);

        $this->supervisorOf($this->mine);

        $this->postJson('/api/platform/intake/approvals/'.$theirs->id.'/approve', ['revision' => 0])->assertStatus(404);
        $this->assertSame(
            IntakeSubmission::APPROVAL_PENDING,
            $theirs->fresh()->approval_status,
            'another branch\'s submission changed state',
        );
    }

    // -- the assignment states, through the endpoint -----------------------------

    public function test_a_supervisor_with_no_assignment_decides_nothing(): void
    {
        $submission = $this->submission($this->mine);
        $user = $this->login(User::ROLE_CLASSIFICATION_SUPERVISOR);
        $this->supervisorRecord($user, $this->mine);
        // No UserScopeGrant at all.

        // The code, not just the status. `assignment_invalid` and
        // `identity_unresolved` both answer 409, so asserting the status alone
        // lets this pass when the assignment guard breaks and a different guard
        // happens to catch it — which is exactly what a sabotage run showed.
        $this->getJson('/api/platform/intake/approvals')
            ->assertStatus(409)->assertJsonPath('code', 'assignment_invalid');
        $this->postJson('/api/platform/intake/approvals/'.$submission->id.'/approve', ['revision' => 0])
            ->assertStatus(409)->assertJsonPath('code', 'assignment_invalid');
    }

    public function test_a_supervisor_assigned_at_the_wrong_level_decides_nothing(): void
    {
        // A supervisor's level is `classification_id`. An entity grant is a real
        // row at the wrong level, and it must not widen to the branch that entity
        // belongs to.
        $submission = $this->submission($this->mine);
        $user = $this->login(User::ROLE_CLASSIFICATION_SUPERVISOR);
        $this->supervisorRecord($user, $this->mine);
        $this->grant($user, ['entity_id' => $this->entity->id]);

        $this->postJson('/api/platform/intake/approvals/'.$submission->id.'/approve', ['revision' => 0])
            ->assertStatus(409)->assertJsonPath('code', 'assignment_invalid');
    }

    public function test_two_assignments_decide_nothing_rather_than_both(): void
    {
        $submission = $this->submission($this->mine);
        $user = $this->login(User::ROLE_CLASSIFICATION_SUPERVISOR);
        $this->supervisorRecord($user, $this->mine);
        $this->grant($user, ['classification_id' => $this->mine->id]);
        $this->grant($user, ['classification_id' => $this->theirs->id]);

        $this->postJson('/api/platform/intake/approvals/'.$submission->id.'/approve', ['revision' => 0])
            ->assertStatus(409)->assertJsonPath('code', 'assignment_invalid');
    }

    public function test_a_disabled_supervisor_decides_nothing(): void
    {
        $submission = $this->submission($this->mine);
        $user = $this->supervisorOf($this->mine);
        $user->forceFill(['disabled_at' => now()])->save();

        // Re-authenticated with the updated row. `actingAs` pins one instance for
        // the rest of the test, so disabling the model afterwards leaves the
        // request carrying a stale copy that still reports itself enabled — and
        // the test passes for a reason that has nothing to do with production,
        // where the session guard reloads the user every request.
        $this->actingAs($user->fresh());

        $this->assertContains(
            $this->postJson('/api/platform/intake/approvals/'.$submission->id.'/approve', ['revision' => 0])->status(),
            [401, 403],
        );
    }

    // -- reading without deciding ------------------------------------------------

    public function test_a_supervisor_without_a_compatibility_record_reads_but_cannot_decide(): void
    {
        // The half-state. The assignment is valid so the branch resolves and the
        // queue is readable, but there is no supervisor row to attribute a
        // decision to. Reporting `can_approve: false` while still serving the
        // list is deliberate — an empty queue and an unfinished account should
        // not look the same to the person staring at them.
        $this->submission($this->mine);

        $user = $this->login(User::ROLE_CLASSIFICATION_SUPERVISOR);
        $this->grant($user, ['classification_id' => $this->mine->id]);
        // Deliberately no IntakePartySupervisor row.

        $this->getJson('/api/platform/intake/approvals')
            ->assertOk()
            ->assertJsonPath('capabilities.can_view_approvals', true)
            ->assertJsonPath('capabilities.can_approve', false)
            ->assertJsonPath('capabilities.can_reject', false);
    }

    public function test_a_deactivated_supervisor_record_reads_but_cannot_decide(): void
    {
        $this->submission($this->mine);

        $user = $this->login(User::ROLE_CLASSIFICATION_SUPERVISOR);
        $this->grant($user, ['classification_id' => $this->mine->id]);
        $record = $this->supervisorRecord($user, $this->mine);
        $record->forceFill(['is_active' => false])->save();

        $this->getJson('/api/platform/intake/approvals')
            ->assertOk()
            ->assertJsonPath('capabilities.can_approve', false);
    }

    // -- the positive control ----------------------------------------------------

    public function test_a_properly_assigned_supervisor_can_approve_its_own_branch(): void
    {
        // Without this every refusal above would pass against an endpoint that
        // refuses everybody.
        $submission = $this->submission($this->mine);
        $this->supervisorOf($this->mine);

        // A New Activation fixture, so the package its approval chooses is sent.
        $response = $this->postJson('/api/platform/intake/approvals/'.$submission->id.'/approve', ['revision' => 0, 'package' => '100gb']);

        $this->assertNotSame(403, $response->status(), 'a properly assigned supervisor was refused');
        $this->assertNotSame(409, $response->status(), 'a valid assignment was reported invalid');
    }

    // -- helpers ---------------------------------------------------------------

    private function submission(Classification $classification): IntakeSubmission
    {
        return IntakeSubmission::create([
            'reference' => 'REF'.str_pad((string) random_int(1, 99999), 5, '0', STR_PAD_LEFT),
            'command' => 'new_activation',
            'identifier_type' => 'serial',
            'identifier_value' => 'M1HT12345678',
            'sender_telegram_id' => '500',
            'status' => 'pending',
            'approval_status' => IntakeSubmission::APPROVAL_PENDING,
            'approval_requested_at' => now(),
            'classification_id' => $classification->id,
        ]);
    }

    private function supervisorOf(Classification $classification): User
    {
        $user = $this->login(User::ROLE_CLASSIFICATION_SUPERVISOR);
        $this->grant($user, ['classification_id' => $classification->id]);
        $this->supervisorRecord($user, $classification);

        return $user->fresh();
    }

    private function supervisorRecord(User $user, Classification $classification): IntakePartySupervisor
    {
        $record = IntakePartySupervisor::create([
            'classification_id' => $classification->id,
            'name' => 'مشرف',
            'telegram_id' => (string) random_int(800000, 899999),
            'is_active' => true,
        ]);
        $record->forceFill(['user_id' => $user->id])->save();

        return $record->fresh();
    }

    /** @param array<string,int> $target */
    private function grant(User $user, array $target): void
    {
        (new UserScopeGrant)->forceFill($target + [
            'user_id' => $user->id, 'granted_at' => now(),
        ])->save();
    }

    private function login(string $role): User
    {
        $user = User::factory()->create([
            'email' => $role.'-'.uniqid().'@approval.test',
            'password' => 'CorrectHorse99',
        ]);
        $user->forceFill([
            'role' => $role,
            'is_admin' => $role === User::ROLE_ADMIN,
        ])->save();

        $service = app(TwoFactorService::class);
        $payload = $service->beginSetup($user);
        $service->confirmSetup($user, $this->totpCodeFor($payload['secret']));

        $user = $user->fresh();
        $this->actingAs($user);
        $this->withSession([
            '2fa_verified_at' => time(),
            '2fa_fresh_at' => time(),
        ]);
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
        $offset = ord($h[strlen($h) - 1]) & 0x0F;
        $value = ((ord($h[$offset]) & 0x7F) << 24)
            | ((ord($h[$offset + 1]) & 0xFF) << 16)
            | ((ord($h[$offset + 2]) & 0xFF) << 8)
            | (ord($h[$offset + 3]) & 0xFF);

        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }
}
