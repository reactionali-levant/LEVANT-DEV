<?php

declare(strict_types=1);

namespace Tests\Feature\Platform\AccessControl;

use App\Models\User;
use App\Modules\Accounts\Models\BillingAccountReservation;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\ProviderSync\ProviderSnapshot;
use App\Modules\TelegramAccountLookup\Services\AccountSearchService;
use App\Platform\Auth\Services\PlatformPermissionService as P;
use App\Platform\Tokens\Services\PairingService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * The Extension rule, end to end, beside the surfaces it must NOT widen.
 *
 * One employee restricted to the north Classification; one account in the
 * south. The website and the lookup bot — the one canonical generic scope —
 * must not see it. The Extension — billing, the operations report and provider
 * sync — must operate on it, because `starlink-operations.use` means every
 * account there. Withdraw that permission and every Extension operation stops,
 * whatever the scope says.
 */
final class ExtensionOperationsBoundaryTest extends AccessControlTestCase
{
    private const SERIAL = '4PBA00000201';

    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();

        RateLimiter::clear('starlink-ops:1');
        Cache::flush();
        config([
            'starlink_helper.provider_sync.mode' => 'live',
            'starlink_helper.ops_report.bot_token' => '111111:AAtest-token-value-that-is-long-enough',
            'starlink_helper.ops_report.chat_id' => '-100555',
        ]);
        Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]], 200)]);

        // s1 is account 201, in the south.
        $this->s1->forceFill(['serial_number' => self::SERIAL, 'account_name' => 'SOUTH CUSTOMER'])->saveQuietly();

        $this->employee = $this->user(User::ROLE_EMPLOYEE);
        $this->employee->forceFill(['account_scope_mode' => 'restricted'])->save();
        $this->grant($this->employee, ['classification_id' => $this->north->id]);
        $this->employee = $this->employee->fresh();
    }

    public function test_the_extension_operates_an_account_the_website_and_lookup_cannot_see(): void
    {
        // Website and lookup: the one canonical scope, north only.
        $this->assertSame(['101', '102'], $this->visibleNumbers($this->employee));
        $this->assertSame([], $this->lookup('201'));

        // Extension billing, by the company login.
        $this->ops()->postJson('/api/starlink/billing-account/reservations', [
            'alias_evidence' => [['source' => 'auth_user', 'email' => 'ahmadsyria201@shamstar.site']],
            'billing_day' => 14,
        ])->assertCreated();

        // Extension operations report, by the device.
        $this->ops()->postJson('/api/starlink/operations/report', ['message' => 'تقرير', 'dish_serial_number' => self::SERIAL])
            ->assertOk()->assertJsonPath('outcome', 'sent');

        // Extension provider sync.
        $this->ops()->postJson('/api/starlink/operations/provider-sync', $this->snapshot('201', self::SERIAL))
            ->assertOk()->assertJsonPath('outcome', 'safe_provider_update');

        // And nothing widened: the website and lookup still cannot see it.
        $this->assertSame(['101', '102'], $this->visibleNumbers($this->employee));
        $this->assertSame([], $this->lookup('201'));
    }

    public function test_without_the_permission_no_extension_operation_runs_even_on_a_visible_account(): void
    {
        $this->rowOverride($this->employee, P::STARLINK_OPERATIONS_USE, P::EFFECT_DENY);
        $this->n1->forceFill(['serial_number' => '4PBA00000101'])->saveQuietly();

        // n1 (101) is inside the employee's scope; the scope rescues nothing.
        $this->ops()->postJson('/api/starlink/billing-account/reservations', [
            'alias_evidence' => [['source' => 'auth_user', 'email' => 'ahmadsyria101@shamstar.site']],
            'billing_day' => 14,
        ])->assertStatus(403)->assertJsonPath('code', 'forbidden');
        $this->ops()->postJson('/api/starlink/operations/report', ['message' => 'تقرير', 'dish_serial_number' => '4PBA00000101'])
            ->assertStatus(403)->assertJsonPath('code', 'forbidden');
        $this->ops()->postJson('/api/starlink/operations/provider-sync', $this->snapshot('101', '4PBA00000101'))
            ->assertStatus(403)->assertJsonPath('code', 'forbidden');

        Http::assertNothingSent();
        // The website is a different permission: still north.
        $this->assertSame(['101', '102'], $this->visibleNumbers($this->employee));
    }

    public function test_operating_is_not_being_told_about_a_conflicting_account(): void
    {
        // Syncing north account 101 with the dish registered on south 201.
        $response = $this->ops()->postJson('/api/starlink/operations/provider-sync', $this->snapshot('101', self::SERIAL))
            ->assertOk()
            ->assertJsonPath('outcome', 'number_collision')
            ->assertJsonPath('conflict.accounts.0.account_number', null);

        foreach (['201', 'SOUTH CUSTOMER', 'شركة الجنوب', 'فرع الجنوب', 'مستودع الجنوب'] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $response->getContent());
        }
        $this->assertNull($this->n1->fresh()->serial_number);
    }

    public function test_somebody_who_can_see_the_conflicting_account_is_told_its_number(): void
    {
        $admin = $this->user(User::ROLE_ADMIN);

        $this->opsAs($admin)->postJson('/api/starlink/operations/provider-sync', $this->snapshot('101', self::SERIAL))
            ->assertOk()
            ->assertJsonPath('conflict.accounts.0.account_number', '201');
    }

    public function test_271_and_m271_stay_independent_in_grants_and_in_the_extension(): void
    {
        $plain = $this->account('271', $this->southPlace);
        $mini = $this->account('M271', $this->southPlace);
        $this->grant($this->employee, ['starlink_account_id' => $plain->id]);

        $this->assertSame(['101', '102', '271'], $this->visibleNumbers($this->employee));

        // The sham login names M271 — outside the scope, operated anyway —
        // and never touches the 271 the employee can see.
        $this->ops()->postJson('/api/starlink/billing-account/reservations', [
            'alias_evidence' => [['source' => 'auth_user', 'email' => 'ahmadsham271@shamstar.site']],
            'billing_day' => 14,
        ])->assertCreated();

        $this->assertSame(
            (int) $mini->id,
            (int) BillingAccountReservation::query()->sole()->starlink_account_id,
        );
    }

    /**
     * The rule lives in ONE class, and only the operations module asks it.
     *
     * Asserted over the source, because the failure this guards is structural:
     * a second "if they hold starlink-operations.use, allow all" in some other
     * controller would pass every behavioural test above.
     */
    public function test_the_all_account_rule_is_decided_in_one_place_and_asked_only_by_operations(): void
    {
        $users = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path()));
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php'
                && str_contains((string) file_get_contents($file->getPathname()), 'OperationsAuthorizer')) {
                $users[] = str_replace(app_path().'/', '', $file->getPathname());
            }
        }
        sort($users);

        $this->assertSame([
            'Modules/Accounts/Services/ProviderSync/ProviderSyncAccess.php',
            // Read-only allocation proof uses the same operations boundary.
            'Modules/StarlinkHelper/Http/Controllers/Api/BillingAllocationVerificationController.php',
            'Modules/StarlinkHelper/Http/Controllers/Api/BillingReservationController.php',
            'Modules/StarlinkHelper/Http/Controllers/Api/OperationEventController.php',
            // The LEVANT panel's read: mayOperate() for the person, canSee()
            // for what LEVANT holds — the generic scope, never widened.
            'Modules/StarlinkHelper/Http/Controllers/Api/OperationsAccountContextController.php',
            'Modules/StarlinkHelper/Http/Controllers/Api/OperationsController.php',
            'Modules/StarlinkHelper/Http/Controllers/Api/OpsReportController.php',
            // «تغيير الباقة»'s execution claim (0.10.5): mayOperate() for the
            // person, canSee() so a request is claimable only where
            // account-context would name it — the generic scope, never widened.
            'Modules/StarlinkHelper/Http/Controllers/Api/PlanChangeExecutionController.php',
            // Catalog capture uses the same operations permission as other
            // extension reads; it has no account-level effect and performs no
            // provider write.
            'Modules/StarlinkHelper/Http/Controllers/Api/ProviderProductCatalogCaptureController.php',
            // The refusal codes the resolver's answers map to; it decides nothing.
            'Modules/StarlinkHelper/Http/Responses/UnresolvedOperationsTarget.php',
            'Modules/StarlinkHelper/Services/Operations/BillingAllocationVerifier.php',
            'Modules/StarlinkHelper/Services/Operations/BillingTargetResolver.php',
            'Modules/StarlinkHelper/Services/Operations/ExtensionOperationEventService.php',
            'Modules/StarlinkHelper/Services/Operations/OperationsAccountContext.php',
            'Modules/StarlinkHelper/Services/Operations/OperationsAuthorizer.php',
            'Modules/StarlinkHelper/Services/Operations/OperationsSyncAccess.php',
            // The operations route group's comment names it; no route decides.
            'Modules/StarlinkHelper/routes/api.php',
            // The execution service repeats the controller's permission/scope gates.
            'Modules/StarlinkIntake/Services/PlanChange/PlanChangeExecutionService.php',
            'Platform/Admin/UserAccessSummary.php',
        ], $users);

        // And nothing else grants "every account" off the operations key.
        foreach (['Modules/Accounts/Services/AccountScopeResolver.php', 'Modules/TelegramAccountLookup/Services/AccountSearchService.php'] as $generic) {
            $this->assertStringNotContainsString('STARLINK_OPERATIONS_USE', (string) file_get_contents(app_path($generic)));
        }
    }

    // ---- helpers ------------------------------------------------------------------

    private function ops(): self
    {
        return $this->opsAs($this->employee);
    }

    private function opsAs(User $user): self
    {
        $token = $user->createToken('ops', [PairingService::OPERATIONS_ABILITY], now()->addDay())->plainTextToken;

        return $this->withToken($token);
    }

    /** @return list<string> */
    private function lookup(string $term): array
    {
        return app(AccountSearchService::class)->search($this->employee->fresh(), $term)['accounts']
            ->map(static fn (StarlinkAccount $account): string => (string) $account->account_number)
            ->values()->all();
    }

    /** @return array<string,mixed> */
    private function snapshot(string $number, string $serial): array
    {
        return [
            'snapshot_version' => ProviderSnapshot::VERSION,
            'client_operation_id' => (string) Str::uuid(),
            'extension_version' => '0.6.0',
            'observed_at' => '2026-09-27T09:00:00Z',
            'account' => ['provider_account_reference' => null, 'account_name' => 'NEW NAME', 'account_name_source' => 'provider_account'],
            'alias_evidence' => [['source' => 'auth_user', 'email' => "ahmadsyria{$number}@shamstar.site"]],
            'service_line' => [
                'service_line_id' => 'SL-1000'.$number.'-80',
                'account_reference_id' => null,
                'terminal_status' => 'selected',
                'terminal' => ['dish_serial_number' => $serial, 'kit_number' => null, 'user_terminal_id' => null],
                'subscription' => ['product_id' => 'cy-consumer-subscription-roam-100', 'product_description' => null, 'active' => true, 'is_suspended' => false, 'is_paused' => false],
            ],
            'billing' => null,
            'billing_contacts' => null,
            'read_errors' => [],
        ];
    }

    /** @param array<string,int> $columns */
    private function grant(User $user, array $columns): void
    {
        $row = new UserScopeGrant;
        $row->forceFill($columns + ['user_id' => $user->id, 'granted_at' => now()])->save();
    }
}
