<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Who sees which requests.
 *
 * There are four ways of being involved in a request and they are not the five
 * platform roles: a supervisor decides, an operator handles what was assigned
 * to them, billing activates, an admin watches. A person may hold more than
 * one, so the Request Center resolves *views* — and every one of them is
 * re-derived from a server-side fact on every call, which is what these check.
 */
final class RequestCenterViewMatrixTest extends TestCase
{
    use RefreshDatabase;

    private Classification $own;

    private Classification $foreign;

    protected function setUp(): void
    {
        parent::setUp();

        $this->own = Classification::create(['name' => 'تصنيف أ']);
        $this->foreign = Classification::create(['name' => 'تصنيف ب']);
    }

    // ---- admin ---------------------------------------------------------------------

    public function test_an_admin_sees_every_request_type_across_classifications(): void
    {
        $this->submission($this->own, 'new_activation');
        $this->submission($this->own, 'fault');
        $this->submission($this->foreign, 'password_change');

        $this->login(User::ROLE_ADMIN, isAdmin: true);

        $body = $this->getJson('/api/platform/requests')->assertOk();

        $this->assertSame('admin_overview', $body->json('mode'));
        $this->assertSame(3, $body->json('meta.total'));
        $this->assertEqualsCanonicalizing(
            ['new_activation', 'fault', 'password_change'],
            array_column($body->json('items'), 'type'),
        );
    }

    public function test_an_admin_overview_offers_no_processing_action(): void
    {
        $this->submission($this->own, 'new_activation');
        $this->login(User::ROLE_ADMIN, isAdmin: true);

        $body = $this->getJson('/api/platform/requests')->assertOk();

        // Seeing everything is not a reason to be able to do everything.
        $this->assertSame(['can_view' => true], $body->json('capabilities'));
        $this->assertSame([], $body->json('items.0.capabilities'));
    }

    public function test_an_admin_who_is_also_an_operator_gets_both_views(): void
    {
        $admin = $this->login(User::ROLE_ADMIN, isAdmin: true);
        $this->operatorFor($admin);

        $views = array_column($this->getJson('/api/platform/requests')->assertOk()->json('views'), 'key');

        $this->assertContains('admin_overview', $views);
        $this->assertContains('assigned', $views);
    }

    // ---- employee ------------------------------------------------------------------

    public function test_an_employee_without_an_operator_assignment_has_no_request_view(): void
    {
        $this->login(User::ROLE_EMPLOYEE);

        $this->getJson('/api/platform/requests')
            ->assertStatus(403)->assertJsonPath('code', 'no_view');

        $keys = array_column($this->getJson('/api/platform/workspace')->json('workspace.navigation'), 'key');
        $this->assertNotContains('requests', $keys);
    }

    public function test_an_active_operator_assignment_adds_the_assigned_view(): void
    {
        $employee = $this->login(User::ROLE_EMPLOYEE);
        $this->operatorFor($employee);

        $body = $this->getJson('/api/platform/requests')->assertOk();
        $this->assertSame('assigned', $body->json('mode'));

        $keys = array_column($this->getJson('/api/platform/workspace')->json('workspace.navigation'), 'key');
        $this->assertContains('requests', $keys);
    }

    public function test_an_inactive_operator_assignment_grants_nothing(): void
    {
        $employee = $this->login(User::ROLE_EMPLOYEE);
        $this->operatorFor($employee)->forceFill(['is_active' => false])->save();

        $this->getJson('/api/platform/requests')->assertStatus(403);
    }

    public function test_one_operator_never_sees_another_operators_requests(): void
    {
        $mine = $this->login(User::ROLE_EMPLOYEE);
        $operator = $this->operatorFor($mine);

        $otherUser = User::factory()->create(['role' => User::ROLE_EMPLOYEE, 'email' => 'other@rc.test']);
        $other = IntakeOperator::create([
            'user_id' => $otherUser->id, 'telegram_id' => '30002', 'is_active' => true,
        ]);

        $ours = $this->submission($this->own, 'fault', ['owner_operator_id' => $operator->id]);
        $this->submission($this->own, 'fault', ['owner_operator_id' => $other->id]);

        $body = $this->getJson('/api/platform/requests')->assertOk();

        $this->assertSame([$ours->id], array_column($body->json('items'), 'id'));
    }

    // ---- supervisor ------------------------------------------------------------------

