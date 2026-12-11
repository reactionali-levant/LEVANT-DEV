<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use App\Platform\Tokens\Services\PairingService;
use App\Platform\Workspace\WorkspaceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\TestCase;

/**
 * The Starlink supplier has to be able to pair their own extension.
 *
 * The supplier is a `billing` account holding `provider-billing.capture`, and
 * the billing extension is installed through the ordinary pairing flow: sign
 * in, open أجهزتي, mint a five-minute code, paste it into the extension.
 *
 * Every paired-device route already carried
 * `permission:platform.paired-devices.manage`, and that key is in the billing
 * allow-list, so the server always answered this person correctly. What was
 * missing was the LINK: `WorkspaceService::billing()` computed
 * `can_manage_paired_devices` and never emitted a navigation item for it, so
 * the page existed and nothing pointed at it. The real supplier could not
 * install the extension.
 *
 * These pin both halves — that the door is now visible, and that opening it
 * grants nothing else. Navigation is convenience; the routes remain the
 * authority, which is why the negative cases below go through HTTP rather than
 * through the workspace projection.
 */
final class BillingSupplierPairingAccessTest extends TestCase
{
    use EnrolsTwoFactor;
    use RefreshDatabase;

    // ---- 1. the supplier can see the page -----------------------------------

    public function test_a_billing_supplier_sees_my_devices_in_their_workspace(): void
    {
        $supplier = $this->supplier();

        $keys = $this->navigationKeys($supplier);

        $this->assertContains('devices', $keys, 'the supplier cannot reach أجهزتي');
        $this->assertTrue(
            $this->workspace($supplier)['capabilities']['can_manage_paired_devices'],
        );
    }

    /**
     * The item follows the PERMISSION, not the role.
     *
     * Withdrawing the seeded role row must take the link with it — otherwise
     * this is a role check wearing a permission's name, and the day somebody
     * revokes paired-device management from billing the sidebar would keep
     * advertising a page that answers 403.
     */
    public function test_the_devices_item_disappears_when_the_permission_is_withdrawn(): void
    {
        $supplier = $this->supplier();
        $this->assertContains('devices', $this->navigationKeys($supplier));

        DB::table('platform_role_permissions')
            ->where('role', User::ROLE_BILLING)
            ->whereIn('permission_id', DB::table('platform_permissions')
                ->where('key', PlatformPermissionService::PAIRED_DEVICES_MANAGE)
                ->pluck('id'))
            ->delete();

        $this->assertNotContains('devices', $this->navigationKeys($supplier));
        $this->assertFalse(
            $this->workspace($supplier)['capabilities']['can_manage_paired_devices'],
        );
    }

    // ---- 2. and can actually pair -------------------------------------------

    public function test_a_billing_supplier_can_mint_their_own_pairing_code(): void
    {
        $supplier = $this->supplier();
        $this->signInFresh($supplier);

        $this->getJson('/api/platform/extension-tokens')->assertOk();

        $this->postJson('/api/platform/pairing', ['extension_key' => 'levant-supplier-billing'])
            ->assertOk()
            ->assertJsonStructure(['code']);
    }

    // ---- 3. but only their own ----------------------------------------------

