<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkIntake\Models\IntakeGroup;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Auth\Services\TwoFactorService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Billing is requests-only. It must not reach account or hierarchy data.
 *
 * Two migrations had granted it `starlink-accounts.view` and
 * `starlink-accounts.sensitive-fields.view`, and every account and hierarchy
 * endpoint gates on the first of those — so a billing session could read the
 * whole classification/entity/place structure and receive the sensitive
 * financial columns.
 *
 * The matrix below is driven by a data provider covering every account and
 * hierarchy route a non-admin authenticated user can address, taken from
 * `php artisan route:list`. Adding a route to the module without adding it here
 * is meant to be visible: the provider is the checklist.
 *
 * Every seeded fixture in setUp carries a distinctive value, and each denial is
 * additionally checked for leaking any of them — a 403 that still names a
 * classification is not isolation.
 */
final class BillingIsolationTest extends TestCase
{
    use RefreshDatabase;

    /** Values that must never appear in a response to a billing caller. */
    private const SECRETS = [
        'شركة الشام', 'المدير محمد', 'مدرسة الزهور',
        'M500', 'SN-SECRET-1', 'BILL-SECRET-1', 'مسدد', '-1009999', '778899',
    ];

    private Classification $classification;

    private Entity $entity;

    private DistributionPlace $place;

    private StarlinkAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->entity = new Entity;
        $this->entity->forceFill(['classification_id' => $this->classification->id, 'name' => 'المدير محمد'])->save();
        $this->place = new DistributionPlace;
        $this->place->forceFill(['entity_id' => $this->entity->id, 'name' => 'مدرسة الزهور'])->save();

        $this->account = StarlinkAccount::createWithNumber(['account_number' => 'M500']);
        $this->account->forceFill([
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
            'serial_number' => 'SN-SECRET-1',
            'billing_account' => 'BILL-SECRET-1',
            'financial_status' => 'مسدد',
        ])->save();