    public function test_a_supervisor_sees_only_its_own_classification(): void
    {
        $mine = $this->submission($this->own, 'new_activation', ['approval_status' => IntakeSubmission::APPROVAL_PENDING]);
        $this->submission($this->foreign, 'new_activation', ['approval_status' => IntakeSubmission::APPROVAL_PENDING]);

        $this->supervisor();

        $body = $this->getJson('/api/platform/requests')->assertOk();

        $this->assertSame('supervisor', $body->json('mode'));
        $this->assertSame([$mine->id], array_column($body->json('items'), 'id'));
        $this->assertTrue($body->json('items.0.capabilities.can_approve'));
    }

    public function test_a_supervisor_can_read_its_own_approved_and_rejected_history(): void
    {
        $this->submission($this->own, 'new_activation', ['approval_status' => IntakeSubmission::APPROVAL_APPROVED]);
        $this->supervisor();

        $body = $this->getJson('/api/platform/requests?status=approved')->assertOk();

        $this->assertCount(1, $body->json('items'));
        // History is not actionable.
        $this->assertFalse($body->json('items.0.capabilities.can_approve'));
    }

    public function test_a_supervisor_with_a_broken_assignment_fails_closed(): void
    {
        $user = $this->supervisor();
        UserScopeGrant::query()->where('user_id', $user->id)->delete();

        $this->getJson('/api/platform/requests')->assertStatus(403)->assertJsonPath('code', 'no_view');
    }

    public function test_a_supervisor_with_no_compatibility_record_may_read_but_not_decide(): void
    {
        $this->submission($this->own, 'new_activation', ['approval_status' => IntakeSubmission::APPROVAL_PENDING]);
        $user = $this->supervisor();
        IntakePartySupervisor::query()->where('user_id', $user->id)->update(['user_id' => null]);

        $body = $this->getJson('/api/platform/requests')->assertOk();

        $this->assertFalse($body->json('capabilities.can_approve'));
        $this->assertSame('supervisor_identity_incomplete', $body->json('notice'));
    }

    public function test_a_deactivated_supervisor_record_cannot_decide(): void
    {
        $this->submission($this->own, 'new_activation', ['approval_status' => IntakeSubmission::APPROVAL_PENDING]);
        $user = $this->supervisor();
        IntakePartySupervisor::query()->where('user_id', $user->id)->update(['is_active' => false]);

        $this->assertFalse($this->getJson('/api/platform/requests')->assertOk()->json('capabilities.can_approve'));
    }

    // ---- billing ---------------------------------------------------------------------

    public function test_billing_sees_no_fault_or_password_change_work(): void
    {
        $this->submission($this->own, 'fault');
        $this->submission($this->own, 'password_change');
        $this->billing();

        $body = $this->getJson('/api/platform/requests')->assertOk();

        $this->assertSame('billing', $body->json('mode'));
        // Structurally absent: an activation job exists only for a
        // new-activation request, so there is nothing to filter out.
        $this->assertSame(0, $body->json('meta.total'));
    }

    /**
     * Phase 6 gave a sender «طلباتي», so this no longer 403s — but what it
     * grants is deliberately the narrowest view in the Request Center: their
     * own rows, and no action of any kind.
     *
     * The forbidden half of the original assertion is kept in full: a sender
     * still holds none of the four processing views, and none of the
     * processing capabilities.
     */
    public function test_a_sender_holds_only_its_own_request_view(): void
    {
        $this->login(User::ROLE_SENDER);

        $body = $this->getJson('/api/platform/requests')->assertOk();

        $this->assertSame('sender', $body->json('mode'));
        $this->assertSame(['sender'], array_column((array) $body->json('views'), 'key'));

        // No processing view, and no processing capability.
        foreach (['billing', 'supervisor', 'assigned', 'admin_overview'] as $forbidden) {
            $this->assertNotContains($forbidden, array_column((array) $body->json('views'), 'key'));
        }
        $this->assertSame(['can_view' => true], $body->json('capabilities'));

        $keys = array_column($this->getJson('/api/platform/workspace')->json('workspace.navigation'), 'key');
        $this->assertContains('requests', $keys, 'a sender reaches its own requests');
        foreach (['accounts', 'users', 'intake', 'senders', 'hierarchy'] as $forbidden) {
            $this->assertNotContains($forbidden, $keys, "[{$forbidden}] must not appear for a sender");
        }
    }

    public function test_a_sender_cannot_forge_a_processing_view(): void
    {
        $this->login(User::ROLE_SENDER);

        foreach (['admin_overview', 'billing', 'supervisor', 'assigned'] as $forged) {
            $body = $this->getJson('/api/platform/requests?view='.$forged)->assertOk();

            // Falls back to the one view they hold; naming another grants
            // nothing, exactly as it does for every other actor.
            $this->assertSame('sender', $body->json('mode'), "[{$forged}] was honoured");
        }
    }

