<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Tests\TestCase;

/**
 * Billing is a requests-only role, and that has to hold against every key.
 *
 * Phase B item four. `billing` processes activation work arriving from Telegram
 * and has no business with the account table, the hierarchy, the importer, the
 * exporter or the permission system. The invariant is enforced by
 * `deniedToBilling()`, which both `allows()` and `hasExplicitPermission()` call —
 * so a controller, a service, a console command or an endpoint written next year
 * inherits it without knowing it exists.
 *
 * That is a good design and it is also a single point of failure. Everything
 * protecting a whole role from the rest of the platform is one `in_array` call.
 *
 * ## Driven off the constants, not off a list I typed
 *
 * The cases come from `PlatformPermissionService::KNOWN` by reflection — all 32
 * of them — and the expectation from `BILLING_ALLOWED`. So adding a permission
 * to the platform automatically adds a case here, and a new key is denied to
 * billing by default rather than because somebody remembered to write a test.
 *
 * This is the same lesson as the reason-code map that was hand-transcribed from
 * one of its two sources and passed at full green while six codes had no
 * translation. A completeness test is only as complete as the set it compares
 * against, so it should not be a set anybody has to maintain.
 */
final class BillingIsolationMatrixTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, list<string>>
     */
    private static function constants(): array
    {
        /** @var array<string, list<string>> $constants */
        $constants = (new ReflectionClass(PlatformPermissionService::class))->getConstants();

        return $constants;
    }

    /**
     * Every permission the platform knows, paired with whether billing may hold it.
     *
     * @return array<string,array{0:string,1:bool}>
     */
    public static function everyPermission(): array
    {
        $constants = self::constants();
        $allowed = $constants['BILLING_ALLOWED'];

        $cases = [];
        foreach ($constants['KNOWN'] as $permission) {
            $cases[$permission] = [$permission, in_array($permission, $allowed, true)];
        }

        return $cases;
    }

    #[DataProvider('everyPermission')]
    public function test_billing_holds_only_the_activation_keys(string $permission, bool $allowed): void
    {
        // Granted both ways at once — a role row and a per-user row — so the
        // assertion is about `deniedToBilling()` and not about which tier the key
        // happens to live in.
        $billing = $this->userWithRole(User::ROLE_BILLING);
        $this->grantByRole(User::ROLE_BILLING, $permission);
        $this->grantExplicitly($billing, $permission);

        $this->assertSame(
            $allowed,
            app(PlatformPermissionService::class)->allows($billing->fresh(), $permission),
            $allowed
                ? "billing was refused {$permission}, which is in BILLING_ALLOWED"
                : "billing holds {$permission} despite it being outside BILLING_ALLOWED",
        );
    }

    #[DataProvider('everyPermission')]
    public function test_an_explicit_grant_cannot_widen_billing(string $permission, bool $allowed): void
    {
        // The path that would bypass the role table entirely. An administrator
        // handing a billing user an explicit key must not be able to do what the
        // role forbids — `hasExplicitPermission()` calls `deniedToBilling()` for
        // exactly this reason.
        $billing = $this->userWithRole(User::ROLE_BILLING);
        $this->grantExplicitly($billing, $permission);

        $service = app(PlatformPermissionService::class);
        /*
         * PER_USER_GRANTABLE, not EXPLICIT_ONLY.
         *
         * This read EXPLICIT_ONLY while the two lists happened to coincide for
         * every key billing could hold. `provider-billing.correct` then left
         * EXPLICIT_ONLY to become a role default and `provider-billing.delete`
         * arrived the same way — both still per-user grantable, so a named grant
         * on them is real and `hasExplicitPermission()` says so.
         *
         * The predicate here now matches the one that method actually applies,
         * which is what makes this a check of `deniedToBilling()` rather than a
         * check of which tier a key happens to sit in.
         */
        $grantable = in_array($permission, self::constants()['PER_USER_GRANTABLE'], true);

        $this->assertSame(
            $allowed && $grantable,
            $service->hasExplicitPermission($billing->fresh(), $permission),
        );
    }

    #[DataProvider('everyPermission')]
    public function test_the_same_grant_works_for_a_role_that_is_not_billing(string $permission, bool $allowed): void
    {
        // The control that makes the two tests above mean something. Without it
        // they would pass against a permission service that refuses everybody,
        // and "billing is isolated" would be indistinguishable from "nothing
        // works".
        $employee = $this->userWithRole(User::ROLE_EMPLOYEE);
        $this->grantByRole(User::ROLE_EMPLOYEE, $permission);
        $this->grantExplicitly($employee, $permission);

        $this->assertTrue(
            app(PlatformPermissionService::class)->allows($employee->fresh(), $permission),
            "an employee granted {$permission} both ways still does not hold it",
        );
    }

    // -- properties of the lists themselves --------------------------------------

    public function test_the_billing_allow_list_is_exactly_what_was_decided(): void
    {
        // Pinned by membership rather than by shape.
        //
        // The first version of this asserted every key starts with
        // `starlink-intake.activations.`, on the reasoning that billing is a
        // requests-only role. It failed — because `platform.paired-devices.manage`
        // is in the list, deliberately: billing runs the browser extension like
        // admin and employee do, and that was a decision, not a leak.
        //
        // A shape rule would have had to be relaxed to accommodate it, and a
        // relaxed shape rule admits the next thing quietly. An exact list makes
        // widening billing a visible edit to this file, which is what the rule
        // was for.
        $expected = [
            'starlink-intake.activations.view',
            'starlink-intake.activations.process',
            'starlink-intake.activations.recover',
            'starlink-intake.activations.failure-reason.view',
            // The one exception, and the only one. Not about activation.
            'platform.paired-devices.manage',

            /*
             * The supplier's own ability, and the second non-activation key.
             *
             * `billing` IS the external Starlink supplier, and capture is the
             * thing that role exists to do. It was missing here, so
             * `deniedToBilling()` refused it before the explicit grant was ever
             * read: an administrator could issue `provider-billing.capture` to
             * the supplier, see the grant row in the database, and have it mean
             * nothing. `PairingService::abilitiesFor()` asks this same service,
             * so the token minted at pairing carried no
             * `module.starlink.provider_billing` and every capture answered 403
             * after an install that looked successful.
             *
             * This is not a widening of billing. The key remains EXPLICIT_ONLY,
             * so no role confers it and it is issued to a named person;
             * appearing here only stops the role from vetoing a grant somebody
             * deliberately made. The three provider-billing READ keys are still
             * absent on purpose — the supplier records what they paid and never
             * reads the ledger, which `FinanceRoleAndEvidenceTest` pins from the
             * other side.
             */
            'provider-billing.capture',

            /*
             * The other half of what the supplier role exists to do.
             *
             * The estate holds thousands of INDEPENDENT Starlink accounts paid
             * one at a time, often before LEVANT has any row for them. No
             * mailbox assignment can describe that authority and no number of
             * per-account grants would scale, so it is one explicit permission
             * covering the whole class.
             *
             * Still EXPLICIT_ONLY, exactly like capture: appearing here only
             * stops the billing role's allow-list vetoing a grant an
             * administrator deliberately issued to a named person. No role
             * confers it — `ProviderBillingDirectCaptureTest` asserts that
             * against every role in the platform.
             */
            'provider-billing.direct-capture',

            /*
             * Fixing and removing one's own mistyped capture.
             *
             * These two DID widen billing, and deliberately: the owner tested
             * the append-only correction against real invoices and ruled that a
             * supplier fixing their own typo is an ordinary action, not a
             * ceremony requiring a named grant. Both left EXPLICIT_ONLY and are
             * role defaults now.
             *
             * What did not widen is the DATA. Neither key carries
             * `provider-billing.view`, which is what the estate-wide ledger
             * rests on, and both endpoints resolve an entry inside the caller's
             * own `ProviderBillingViewScope`. The supplier gained two buttons
             * over the rows already on their screen and not one row more —
             * `SupplierCorrectionDeleteScopeTest` pins that from every side.
             */
            'provider-billing.correct',
            'provider-billing.delete',
        ];

        $actual = self::constants()['BILLING_ALLOWED'];
        sort($expected);
        sort($actual);

        $this->assertSame($expected, $actual,
            'BILLING_ALLOWED changed. Billing is a requests-only role, so widening it '
            .'is a decision somebody has to make here, in front of a reviewer.');
    }

    public function test_every_billing_key_is_a_known_key(): void
    {
        // A typo in BILLING_ALLOWED would silently allow nothing, since `allows()`
        // rejects unknown keys first — a quiet narrowing rather than a widening,
        // but still a rule that does not do what it says.
        foreach (self::constants()['BILLING_ALLOWED'] as $permission) {
            $this->assertContains($permission, self::constants()['KNOWN'], "{$permission} is not in KNOWN");
        }
    }

    public function test_an_unknown_key_is_refused_to_everybody(): void
    {
        // Fail-closed on names. A typo in a route's `permission:` middleware
        // denies everyone rather than admitting them.
        $service = app(PlatformPermissionService::class);

        foreach ([User::ROLE_ADMIN, User::ROLE_EMPLOYEE, User::ROLE_BILLING] as $role) {
            $user = $this->userWithRole($role);
            $this->assertFalse($service->allows($user, 'starlink-accounts.not-a-real-permission'));
        }
    }

    public function test_a_disabled_billing_user_holds_nothing_at_all(): void
    {
        $billing = $this->userWithRole(User::ROLE_BILLING);
        foreach (self::constants()['BILLING_ALLOWED'] as $permission) {
            $this->grantByRole(User::ROLE_BILLING, $permission);
        }
        $billing->forceFill(['disabled_at' => now()])->save();

        $service = app(PlatformPermissionService::class);
        foreach (self::constants()['KNOWN'] as $permission) {
            $this->assertFalse($service->allows($billing->fresh(), $permission));
        }
    }

    // -- helpers ---------------------------------------------------------------

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create(['email' => $role.'-'.uniqid().'@billing.test']);
        $user->forceFill(['role' => $role, 'is_admin' => $role === User::ROLE_ADMIN])->save();

        return $user->fresh();
    }

    private function permissionId(string $permission): int
    {
        $id = DB::table('platform_permissions')->where('key', $permission)->value('id');

        return $id !== null ? (int) $id : (int) DB::table('platform_permissions')->insertGetId([
            'key' => $permission, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function grantByRole(string $role, string $permission): void
    {
        DB::table('platform_role_permissions')->insertOrIgnore([
            'role' => $role, 'permission_id' => $this->permissionId($permission),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function grantExplicitly(User $user, string $permission): void
    {
        // `granted_at` is NOT NULL, and insertOrIgnore would swallow its absence
        // and leave the fixture claiming a grant that was never made.
        DB::table('platform_user_permissions')->insertOrIgnore([
            'user_id' => $user->id, 'permission_id' => $this->permissionId($permission),
            'granted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
