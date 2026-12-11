<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingCapturer;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use App\Platform\Tokens\Services\PairingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Direct Starlink accounts are paid one at a time, and LEVANT may never have heard of them.
 *
 * The previous admin-login design assumed one provider login reaching many ACCs
 * that LEVANT already knew. That is not the estate: there are thousands of
 * INDEPENDENT Starlink accounts, each its own login, and the supplier pays them
 * before Data Entry has synchronised them — sometimes before any request has
 * arrived at all. Every gate that design added is therefore a gate the real
 * workflow cannot pass:
 *
 *   - an exact `user_starlink_accounts` row per provider login — unmanageable
 *     at 3,000 logins and meaningless for a login nobody has registered;
 *   - the ACC resolving to exactly one `starlink_accounts` row — the row does
 *     not exist yet;
 *   - that row carrying a `billing_account` — a direct account has none;
 *   - a `provider_billing_capturers` assignment for that mailbox — likewise.
 *
 * So the direct path drops all four and authorises on ONE explicit permission
 * instead. That scales: `provider-billing.direct-capture` is granted once and
 * covers every independent account, however many there turn out to be.
 *
 * The Billing-mailbox path is untouched. It has a real aggregate mailbox, a
 * real assignment, and that boundary stays exactly where it was.
 */
final class ProviderBillingDirectCaptureTest extends TestCase
{
    use RefreshDatabase;

    private const CAPTURE = '/api/starlink/provider-billing/entries';

    private const CONTEXT = '/api/starlink/provider-billing/context';

    /** A standalone Starlink login. Not a `bg-*` mailbox. */
    private const DIRECT_LOGIN = 'shamstar.site@example.test';

    private const MAILBOX = 'bg.13';

    private const MAILBOX_EMAIL = 'bg-13@example.test';

    /** An ACC LEVANT has never seen, and does not need to. */
    private const UNKNOWN_ACC = 'ACC-DF-73864940-28416-27';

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