        // Telegram intake configuration hanging off the classification, so a
        // leak through the hierarchy detail payload would be caught too.
        $group = IntakeGroup::create(['name' => 'مجموعة', 'telegram_chat_id' => '-1009999']);
        $this->classification->forceFill(['intake_group_id' => $group->id])->save();
        IntakeSender::create([
            'telegram_id' => '778899', 'label' => 'مرسل', 'is_active' => true,
            'classification_id' => $this->classification->id,
        ]);
    }

    /**
     * Every account and hierarchy route reachable by an authenticated non-admin.
     *
     * `{c}`, `{e}`, `{p}`, `{a}` are substituted with the seeded ids.
     *
     * @return array<string,array{string,string,array<string,mixed>}>
     */
    public static function accountAndHierarchyRoutes(): array
    {
        $base = '/api/accounts';
        $admin = $base.'/master-data/admin';

        return [
            // --- accounts ---------------------------------------------------
            'account list' => ['GET', $base.'/starlink-accounts', []],
            'account filters' => ['GET', $base.'/starlink-accounts/filters', []],
            'account detail' => ['GET', $base.'/starlink-accounts/{a}', []],
            'account export' => ['GET', $base.'/starlink-accounts-export?format=csv', []],
            'account search (list with a query)' => ['GET', $base.'/starlink-accounts?search=M500', []],
            'account create' => ['POST', $base.'/starlink-accounts', [
                'account_number' => 'M999', 'device_type' => 'mini',
                'classification_id' => '{c}', 'entity_id' => '{e}', 'distribution_place_id' => '{p}',
            ]],
            'account update' => ['PATCH', $base.'/starlink-accounts/{a}', ['account_name' => 'x']],
            'account availability' => ['PATCH', $base.'/starlink-accounts/{a}/availability', ['availability_status' => 'available']],
            'account service status' => ['PATCH', $base.'/starlink-accounts/{a}/service-status', ['service_status' => 'فعال']],
            'account notes' => ['PATCH', $base.'/starlink-accounts/{a}/notes', ['notes' => 'x']],
            'account row colour' => ['PATCH', $base.'/starlink-accounts/{a}/row-color', ['row_color' => null]],
            'account delete' => ['DELETE', $base.'/starlink-accounts/{a}', []],

            // --- import -----------------------------------------------------
            'import list' => ['GET', $base.'/imports', []],
            'import detail' => ['GET', $base.'/imports/'.self::FAKE_REFERENCE, []],
            'import confirm' => ['POST', $base.'/imports/'.self::FAKE_REFERENCE.'/confirm', []],
            'import rollback' => ['POST', $base.'/imports/'.self::FAKE_REFERENCE.'/rollback', []],

            // --- hierarchy pickers ------------------------------------------
            'classification options' => ['GET', $base.'/master-data/classifications/options', []],
            'entity options' => ['GET', $base.'/master-data/entities/options', []],
            'place options' => ['GET', $base.'/master-data/distribution-places/options', []],
            'pending hierarchy' => ['GET', $base.'/master-data/pending', []],
            'pending resolve' => ['POST', $base.'/master-data/pending/resolve', [
                'level' => 'classification', 'hash' => self::FAKE_HASH, 'target_id' => '{c}',
            ]],
            'create classification' => ['POST', $base.'/master-data/classifications', ['name' => 'جديد']],
            'create entity' => ['POST', $base.'/master-data/entities', ['name' => 'جديد', 'classification_id' => '{c}']],
            'create place' => ['POST', $base.'/master-data/distribution-places', ['name' => 'جديد', 'entity_id' => '{e}']],

            // --- hierarchy administration -----------------------------------
            'classification list' => ['GET', $admin.'/classifications', []],
            'classification detail' => ['GET', $admin.'/classifications/{c}', []],
            'entity list' => ['GET', $admin.'/entities', []],
            'entity detail' => ['GET', $admin.'/entities/{e}', []],
            'place list' => ['GET', $admin.'/distribution-places', []],
            'place detail' => ['GET', $admin.'/distribution-places/{p}', []],
            'assignable users' => ['GET', $admin.'/users/options', []],
            'intake options' => ['GET', $admin.'/classifications/{c}/intake-options', []],
            'legacy party target' => ['GET', $admin.'/intake-parties/1/classification', []],
            'hierarchy create' => ['POST', $admin.'/classifications', ['name' => 'جديد']],
            'hierarchy update' => ['PATCH', $admin.'/classifications/{c}', ['name' => 'مُغيّر']],
            'hierarchy status' => ['POST', $admin.'/classifications/{c}/status', ['is_active' => false]],
            'scope grant assign' => ['POST', $admin.'/classifications/{c}/users', ['user_id' => 1]],
            'scope grant revoke' => ['DELETE', $admin.'/classifications/{c}/users', ['user_id' => 1]],
            'intake group' => ['POST', $admin.'/classifications/{c}/intake-group', ['intake_group_id' => null]],
            'intake sender attach' => ['POST', $admin.'/classifications/{c}/senders', ['sender_id' => 1]],
            'intake sender detach' => ['DELETE', $admin.'/classifications/{c}/senders/1', []],
            'intake supervisor add' => ['POST', $admin.'/classifications/{c}/supervisors', ['user_id' => 1]],
            'intake supervisor update' => ['PATCH', $admin.'/classifications/{c}/supervisors/1', ['name' => 'م']],
            'intake supervisor disable' => ['DELETE', $admin.'/classifications/{c}/supervisors/1', []],
            'intake operator attach' => ['POST', $admin.'/classifications/{c}/operators', ['operator_id' => 1]],
            'intake operator detach' => ['DELETE', $admin.'/classifications/{c}/operators/1', []],
        ];
    }

    private const FAKE_REFERENCE = '0123456789012345678901234567890123456789';

    /** A well-formed pending-name hash, so the route is refused on authorization. */
    private const FAKE_HASH = 'abcdef0123456789abcdef0123456789abcdef0123456789abcdef0123456789';

    #[DataProvider('accountAndHierarchyRoutes')]
    public function test_billing_is_denied_on_every_account_and_hierarchy_route(string $method, string $uri, array $body): void
    {
        $this->loginAs(User::ROLE_BILLING);

        $response = $this->send($method, $this->substitute($uri), $this->substituteBody($body));

        $this->assertContains(
            $response->getStatusCode(),
            [403, 404],
            "Billing reached {$method} {$uri} with HTTP {$response->getStatusCode()}.",
        );
        $this->assertNoSecretsIn($response, "{$method} {$uri}");
    }

    #[DataProvider('accountAndHierarchyRoutes')]
    public function test_an_explicit_grant_does_not_reopen_a_route_for_billing(string $method, string $uri, array $body): void
    {
        // Defence in depth: the seeded role rows are gone, but a hand-issued
        // per-user grant would otherwise walk straight past that. The role
        // itself is the boundary, not the rows.
        $billing = $this->loginAs(User::ROLE_BILLING);
        foreach (app(PlatformPermissionService::class)->explicitPermissionKeys() as $key) {
            app(PlatformPermissionService::class)->bootstrapGrant($billing, $key, new GrantExplicitPermissionCommand);
        }

        $response = $this->send($method, $this->substitute($uri), $this->substituteBody($body));

        $this->assertContains($response->getStatusCode(), [403, 404], "{$method} {$uri} reopened by an explicit grant.");
        $this->assertNoSecretsIn($response, "{$method} {$uri}");
    }

    public function test_a_scope_grant_does_not_give_billing_account_rows(): void
    {
        $billing = $this->loginAs(User::ROLE_BILLING);
        (new UserScopeGrant)->forceFill([
            'user_id' => $billing->id, 'classification_id' => $this->classification->id, 'granted_at' => now(),
        ])->save();

        $response = $this->send('GET', '/api/accounts/starlink-accounts', []);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertNoSecretsIn($response, 'account list with a scope grant');
    }

    public function test_the_permission_service_denies_billing_every_non_activation_permission(): void
    {
        $billing = $this->user(User::ROLE_BILLING);
        $permissions = app(PlatformPermissionService::class);

        foreach ([
            PlatformPermissionService::ACCOUNTS_VIEW,
            PlatformPermissionService::ACCOUNTS_VIEW_ALL,
            PlatformPermissionService::ACCOUNTS_SENSITIVE_VIEW,
            PlatformPermissionService::ACCOUNTS_EXPORT,
            PlatformPermissionService::ACCOUNTS_CREATE,
            PlatformPermissionService::ACCOUNTS_UPDATE,
            PlatformPermissionService::ACCOUNTS_DELETE,
            PlatformPermissionService::ACCOUNTS_IMPORT,
            PlatformPermissionService::ACCOUNTS_SCOPE_GRANTS_MANAGE,
            PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE,
            PlatformPermissionService::MASTER_DATA_ENTITIES_MANAGE,
            PlatformPermissionService::MASTER_DATA_PLACES_MANAGE,
            PlatformPermissionService::TELEGRAM_LOOKUP_USE,
            PlatformPermissionService::TELEGRAM_LOOKUP_AUDIT_VIEW,
            PlatformPermissionService::PERMISSIONS_MANAGE,
        ] as $permission) {
            $this->assertFalse($permissions->allows($billing, $permission), "billing must not hold {$permission}");
        }
    }

    public function test_the_seeded_role_rows_were_actually_revoked(): void
    {
        // The invariant in the service is the backstop; the rows themselves
        // must be gone, or a future refactor of the service silently restores
        // access.
        foreach (['starlink-accounts.view', 'starlink-accounts.sensitive-fields.view'] as $key) {
            $this->assertDatabaseMissing('platform_role_permissions', [
                'role' => User::ROLE_BILLING,
                'permission_id' => \DB::table('platform_permissions')->where('key', $key)->value('id'),
            ]);
        }
    }

    public function test_billing_keeps_the_permissions_its_activation_workflow_needs(): void
    {
        $billing = $this->user(User::ROLE_BILLING);
        $permissions = app(PlatformPermissionService::class);

        $this->assertTrue($permissions->allows($billing, PlatformPermissionService::ACTIVATIONS_VIEW));
        $this->assertTrue($permissions->allows($billing, PlatformPermissionService::ACTIVATIONS_PROCESS));
    }

    public function test_employee_and_admin_are_unaffected(): void
    {
        // The isolation must be billing-shaped, not a blanket tightening.
        $permissions = app(PlatformPermissionService::class);

        foreach ([User::ROLE_ADMIN, User::ROLE_EMPLOYEE] as $role) {
            $this->assertTrue(
                $permissions->allows($this->user($role, $role.'@keep.test'), PlatformPermissionService::ACCOUNTS_VIEW),
                "{$role} must keep account view",
            );
        }
    }

    // ---- helpers ------------------------------------------------------------

    /** @param array<string,mixed> $body */
    private function send(string $method, string $uri, array $body): TestResponse
    {
        $this->withSession(['2fa_verified_at' => time()])->withHeaders(['Referer' => 'http://localhost/']);

        return $this->json($method, $uri, $body);
    }

    private function substitute(string $uri): string
    {
        return strtr($uri, [
            '{c}' => (string) $this->classification->id,
            '{e}' => (string) $this->entity->id,
            '{p}' => (string) $this->place->id,
            '{a}' => (string) $this->account->id,
        ]);
    }

    /**
     * @param  array<string,mixed>  $body
     * @return array<string,mixed>
     */
    private function substituteBody(array $body): array
    {
        return array_map(function ($value) {
            if (! is_string($value)) {
                return $value;
            }
            $resolved = $this->substitute($value);

            // `{c}` and friends stand in for integer ids; hand them back as
            // integers so validation sees a well-formed payload and the route
            // is refused on authorization rather than on shape.
            return $resolved !== $value && ctype_digit($resolved) ? (int) $resolved : $resolved;
        }, $body);
    }

    private function assertNoSecretsIn(TestResponse $response, string $label): void
    {
        $content = (string) $response->getContent();
        foreach (self::SECRETS as $secret) {
            $this->assertStringNotContainsString($secret, $content, "{$label} leaked [{$secret}]");
        }
    }

    private function user(string $role, string $email = 'billing@example.test'): User
    {
        $user = User::factory()->create([
            'email' => $email,
            'role' => $role,
            'is_admin' => $role === User::ROLE_ADMIN,
            'password' => 'CorrectHorse99',
        ]);

        return $user->fresh();
    }

    private function loginAs(string $role): User
    {
        $user = $this->user($role);
        $svc = app(TwoFactorService::class);
        $payload = $svc->beginSetup($user);
        $svc->confirmSetup($user, $this->totpCodeFor($payload['secret']));
        $user = $user->fresh();
        $this->actingAs($user);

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
            $buf = ($buf << 5) | (int) strpos($alphabet, $b32[$i]);
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($buf >> $bits) & 0xFF);
            }
        }
        $h = hash_hmac('sha1', pack('N*', 0).pack('N*', (int) floor(time() / 30)), $out, true);
        $offset = ord($h[strlen($h) - 1]) & 0x0F;
        $value = ((ord($h[$offset]) & 0x7F) << 24) | ((ord($h[$offset + 1]) & 0xFF) << 16)
            | ((ord($h[$offset + 2]) & 0xFF) << 8) | (ord($h[$offset + 3]) & 0xFF);

        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }
}