    public function test_a_disabled_user_has_no_request_view(): void
    {
        $user = $this->supervisor();
        $user->forceFill(['disabled_at' => now()])->save();
        app('auth')->forgetGuards();

        $this->getJson('/api/platform/requests')->assertStatus(401);
    }

    // ---- the view parameter grants nothing ---------------------------------------------

    public function test_a_forged_view_key_falls_back_to_what_the_actor_holds(): void
    {
        $this->submission($this->foreign, 'new_activation');
        $this->supervisor();

        $body = $this->getJson('/api/platform/requests?view=admin_overview')->assertOk();

        // Asking for the admin overview does not produce one.
        $this->assertSame('supervisor', $body->json('mode'));
        $this->assertSame(0, $body->json('meta.total'));
    }

    public function test_an_unknown_view_key_is_ignored_rather_than_erroring(): void
    {
        $this->supervisor();

        $this->assertSame(
            'supervisor',
            $this->getJson('/api/platform/requests?view=not-a-view')->assertOk()->json('mode'),
        );
    }

    public function test_the_payload_carries_no_permission_keys(): void
    {
        $this->submission($this->own, 'new_activation', ['approval_status' => IntakeSubmission::APPROVAL_PENDING]);
        $this->supervisor();

        $body = (string) $this->getJson('/api/platform/requests')->assertOk()->getContent();

        foreach (['starlink-accounts.', 'starlink-intake.', 'master-data.', 'senders.manage'] as $leak) {
            $this->assertStringNotContainsString($leak, $body);
        }
    }

    public function test_no_row_exposes_telegram_routing_or_account_internals(): void
    {
        $this->submission($this->own, 'new_activation', [
            'approval_status' => IntakeSubmission::APPROVAL_PENDING,
            'sender_telegram_id' => '987654321',
        ]);
        $this->supervisor();

        $row = $this->getJson('/api/platform/requests')->assertOk()->json('items.0');
        $this->assertIsArray($row);

        foreach (['sender_telegram_id', 'payload', 'classification_id', 'entity_id', 'owner_operator_id'] as $absent) {
            $this->assertArrayNotHasKey($absent, $row);
        }
    }

    // ---- fixtures -------------------------------------------------------------------------

    /** @param array<string,mixed> $overrides */
    private function submission(Classification $classification, string $command, array $overrides = []): IntakeSubmission
    {
        // Overrides first: `+` keeps the left operand on a key collision, so
        // the defaults must be the right-hand side or they silently win.
        return IntakeSubmission::create($overrides + [
            'reference' => 'RC'.str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT),
            'command' => $command,
            'identifier_type' => 'serial',
            'identifier_value' => 'M1HT12345678',
            'sender_telegram_id' => '5000001',
            'sender_label' => 'مرسل',
            'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => IntakeSubmission::APPROVAL_NOT_REQUIRED,
            'classification_id' => $classification->id,
        ]);
    }

    private function operatorFor(User $user): IntakeOperator
    {
        return IntakeOperator::create([
            'user_id' => $user->id, 'telegram_id' => '3000'.$user->id, 'is_active' => true,
        ]);
    }

    private function supervisor(): User
    {
        $user = $this->login(User::ROLE_CLASSIFICATION_SUPERVISOR, chatId: '5100001');
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id, 'classification_id' => $this->own->id, 'granted_at' => now(),
        ])->save();
        $record = IntakePartySupervisor::create([
            'classification_id' => $this->own->id,
            'name' => 'مشرف', 'telegram_id' => '5100001', 'is_active' => true,
        ]);
        $record->forceFill(['user_id' => $user->id])->save();

        return $user->fresh();
    }

    private function billing(): User
    {
        // The billing role already carries the activation permissions through
        // the role-grantable tier; nothing extra needs granting.
        return $this->login(User::ROLE_BILLING);
    }

    private function login(string $role, bool $isAdmin = false, ?string $chatId = null): User
    {
        $user = User::factory()->create(['email' => $role.'@rc.test', 'password' => 'CorrectHorse99']);
        $user->forceFill(['role' => $role, 'is_admin' => $isAdmin, 'telegram_chat_id' => $chatId])->save();

        $service = app(TwoFactorService::class);
        $payload = $service->beginSetup($user);
        $service->confirmSetup($user, $this->totpCodeFor($payload['secret']));

        $user = $user->fresh();
        $this->actingAs($user);
        $this->withSession(['2fa_verified_at' => time()]);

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