        $this->token = $this->tokenFor($this->supplier);
    }

    // ---- THE ROOT CAUSE ------------------------------------------------------

    /**
     * The exact request the real supplier makes, and the exact refusal they get.
     *
     * Everything here is legitimate: a supplier who may capture, signed into a
     * real standalone Starlink account, reading a real ACC off the page. It is
     * refused solely because LEVANT has never heard of the account — which is
     * the normal state of an account Data Entry has not reached yet.
     *
     * This is the regression. It must pass once the direct path exists.
     */
    public function test_a_direct_account_capture_is_not_refused_for_being_unknown_to_levent(): void
    {
        $this->grant($this->supplier, PlatformPermissionService::PROVIDER_BILLING_DIRECT_CAPTURE);

        // Deliberately none of the four things the old design demanded.
        $this->assertSame(0, StarlinkAccount::query()->where('acc_number', self::UNKNOWN_ACC)->count());
        $this->assertSame(0, ProviderBillingCapturer::query()->where('user_id', $this->supplier->id)->count());

        $this->capture([
            'provider_billing_email' => self::DIRECT_LOGIN,
            'acc' => self::UNKNOWN_ACC,
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();
        $this->assertSame(self::UNKNOWN_ACC, $entry->acc_snapshot);
    }

    // ---- 1-3. the Billing mailbox path is unchanged --------------------------

    public function test_a_billing_mailbox_still_requires_an_active_assignment(): void
    {
        $this->grant($this->supplier, PlatformPermissionService::PROVIDER_BILLING_DIRECT_CAPTURE);

        // Direct-capture must not become a skeleton key for the aggregate
        // mailboxes: those still need their own assignment.
        $this->capture(['provider_billing_email' => self::MAILBOX_EMAIL])
            ->assertStatus(403);

        $this->assertSame(0, ProviderBillingEntry::query()->count());
    }

    public function test_billing_mode_records_the_billing_account_operation_type(): void
    {
        $this->assign($this->supplier, self::MAILBOX);

        $this->capture(['provider_billing_email' => self::MAILBOX_EMAIL])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();
        $this->assertSame(ProviderBillingEntry::OPERATION_BILLING_ACCOUNT, $entry->operation_type);
        $this->assertSame(self::MAILBOX, $entry->billing_account);
    }

    public function test_a_billing_client_cannot_forge_a_direct_operation_type(): void
    {
        // Refused rather than ignored. An ignored parameter reads to the next
        // maintainer like an accepted one.
        $this->assign($this->supplier, self::MAILBOX);

        $this->capture([
            'provider_billing_email' => self::MAILBOX_EMAIL,
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
        ])->assertStatus(422);

        $this->assertSame(0, ProviderBillingEntry::query()->count());
    }

    // ---- 4-6. the direct permission is its own boundary ----------------------

    public function test_direct_capture_requires_the_capture_permission(): void
    {
        $stranger = User::factory()->create(['role' => User::ROLE_BILLING]);
        $this->grant($stranger, PlatformPermissionService::PROVIDER_BILLING_DIRECT_CAPTURE);

        $this->capture([
            'provider_billing_email' => self::DIRECT_LOGIN,
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
        ], $this->tokenFor($stranger))->assertStatus(403);
    }

    public function test_capture_alone_cannot_use_the_direct_path(): void
    {
        /*
         * The scalability of one permission is only safe because it is a real
         * boundary. Without this, `provider-billing.capture` — which every
         * mailbox supplier holds — would silently become authority over every
         * independent account in the estate.
         */
        $this->capture([
            'provider_billing_email' => self::DIRECT_LOGIN,
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
        ])->assertStatus(403);

        $this->assertSame(0, ProviderBillingEntry::query()->count());
    }

    public function test_no_role_confers_the_direct_permission(): void
    {
        /*
         * Asserted behaviourally rather than by reading a constant: what matters
         * is that `allows()` refuses it to every role, not that a particular
         * list contains it. It authorises money against accounts nobody has
         * registered, so it has to name a person.
         */
        $permissions = app(PlatformPermissionService::class);

        foreach (User::ROLES as $role) {
            $user = User::factory()->create([
                'role' => $role,
                'is_admin' => $role === User::ROLE_ADMIN,
            ]);

            $this->assertFalse(
                $permissions->allows($user->fresh(), PlatformPermissionService::PROVIDER_BILLING_DIRECT_CAPTURE),
                "the {$role} role confers direct-capture",
            );
        }

        // The control: a named grant does work, or the loop above would pass
        // against a permission nobody can ever hold.
        $named = User::factory()->create(['role' => User::ROLE_BILLING]);
        $this->grant($named, PlatformPermissionService::PROVIDER_BILLING_DIRECT_CAPTURE);
        $this->assertTrue(
            $permissions->allows($named->fresh(), PlatformPermissionService::PROVIDER_BILLING_DIRECT_CAPTURE),
        );
    }

    // ---- 7-11. neither LEVANT membership nor any grant row is required -------

    public function test_both_direct_operation_types_succeed_for_an_unknown_acc(): void
    {
        $this->grant($this->supplier, PlatformPermissionService::PROVIDER_BILLING_DIRECT_CAPTURE);

        foreach ([
            ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
            ProviderBillingEntry::OPERATION_TRANSFER_OR_RENEWAL,
        ] as $type) {
            $this->capture([
                'provider_billing_email' => self::DIRECT_LOGIN,
                'acc' => 'ACC-DF-9000000'.strlen($type).'-11111-22',
                'operation_type' => $type,
                'submission_uuid' => (string) Str::uuid(),
            ])->assertStatus(201);
        }

        $this->assertSame(2, ProviderBillingEntry::query()->count());
        $this->assertSame(
            [ProviderBillingEntry::OPERATION_NEW_ACTIVATION, ProviderBillingEntry::OPERATION_TRANSFER_OR_RENEWAL],
            ProviderBillingEntry::query()->orderBy('id')->pluck('operation_type')->all(),
        );
    }

    // ---- 12-16. the ACC and the operation type are still validated -----------

    #[DataProvider('badAccs')]
    public function test_an_empty_or_malformed_acc_is_refused(string $acc): void
    {
        $this->grant($this->supplier, PlatformPermissionService::PROVIDER_BILLING_DIRECT_CAPTURE);

        /*
         * Not requiring LEVANT membership is not the same as not validating.
         * The extension reads the ACC off the provider's page, which is
         * evidence and not proof — the payload is still untrusted input, and
         * this value becomes an immutable financial snapshot.
         */
        $this->capture([
            'provider_billing_email' => self::DIRECT_LOGIN,
            'acc' => $acc,
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
        ])->assertStatus(422);

        $this->assertSame(0, ProviderBillingEntry::query()->count());
    }

    /** @return array<string,array{string}> */
    public static function badAccs(): array
    {
        return [
            'empty' => [''],
            'whitespace' => ['   '],
            'formula' => ['=HYPERLINK("http://x","a")'],
            'newline' => ["ACC-1\n2"],
            'markup' => ['ACC-<script>'],
            'oversized' => [str_repeat('A', 200)],
        ];
    }

    public function test_a_direct_capture_without_an_operation_type_is_refused(): void
    {
        $this->grant($this->supplier, PlatformPermissionService::PROVIDER_BILLING_DIRECT_CAPTURE);

        // No default is chosen for the supplier: which operation this was is a
        // financial fact only they know.
        $this->capture(['provider_billing_email' => self::DIRECT_LOGIN])->assertStatus(422);

        $this->assertSame(0, ProviderBillingEntry::query()->count());
    }

    public function test_an_invalid_operation_type_is_refused(): void
    {
        $this->grant($this->supplier, PlatformPermissionService::PROVIDER_BILLING_DIRECT_CAPTURE);

        foreach (['renewal', 'BILLING_ACCOUNT', 'new activation', '1'] as $bad) {
            $this->capture([
                'provider_billing_email' => self::DIRECT_LOGIN,
                'operation_type' => $bad,
                'submission_uuid' => (string) Str::uuid(),
            ])->assertStatus(422);
        }

        $this->assertSame(0, ProviderBillingEntry::query()->count());
    }

    public function test_a_direct_client_cannot_claim_the_billing_account_operation_type(): void
    {
        $this->grant($this->supplier, PlatformPermissionService::PROVIDER_BILLING_DIRECT_CAPTURE);

        $this->capture([
            'provider_billing_email' => self::DIRECT_LOGIN,
            'operation_type' => ProviderBillingEntry::OPERATION_BILLING_ACCOUNT,
        ])->assertStatus(422);

        $this->assertSame(0, ProviderBillingEntry::query()->count());
    }

    // ---- 17-18. revocation --------------------------------------------------

    public function test_a_disabled_supplier_cannot_capture_directly(): void
    {
        $this->grant($this->supplier, PlatformPermissionService::PROVIDER_BILLING_DIRECT_CAPTURE);
        $this->supplier->forceFill(['disabled_at' => now()])->save();

        $this->capture([
            'provider_billing_email' => self::DIRECT_LOGIN,
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
        ])->assertStatus(401)->assertJsonPath('code', 'account_disabled');
    }

    public function test_revoking_direct_capture_stops_the_next_capture(): void
    {
        $this->grant($this->supplier, PlatformPermissionService::PROVIDER_BILLING_DIRECT_CAPTURE);

        $this->capture([
            'provider_billing_email' => self::DIRECT_LOGIN,
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
        ])->assertStatus(201);

        $this->revokeDirectCapture();

        // Same token, same session. Authority is re-read on every request.
        $this->capture([
            'provider_billing_email' => self::DIRECT_LOGIN,
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
            'submission_uuid' => (string) Str::uuid(),
        ])->assertStatus(403);

        // The payment already recorded is untouched: revoking permission stops
        // new captures, it does not rewrite history.
        $this->assertSame(1, ProviderBillingEntry::query()->count());
    }

    // ---- 19-23. what a direct entry stores ----------------------------------

    public function test_a_direct_entry_records_the_acc_login_and_actor_but_no_billing_account(): void
    {
        $this->grant($this->supplier, PlatformPermissionService::PROVIDER_BILLING_DIRECT_CAPTURE);

        $this->capture([
            'provider_billing_email' => self::DIRECT_LOGIN,
            'acc' => '  '.self::UNKNOWN_ACC.'  ',
            'operation_type' => ProviderBillingEntry::OPERATION_TRANSFER_OR_RENEWAL,
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();

        $this->assertSame(self::UNKNOWN_ACC, $entry->acc_snapshot, 'the ACC was not normalised');
        $this->assertSame(self::DIRECT_LOGIN, $entry->provider_login_snapshot);
        $this->assertSame($this->supplier->id, (int) $entry->recorded_by_user_id);

        /*
         * No fabricated mailbox. A direct account has no billing account, and
         * writing the provider login into that column would make an audit
         * identity look like a financial grouping — the two are different
         * things and the ledger has to stay honest about which it holds.
         */
        $this->assertNull($entry->billing_account);
        $this->assertNotSame(self::DIRECT_LOGIN, $entry->billing_account);
    }

    public function test_creating_the_account_in_levent_later_changes_nothing(): void
    {
        $this->grant($this->supplier, PlatformPermissionService::PROVIDER_BILLING_DIRECT_CAPTURE);

        $this->capture([
            'provider_billing_email' => self::DIRECT_LOGIN,
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
        ])->assertStatus(201);

        $before = ProviderBillingEntry::query()->firstOrFail()->toArray();

        // Data Entry catches up a week later. There is no reconciliation, no
        // auto-link and no background job: the ACC snapshot was always the
        // point, and history does not move.
        $account = StarlinkAccount::createWithNumber([
            'account_number' => '900123',
            'device_type' => 'standard',
            'acc_number' => self::UNKNOWN_ACC,
        ]);

        $this->assertSame($before, ProviderBillingEntry::query()->firstOrFail()->fresh()->toArray());
        $this->assertNull(ProviderBillingEntry::query()->firstOrFail()->starlink_account_id);
        $this->assertNotNull($account->id);
    }

    // ---- idempotency --------------------------------------------------------

    public function test_a_replayed_uuid_cannot_change_the_operation_type(): void
    {
        /*
         * The operation type is financially meaningful, so it is part of what a
         * submission IS. A retry that arrives claiming a different operation is
         * not the same act, and answering `200 fine` to it would let one id
         * quietly stand for two different pieces of financial history.
         */
        $this->grant($this->supplier, PlatformPermissionService::PROVIDER_BILLING_DIRECT_CAPTURE);

        $uuid = (string) Str::uuid();

        $this->capture([
            'provider_billing_email' => self::DIRECT_LOGIN,
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
            'submission_uuid' => $uuid,
        ])->assertStatus(201);

        $this->capture([
            'provider_billing_email' => self::DIRECT_LOGIN,
            'operation_type' => ProviderBillingEntry::OPERATION_TRANSFER_OR_RENEWAL,
            'submission_uuid' => $uuid,
        ])->assertStatus(409);

        $this->assertSame(
            ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
            ProviderBillingEntry::query()->sole()->operation_type,
        );
    }

    public function test_an_identical_replay_still_returns_the_original(): void
    {
        // The control: genuine retries on a flaky network must stay safe.
        $this->grant($this->supplier, PlatformPermissionService::PROVIDER_BILLING_DIRECT_CAPTURE);

        $payload = [
            'provider_billing_email' => self::DIRECT_LOGIN,
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
            'submission_uuid' => (string) Str::uuid(),
        ];

        $this->capture($payload)->assertStatus(201);
        $this->capture($payload)->assertStatus(200);

        $this->assertSame(1, ProviderBillingEntry::query()->count());
    }

    // ---- context tells the panel which mode it is in ------------------------

    public function test_context_reports_the_mode_the_server_derived(): void
    {
        $this->grant($this->supplier, PlatformPermissionService::PROVIDER_BILLING_DIRECT_CAPTURE);
        $this->assign($this->supplier, self::MAILBOX);

        $this->context(['provider_billing_email' => self::DIRECT_LOGIN])
            ->assertOk()
            ->assertJsonPath('capture_mode', 'direct')
            ->assertJsonPath('operation_type_required', true);

        $this->context(['provider_billing_email' => self::MAILBOX_EMAIL])
            ->assertOk()
            ->assertJsonPath('capture_mode', 'billing')
            ->assertJsonPath('operation_type_required', false);
    }

    // ---- the ACC that EXISTS (the production 500) ---------------------------

    /**
     * A direct capture whose ACC is already in LEVANT.
     *
     * This is the production 500, reproduced: `sameMailbox()` takes a `string`
     * second argument and a direct capture's mailbox is NULL by contract, so
     * the moment the ACC resolved to a real account the match arm called it
     * with null and PHP threw a TypeError.
     *
     * Every existing direct-capture test used an ACC that does NOT exist, so
     * `$account === null` short-circuited the match before `sameMailbox()` was
     * ever reached. The whole path was covered except the one branch that could
     * crash — which is why the suite was green and production was not.
     */
    public function test_a_direct_capture_on_a_known_acc_does_not_crash(): void
    {
        $this->grant($this->supplier, PlatformPermissionService::PROVIDER_BILLING_DIRECT_CAPTURE);

        // The account exists AND carries a mailbox of its own — the shape most
        // likely to tempt a comparison.
        $account = StarlinkAccount::createWithNumber([
            'account_number' => '910001',
            'device_type' => 'standard',
            'acc_number' => self::UNKNOWN_ACC,
        ]);
        // `billing_account` is CATEGORY_FINANCIAL and not mass-assignable, so
        // `create()` drops it silently.
        $account->forceFill(['billing_account' => 'bg.13'])->save();

        $this->capture([
            'provider_billing_email' => self::DIRECT_LOGIN,
            'acc' => self::UNKNOWN_ACC,
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->sole();

        $this->assertNull($entry->billing_account, 'a direct capture fabricates no mailbox');
        $this->assertSame($account->id, $entry->starlink_account_id);
        /*
         * MATCHED, not MISMATCH.
         *
         * There is no captured mailbox for the account's own to disagree with.
         * MISMATCH drives the "يحتاج مراجعة" queue and would put every direct
         * capture on a known account into it.
         */
        $this->assertSame(ProviderBillingEntry::MATCHED, $entry->match_state);
        // The account's own mailbox is still recorded, so nothing is lost by
        // not claiming a disagreement.
        $this->assertSame('bg.13', $entry->account_billing_account_snapshot);
    }

    /** The other direct operation takes the identical path. */
    public function test_a_transfer_or_renewal_on_a_known_acc_does_not_crash(): void
    {
        $this->grant($this->supplier, PlatformPermissionService::PROVIDER_BILLING_DIRECT_CAPTURE);

        StarlinkAccount::createWithNumber([
            'account_number' => '910002', 'device_type' => 'standard',
            'acc_number' => self::UNKNOWN_ACC,
        ])->forceFill(['billing_account' => 'bg.18'])->save();

        $this->capture([
            'provider_billing_email' => self::DIRECT_LOGIN,
            'acc' => self::UNKNOWN_ACC,
            'operation_type' => ProviderBillingEntry::OPERATION_TRANSFER_OR_RENEWAL,
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->sole();

        $this->assertSame(ProviderBillingEntry::OPERATION_TRANSFER_OR_RENEWAL, $entry->operation_type);
        $this->assertSame(ProviderBillingEntry::MATCHED, $entry->match_state);
        $this->assertNull($entry->billing_account);
    }

    /**
     * A NULL mailbox never satisfies a REAL one.
     *
     * The asymmetry is the whole point of the fix and is easy to lose: a direct
     * capture has no mailbox to contradict, but an ACCOUNT with no mailbox
     * captured THROUGH a real one is a genuine review item and must stay
     * MISMATCH.
     */
    public function test_an_account_with_no_mailbox_still_mismatches_a_real_mailbox_capture(): void
    {
        $this->assign($this->supplier, self::MAILBOX);

        StarlinkAccount::createWithNumber([
            'account_number' => '910003', 'device_type' => 'standard',
            'acc_number' => self::UNKNOWN_ACC,
        ]);

        $this->capture([
            'provider_billing_email' => self::MAILBOX_EMAIL,
            'acc' => self::UNKNOWN_ACC,
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->sole();

        $this->assertSame(self::MAILBOX, $entry->billing_account);
        $this->assertSame(ProviderBillingEntry::MISMATCH, $entry->match_state,
            'a null account mailbox must not silently satisfy a real captured one');
    }

    /** And a real mailbox that genuinely agrees is still MATCHED. */
    public function test_a_mailbox_capture_on_its_own_account_still_matches(): void
    {
        $this->assign($this->supplier, self::MAILBOX);

        StarlinkAccount::createWithNumber([
            'account_number' => '910004', 'device_type' => 'standard',
            'acc_number' => self::UNKNOWN_ACC,
        ])->forceFill(['billing_account' => self::MAILBOX])->save();

        $this->capture([
            'provider_billing_email' => self::MAILBOX_EMAIL,
            'acc' => self::UNKNOWN_ACC,
        ])->assertStatus(201);

        $this->assertSame(ProviderBillingEntry::MATCHED,
            ProviderBillingEntry::query()->sole()->match_state);
    }

    /**
     * The failed request wrote nothing, and a retry is still one entry.
     *
     * The TypeError fired before the insert AND inside `DB::transaction`, so
     * the row could not exist either way. This proves the surviving half: the
     * same `submission_uuid` replayed after a fix returns the original rather
     * than recording the payment twice.
     */
    public function test_a_replayed_direct_capture_is_still_one_entry(): void
    {
        $this->grant($this->supplier, PlatformPermissionService::PROVIDER_BILLING_DIRECT_CAPTURE);

        StarlinkAccount::createWithNumber([
            'account_number' => '910005', 'device_type' => 'standard',
            'acc_number' => self::UNKNOWN_ACC,
        ]);

        $uuid = (string) Str::uuid();
        $body = [
            'submission_uuid' => $uuid,
            'provider_billing_email' => self::DIRECT_LOGIN,
            'acc' => self::UNKNOWN_ACC,
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
        ];

        $this->capture($body)->assertStatus(201);
        $this->capture($body)->assertStatus(200);

        $this->assertSame(1, ProviderBillingEntry::query()->count());
    }

    // ---- helpers -------------------------------------------------------------

    /** @param  array<string,mixed>  $overrides */
    private function capture(array $overrides = [], ?string $token = null): TestResponse
    {
        return $this->withToken($token ?? $this->token)->postJson(self::CAPTURE, array_merge([
            'submission_uuid' => (string) Str::uuid(),
            'acc' => self::UNKNOWN_ACC,
            'provider_billing_email' => self::MAILBOX_EMAIL,
            'amount_usd' => '115',
            'due_date' => '2026-10-08',
        ], $overrides));
    }

    /** @param  array<string,mixed>  $overrides */
    private function context(array $overrides = []): TestResponse
    {
        return $this->withToken($this->token)->postJson(self::CONTEXT, array_merge([
            'acc' => self::UNKNOWN_ACC,
            'due_date' => '2026-10-08',
        ], $overrides));
    }

    private function tokenFor(User $user): string
    {
        return $user->createToken('supplier', [
            PairingService::TOKEN_ABILITY,
            PairingService::PROVIDER_BILLING_ABILITY,
        ], now()->addYears(5))->plainTextToken;
    }

    private function grant(User $user, string $permission): void
    {
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user->fresh(), $permission, new GrantExplicitPermissionCommand,
        );
    }

    private function revokeDirectCapture(): void
    {
        DB::table('platform_user_permissions')
            ->where('user_id', $this->supplier->id)
            ->whereIn('permission_id', DB::table('platform_permissions')
                ->where('key', PlatformPermissionService::PROVIDER_BILLING_DIRECT_CAPTURE)
                ->pluck('id'))
            ->delete();
    }

    private function assign(User $user, string $mailbox): void
    {
        ProviderBillingCapturer::query()->create([
            'user_id' => $user->id,
            'billing_account' => $mailbox,
            'is_active' => true,
        ]);
    }
}