    public function test_a_billing_supplier_cannot_revoke_another_users_paired_device(): void
    {
        $victim = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $victimTokenId = $this->tokenIdFor($victim);

        $supplier = $this->supplier();
        $this->signInFresh($supplier);

        $this->deleteJson("/api/platform/extension-tokens/{$victimTokenId}")
            ->assertStatus(404);

        // The row is untouched, which is the assertion that matters — a 404 the
        // controller returns after deleting would look identical.
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $victimTokenId]);
    }

    // ---- 4. and gain nothing else -------------------------------------------

    public function test_the_supplier_gains_no_unrelated_workspace_modules(): void
    {
        $workspace = $this->workspace($this->supplier());
        $keys = array_map(static fn (array $i): string => (string) $i['key'], $workspace['navigation']);

        /*
         * The whole of a supplier's platform. `requests` is pre-existing and
         * comes from `activations.process`, which the billing role is seeded
         * because billing decides activation outcomes; it is not something this
         * fix added. Asserted as an exact set so a future workspace addition
         * has to be a deliberate act rather than a silent one.
         */
        sort($keys);
        // `dashboard` joined on 2026-09-25: the activation workflow in
        // aggregate for a billing account that processes activations. Counts
        // only; no account, branch or ledger figure this supplier cannot see.
        $this->assertSame(['dashboard', 'devices', 'requests', 'security'], $keys);

        /*
         * `can_correct_provider_billing` and `can_delete_provider_billing` left
         * this list when the owner made both ordinary supplier actions. They are
         * buttons on rows the supplier can already see; the endpoints resolve
         * inside the supplier's own scope, so drawing them grants nothing.
         *
         * `can_view_provider_billing` stays here and is the one that matters:
         * it is the estate-wide Finance ledger, and a supplier holding it would
         * read every other supplier's payments. This particular supplier has no
         * mailbox assignment, so their scoped view is false too.
         */
        foreach ([
            'can_view_accounts',
            'can_export',
            'can_import',
            'can_view_provider_billing',
            'can_manage_provider_billing_evidence',
            'can_manage_senders',
            'can_manage_supervisor_identities',
            'can_view_approvals',
            'can_approve',
            'can_reject',
        ] as $capability) {
            $this->assertFalse((bool) $workspace['capabilities'][$capability],
                "the supplier gained {$capability}");
        }
    }

    /**
     * The three provider-billing keys stay refused, permission-side.
     *
     * `capture` is the supplier's own ability and is deliberately NOT a licence
     * to read the ledger it writes into.
     */
    public function test_the_supplier_holds_capture_and_none_of_the_reads(): void
    {
        $supplier = $this->supplier();
        $permissions = app(PlatformPermissionService::class);

        $this->assertTrue($permissions->allows($supplier, PlatformPermissionService::PROVIDER_BILLING_CAPTURE));

        /*
         * `provider-billing.correct` is deliberately absent from this list now:
         * correcting one's own mistyped capture became an ordinary supplier
         * action. The READS are what still define the boundary — the estate-wide
         * ledger and the evidence store — and neither moved.
         */
        foreach ([
            PlatformPermissionService::PROVIDER_BILLING_VIEW,
            PlatformPermissionService::PROVIDER_BILLING_EVIDENCE_MANAGE,
            PlatformPermissionService::ACCOUNTS_VIEW,
            PlatformPermissionService::ACCOUNTS_VIEW_ALL,
        ] as $key) {
            $this->assertFalse($permissions->allows($supplier, $key), "supplier gained {$key}");
        }
    }

    // ---- 5. nothing changed for the roles that already worked ---------------

    public function test_employee_and_admin_pairing_navigation_is_unchanged(): void
    {
        foreach ([User::ROLE_EMPLOYEE, User::ROLE_ADMIN] as $role) {
            $user = User::factory()->create([
                'role' => $role,
                'is_admin' => $role === User::ROLE_ADMIN,
            ]);

            $this->assertContains('devices', $this->navigationKeys($user),
                "{$role} lost أجهزتي");
        }
    }

    // ---- 6. the ability the token carries -----------------------------------

    /**
     * `provider-billing.capture` is what mints the third ability, and the only
     * thing that does.
     *
     * A supplier without it may still pair — pairing is not the boundary — but
     * the token they receive must not carry the billing-capture ability, or the
     * permission would be decorative.
     */
    public function test_the_provider_billing_ability_follows_the_capture_permission(): void
    {
        $pairing = app(PairingService::class);

        $withCapture = $this->supplier();
        $this->assertContains(
            PairingService::PROVIDER_BILLING_ABILITY,
            $pairing->abilitiesFor($withCapture),
            'the capture holder did not receive the provider-billing ability',
        );

        // The control: same role, same extension, no capture grant. Without it
        // the assertion above would pass for a token that always carried the
        // ability, which is the opposite of what the permission is for.
        $without = User::factory()->create(['role' => User::ROLE_BILLING]);
        $this->assertNotContains(
            PairingService::PROVIDER_BILLING_ABILITY,
            $pairing->abilitiesFor($without->fresh()),
            'the provider-billing ability was minted without the capture permission',
        );

        // And it is not a widening: the supplier gets the base token ability
        // and the billing one, never the operations ability.
        $this->assertNotContains(
            PairingService::OPERATIONS_ABILITY,
            $pairing->abilitiesFor($withCapture),
        );
    }

    // ---- helpers -------------------------------------------------------------

    /** Pairing start carries `2fa.fresh:15`, so the session needs a recent challenge. */
    private function signInFresh(User $user): void
    {
        $this->signInVerified($user);
        $this->withSession([
            '2fa_verified_at' => time(),
            '2fa_last_verified_at' => time(),
            '2fa_fresh_at' => time(),
        ]);
    }

    /**
     * The real supplier: a billing account holding `provider-billing.capture`.
     *
     * `platform.paired-devices.manage` is NOT granted here — it is seeded to
     * the billing role by `2026_08_05_000001_add_paired_devices_permission`,
     * which is exactly why this defect was navigation-only: the permission was
     * already there and only the link was missing.
     */
    private function supplier(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_BILLING]);
        $this->grant($user, PlatformPermissionService::PROVIDER_BILLING_CAPTURE);

        return $user->fresh();
    }

    private function grant(User $user, string $permission): void
    {
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user->fresh(),
            $permission,
            new GrantExplicitPermissionCommand,
        );
    }

    /** @return array<string,mixed> */
    private function workspace(User $user): array
    {
        return app(WorkspaceService::class)->for($user->fresh());
    }

    /** @return list<string> */
    private function navigationKeys(User $user): array
    {
        return array_map(
            static fn (array $item): string => (string) $item['key'],
            $this->workspace($user)['navigation'],
        );
    }

    private function tokenIdFor(User $user): int
    {
        $token = $user->createToken('victim-device', ['module.starlink.code.request']);

        return (int) $token->accessToken->getKey();
    }
}
