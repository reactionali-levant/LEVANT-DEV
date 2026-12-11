<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingCapturer;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkHelper\Models\UserStarlinkAccount;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use App\Platform\Tokens\Services\PairingService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The aggregate Billing mailbox boundary, which the direct path does not touch.
 *
 * This file used to assert an admin-login model built on a wrong reading of the
 * business: an exact `user_starlink_accounts` row per provider login, the ACC
 * resolving to a LEVANT account, that account carrying a billing account, and an
 * assignment for it. The estate is not shaped that way — thousands of
 * independent accounts are paid before LEVANT has ever heard of them — so those
 * twelve tests asserted a boundary that no longer exists and were removed
 * rather than adjusted. `ProviderBillingDirectCaptureTest` replaces them with
 * the real one.
 *
 * What survives here is everything that was never about that model, and it is
 * the half worth keeping: a mailbox still needs its assignment, a refused
 * mailbox claim is not rescued by falling through to another path, revocation
 * lands on the next request, a disabled supplier is refused, the mailbox path
 * still records unmatched entries, and the context endpoint is not an oracle.
 */
final class ProviderBillingMailboxBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private const CAPTURE = '/api/starlink/provider-billing/entries';

    /** The Starlink Admin login the supplier is signed in as. Not a mailbox. */
    private const ADMIN_LOGIN = 'shamstar.site@example.test';

    private const MAILBOX = 'bg.13';

    private const MAILBOX_EMAIL = 'bg-13@example.test';

    private const ACC = 'ACC-DF-73864940-28416-27';

    /** An ACC whose money belongs to a mailbox this supplier does not hold. */
    private const FOREIGN_ACC = 'ACC-DF-99999990-11111-22';

    private const FOREIGN_MAILBOX = 'bg.19';

    private User $supplier;

    private string $token;

    /**
     * The instant every test here runs at, frozen before anything is created.
     *
     * The fixtures are dated August–October 2026 and the capture and evidence
     * windows are measured back from today, so on the real clock these tests
     * start failing once those dates fall outside the window (from 2028),
     * whatever the code does. 12:00 UTC is 15:00 in Istanbul: one day on both
     * calendars.
     */
    private const NOW = '2026-09-20 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(self::NOW);

        RateLimiter::clear('starlink-ops:1');
        Cache::flush();

        $this->supplier = User::factory()->create(['role' => User::ROLE_BILLING]);
        $this->grant($this->supplier, PlatformPermissionService::PROVIDER_BILLING_CAPTURE);
        $this->assign($this->supplier, self::MAILBOX);

        $this->token = $this->tokenFor($this->supplier);
    }

    // ---- 1-2. the Billing mailbox path is untouched --------------------------

    public function test_the_billing_mailbox_path_still_works(): void
    {
        $this->account(self::ACC, self::MAILBOX);

        $this->capture(['provider_billing_email' => self::MAILBOX_EMAIL])
            ->assertStatus(201)
            ->assertJsonPath('match_state', ProviderBillingEntry::MATCHED);

        $entry = ProviderBillingEntry::query()->firstOrFail();
        $this->assertSame(self::MAILBOX, $entry->billing_account);
    }

    public function test_a_billing_mailbox_without_an_assignment_is_still_denied(): void
    {
        // A mailbox this person was never issued. Unchanged behaviour, asserted
        // here so the new path cannot become a way around it.
        $this->account(self::ACC, 'bg.19');

        $this->capture(['provider_billing_email' => 'bg-19@example.test'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'billing_account_not_assigned');

        $this->assertSame(0, ProviderBillingEntry::query()->count());
    }

    /**
     * A refused mailbox claim STAYS refused, even when the admin path would
     * have allowed it.
     *
     * The bypass this closes: a supplier legitimately holds an exact
     * `user_starlink_accounts` row for `bg-19@…` — that is simply how they
     * fetch its codes — but is not ASSIGNED `bg.19` for money. Naming that
     * mailbox is refused by the mailbox path. If the resolver then fell through
     * to the admin path, the exact grant would satisfy step 1 and the ACC would
     * resolve to `bg.13`, which they DO hold, and the capture would succeed
     * against a mailbox they never claimed.
     *
     * The money would even land in the right place — which is what makes it
     * dangerous rather than obviously wrong. It would mean the assignment check
     * on a claimed mailbox could always be sidestepped by claiming it.
     */
    public function test_a_refused_mailbox_claim_is_not_rescued_by_another_path(): void
    {
        // Everything the fall-through would need.
        $this->grantLogin($this->supplier, 'bg-19@example.test');
        $this->account(self::ACC, self::MAILBOX);

        $this->capture(['provider_billing_email' => 'bg-19@example.test'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'billing_account_not_assigned');

        $this->assertSame(0, ProviderBillingEntry::query()->count());
    }

    /**
     * Two rows can never carry one ACC, and that is enforced below the service.
     *
     * The capture path treats two matches as no match, and this asserts why
     * that branch is belt-and-braces rather than the load-bearing part:
     * `2026_08_24_000001` made `acc_number` UNIQUE, so the ambiguous state is
     * unreachable even from raw SQL. Worth pinning — if that index were ever
     * relaxed, the "two matches are no match" rule would silently become the
     * only thing standing between a duplicate and money recorded against a
     * guess.
     */
    public function test_the_database_refuses_a_second_account_carrying_one_acc(): void
    {
        $this->account(self::ACC, self::MAILBOX);
        $second = $this->account(self::ACC.'-B', self::MAILBOX);

        $this->expectException(UniqueConstraintViolationException::class);
        StarlinkAccount::query()->whereKey($second->id)->update(['acc_number' => self::ACC]);
    }

    public function test_revoking_the_billing_assignment_denies_the_next_capture(): void
    {
        // setUp() already assigned the mailbox.
        $this->account(self::ACC, self::MAILBOX);

        $this->capture(['provider_billing_email' => self::MAILBOX_EMAIL])->assertStatus(201);

        ProviderBillingCapturer::query()
            ->where('user_id', $this->supplier->id)
            ->update(['is_active' => false]);

        // Same token, same extension session. Authority is re-read per request,
        // never cached from the popup's context call.
        $this->capture([
            'provider_billing_email' => self::MAILBOX_EMAIL,
            'submission_uuid' => (string) Str::uuid(),
        ])->assertStatus(403);

        $this->assertSame(1, ProviderBillingEntry::query()->count());
    }

    public function test_a_disabled_supplier_is_refused_on_the_mailbox_path(): void
    {
        $this->grantLogin($this->supplier, self::ADMIN_LOGIN);
        $this->account(self::ACC, self::MAILBOX);
        $this->supplier->forceFill(['disabled_at' => now()])->save();

        // Refused at the token gate since RequireTokenAbility checks the
        // owner (401 account_disabled); the service's own disabled check stays
        // behind it as defence in depth.
        $this->capture(['provider_billing_email' => self::ADMIN_LOGIN])
            ->assertStatus(401)->assertJsonPath('code', 'account_disabled');

        $this->assertSame(0, ProviderBillingEntry::query()->count());
    }

    /**
     * The mailbox path's unmatched behaviour is NOT widened by any of this.
     *
     * A Billing login capturing an ACC LEVANT has never seen still records an
     * unmatched entry, exactly as before — that is how a supplier's spending is
     * captured before Data Entry has filed the device. Only the ADMIN path
     * fails closed, because only it needs the account to derive a mailbox.
     */
    public function test_the_mailbox_path_still_records_an_unmatched_entry(): void
    {
        $this->capture(['provider_billing_email' => self::MAILBOX_EMAIL])
            ->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();
        $this->assertSame(ProviderBillingEntry::UNMATCHED, $entry->match_state);
        $this->assertSame(self::MAILBOX, $entry->billing_account);
        $this->assertNull($entry->starlink_account_id);
    }

    public function test_context_reveals_no_mailbox_the_caller_is_not_authorized_for(): void
    {
        /*
         * The convenience must not become an oracle. Without the login grant
         * the answer is null — the same answer an unknown ACC gives — so it
         * states nothing about accounts outside this person's scope.
         */
        $this->account(self::ACC, self::MAILBOX);

        $this->withToken($this->token)
            ->postJson('/api/starlink/provider-billing/context', [
                'acc' => self::ACC,
                'due_date' => '2026-09-13',
                'provider_billing_email' => self::ADMIN_LOGIN,
            ])
            ->assertOk()
            ->assertJsonPath('billing_account', null);
    }

    // ---- helpers -------------------------------------------------------------

    /** @param  array<string,mixed>  $overrides */
    private function capture(array $overrides = [], ?string $token = null): TestResponse
    {
        return $this->withToken($token ?? $this->token)->postJson(self::CAPTURE, array_merge([
            'submission_uuid' => (string) Str::uuid(),
            'acc' => self::ACC,
            'provider_billing_email' => self::MAILBOX_EMAIL,
            'amount_usd' => '115',
            'due_date' => '2026-09-13',
        ], $overrides));
    }

    private function tokenFor(User $user): string
    {
        return $user->createToken('supplier', [
            PairingService::TOKEN_ABILITY,
            PairingService::PROVIDER_BILLING_ABILITY,
        ], now()->addDay())->plainTextToken;
    }

    private function account(string $acc, string $mailbox): StarlinkAccount
    {
        static $n = 0;
        $n++;

        $account = StarlinkAccount::createWithNumber([
            'account_number' => (string) (700000 + $n),
            'device_type' => 'standard',
            'acc_number' => $acc,
        ]);

        // `billing_account` is a SENSITIVE_FIELD and not fillable.
        $account->forceFill(['billing_account' => $mailbox])->save();

        return $account->fresh();
    }

    private function grant(User $user, string $permission): void
    {
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user->fresh(),
            $permission,
            new GrantExplicitPermissionCommand,
        );
    }

    private function assign(User $user, string $mailbox): void
    {
        ProviderBillingCapturer::query()->create([
            'user_id' => $user->id,
            'billing_account' => $mailbox,
            'is_active' => true,
        ]);
    }

    private function grantLogin(User $user, string $email): void
    {
        $this->grantLoginRaw($user, $email, wildcard: false);
    }

    private function grantLoginRaw(User $user, string $pattern, bool $wildcard): void
    {
        UserStarlinkAccount::query()->create([
            'user_id' => $user->id,
            'pattern' => $pattern,
            'pattern_lc' => mb_strtolower($pattern),
            'is_wildcard' => $wildcard,
        ]);
    }
}
