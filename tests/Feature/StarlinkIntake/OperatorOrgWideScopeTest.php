<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Services\Identity\IntakeIdentityVerifier;
use App\Modules\StarlinkIntake\Services\OperatorHierarchyScopeResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * `operates_all_classifications` is read by the ONE authority
 * (`OperatorHierarchyScopeResolver`). These pin that it widens only the flagged
 * operator and that a plain operator is unaffected — the flag defaulting false
 * is what keeps every human operator's scope exactly as it was.
 */
final class OperatorOrgWideScopeTest extends TestCase
{
    use RefreshDatabase;

    private function resolver(): OperatorHierarchyScopeResolver
    {
        return app(OperatorHierarchyScopeResolver::class);
    }

    private function operator(bool $orgWide): IntakeOperator
    {
        $user = User::factory()->create();
        $operator = IntakeOperator::create([
            'user_id' => $user->id,
            'telegram_id' => (string) random_int(100000, 999999),
            'is_active' => true,
        ]);
        if ($orgWide) {
            $operator->forceFill(['operates_all_classifications' => true])->save();
        }

        return $operator;
    }

    public function test_org_wide_widens_the_work_scope_but_never_the_filing_scope(): void
    {
        $a = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $b = Classification::firstOrCreate(['name' => 'شركة الفرات']);
        $operator = $this->operator(orgWide: true);
        $resolver = $this->resolver();

        // WORK/close scope is org-wide: it may act on in-flight work anywhere.
        $held = $resolver->heldClassificationIdsFor($operator->user);
        $this->assertContains($a->id, $held);
        $this->assertContains($b->id, $held);
        $this->assertTrue($resolver->holdsClassification($operator->user, $a->id));

        // FILING scope is deliberately NOT widened — the flag must not make the
        // automated operator a trusted initiator or bulk importer anywhere. A
        // regression here is the privilege escalation this boundary exists to
        // stop (own requests skipping Supervisor approval estate-wide).
        $this->assertSame([], $resolver->classificationIdsFor($operator->user), 'filing scope must stay pivot-only');
        $this->assertFalse($resolver->canAccessClassification($operator->user, $b->id), 'org-wide must not confer filing access');
        $this->assertNull(
            $resolver->activeClassificationIdsQuery($operator->user)?->whereKey($b->id)->value('classifications.id'),
            'org-wide must not appear in the filing subquery',
        );
    }

    public function test_a_plain_operator_without_assignment_holds_nothing(): void
    {
        $a = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $operator = $this->operator(orgWide: false);

        $this->assertSame([], $this->resolver()->heldClassificationIdsFor($operator->user));
        $this->assertFalse($this->resolver()->holdsClassification($operator->user, $a->id));
    }

    public function test_verify_identities_warns_when_an_org_wide_operator_has_an_interactive_credential(): void
    {
        // The org-wide flag confers estate-wide WORK authority on the identity;
        // a web password would let a human drive it through a cookie session, so
        // the estate verifier must surface it.
        $operator = $this->operator(orgWide: true);
        $operator->user->forceFill(['password_set_at' => now()])->save();

        $report = app(IntakeIdentityVerifier::class)->forEstate();
        $codes = IntakeIdentityVerifier::allFindings($report)->pluck('code')->all();

        $this->assertContains('operator_org_wide_interactive_credential', $codes);
    }

    public function test_the_flag_alone_does_not_exempt_an_interactive_operator_from_chat_checks(): void
    {
        // The org-wide flag is a WORK scope, not a service identity. An operator
        // that is flagged but still INTERACTIVE (here, a web password) is not the
        // non-interactive Hermes bearer, so the Telegram chat-binding ERROR must
        // still fire — the flag must never be usable to silence that forensic
        // check for a human (or a misprovisioned) operator.
        $operator = $this->operator(orgWide: true);
        $operator->user->forceFill(['password_set_at' => now(), 'telegram_chat_id' => null])->save();

        $report = app(IntakeIdentityVerifier::class)->forEstate();
        $codes = IntakeIdentityVerifier::allFindings($report)->pluck('code')->all();

        $this->assertContains('operator_chat_unlinked', $codes, 'the flag must not exempt an interactive operator from chat checks');
        $this->assertContains('operator_org_wide_interactive_credential', $codes);
    }

    public function test_verify_identities_errors_on_an_org_wide_admin_operator(): void
    {
        // "Hermes is never an admin": admin would reach operatorCanManage's
        // is_admin shortcut and bypass classification scope. The provisioning
        // gate must fail (ERROR), not merely warn.
        $operator = $this->operator(orgWide: true);
        $operator->user->forceFill(['is_admin' => true, 'role' => User::ROLE_ADMIN])->save();

        $report = app(IntakeIdentityVerifier::class)->forEstate();
        $findings = IntakeIdentityVerifier::allFindings($report);

        $admin = $findings->firstWhere('code', 'operator_org_wide_is_admin');
        $this->assertNotNull($admin, 'an org-wide admin operator must be flagged');
        $this->assertSame(IntakeIdentityVerifier::ERROR, $admin['level']);
    }

    public function test_a_correctly_provisioned_org_wide_operator_passes_verification_cleanly(): void
    {
        // The catch-22 guard: a correctly provisioned Hermes is active (operatorFor
        // demands it) and Telegram-less. The operator chat-binding ERROR must NOT
        // fire for it — it is a bearer identity, not a bot one — and with no web
        // credential it draws no org-wide warning either. So it has NO findings.
        $operator = $this->operator(orgWide: true);
        $operator->user->forceFill(['password_set_at' => null, 'telegram_chat_id' => null])->save();

        $report = app(IntakeIdentityVerifier::class)->forEstate();
        // forEstate lists only rows WITH findings; a clean Hermes is absent.
        $flagged = collect($report['operators'])->firstWhere('id', $operator->id);
        $this->assertNull($flagged, 'a Telegram-less org-wide operator must raise no verifier finding');
    }

    public function test_verify_identities_is_silent_for_a_plain_operator_with_a_credential(): void
    {
        // A normal operator with a web login is ordinary; the warning is specific
        // to the org-wide identity.
        $operator = $this->operator(orgWide: false);
        $operator->user->forceFill(['password_set_at' => now()])->save();

        $report = app(IntakeIdentityVerifier::class)->forEstate();
        $codes = IntakeIdentityVerifier::allFindings($report)->pluck('code')->all();

        $this->assertNotContains('operator_org_wide_interactive_credential', $codes);
    }
}
