<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkHelper;

use App\Models\User;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\BillingAccountReservation;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\Billing\BillingAccountAllocator;
use App\Platform\Tokens\Services\PairingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Task 1's allocator, seen through the wire the extension will use.
 *
 * The behaviour is already proved at the service level; what this file exists
 * to hold is the BOUNDARY. A browser can see one Starlink account, never the
 * seventy-five sharing its mailbox, so it was never in a position to choose
 * one — the old extension approximated the choice with a hand-maintained
 * deny-list that production proved wrong in both directions (`bg.6` blocked at
 * 74, `bg.28.03` absent at 85).
 *
 * So the single most important assertion here is the one that looks least like
 * a feature: **a client cannot name a mailbox.** Everything else is the
 * allocator answering honestly across HTTP.
 */
final class BillingAllocationApiTest extends TestCase
{
    use RefreshDatabase;

    private const RESERVE = '/api/starlink/billing-account/reservations';

    private static int $sequence = 0;

    private User $operator;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * The limiter is keyed by user id, and the cache outlives the database.
         *
         * `RefreshDatabase` restarts ids at 1 every test, so a test that
         * exhausts `starlink-ops:1` leaves the NEXT test's fresh user holding
         * the same exhausted key — which shows up as an unrelated 429 in a
         * different file entirely. That is exactly what a full-suite run
         * produced before this line existed.
         */
        RateLimiter::clear('starlink-ops:1');
        Cache::flush();

        $this->operator = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $this->operator->forceFill(['role' => User::ROLE_EMPLOYEE])->saveQuietly();
        $this->token = $this->operator->createToken('t', [
            PairingService::TOKEN_ABILITY,
            PairingService::OPERATIONS_ABILITY,
        ], now()->addDay())->plainTextToken;
    }

    // ---- the boundary --------------------------------------------------------

    public function test_the_client_cannot_choose_the_mailbox(): void
    {
        /*
         * Refused, not ignored. An ignored parameter reads to the next
         * maintainer like an accepted one, and this is the exact authority that
         * moving allocation server-side was meant to remove.
         */
        $this->account('1036');
        $this->fill('bg.2', 10);

        $this->withToken($this->token)->postJson(self::RESERVE, [
            'dish_serial_number' => $this->serialFor('1036'),
            'billing_day' => 2,
            'billing_account' => 'bg.28.04',
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'server_selects_billing_account');

        $this->assertSame(0, BillingAccountReservation::query()->count());
    }

    public function test_the_response_carries_no_other_familys_occupancy(): void
    {
        $this->account('1036');
        $this->fill('bg.2', 40);
        $this->fill('bg.9', 71);

        $payload = $this->reserve('1036', 2)->json();

        /*
         * Asserted on the SHAPE, not by scanning the body for numbers.
         *
         * The first version of this looked for the strings "40" and "71" and
         * was passing by luck: `expires_at` is an ISO timestamp, so a run at
         * 17:14 contains "71" and the assertion fails for a reason that has
         * nothing to do with leaking a count. An exact key list says the real
         * thing — the caller's own reservation and nothing else.
         */
        $this->assertSame(
            ['outcome', 'reservation_id', 'billing_account', 'billing_email', 'expires_at', 'capacity'],
            array_keys($payload),
        );
        // `bg.2` holds 40, which is under the ceiling, so it is the answer.
        // `bg.9` belongs to a different billing day and is none of this
        // caller's business either way.
        $this->assertSame('bg.2', $payload['billing_account']);
        $this->assertStringNotContainsString('bg.9', (string) json_encode($payload));
    }

    public function test_an_internal_id_never_leaves_the_server(): void
    {
        $this->account('1036');

        $response = $this->reserve('1036', 2)->assertStatus(201);
        $reservation = BillingAccountReservation::query()->firstOrFail();

        $this->assertSame($reservation->public_id, $response->json('reservation_id'));
        $this->assertNotSame((string) $reservation->id, (string) $response->json('reservation_id'));
    }

    // ---- the identifier the browser actually has -----------------------------

    /**
     * The provider's ACC no longer resolves anything. The DEVICE does.
     *
     * This test asserted the opposite — that `ACC-8424247-23264-13` found its
     * account through `acc_number` — and that rule has been withdrawn.
     *
     * A Starlink device can be **transferred**, and the provider's
     * `accountReferenceId` changes when it is while the dish, kit and terminal
     * do not. Identifying by ACC therefore loses the account at the one moment
     * the record matters most, and reports it as `account_not_matched`, which
     * reads like a permissions problem and never was one.
     *
     * The replacement rule is the physical device, ranked: dish serial, then
     * KIT, then UT. ACC may still be sent, and is ignored for identity.
     */
    public function test_the_provider_acc_no_longer_resolves_and_the_device_does(): void
    {
        $account = $this->account('1036');
        $account->forceFill([
            'acc_number' => 'ACC-8424247-23264-13',
            'kit_number' => 'KIT406770602WWC',
        ])->saveQuietly();

        // ACC in every identity slot: refused.
        $this->withToken($this->token)->postJson(self::RESERVE, [
            'dish_serial_number' => 'ACC-8424247-23264-13',
            'account_reference_id' => 'ACC-8424247-23264-13',
            'billing_day' => 3,
        ])->assertStatus(404)->assertJsonPath('code', 'account_not_matched');

        $this->assertSame(0, BillingAccountReservation::query()->count());

        // The KIT — a real device identifier — resolves the same account.
        $this->withToken($this->token)->postJson(self::RESERVE, [
            'kit_number' => 'KIT406770602WWC',
            'account_reference_id' => 'ACC-8424247-23264-13',
            'billing_day' => 3,
        ])
            ->assertStatus(201)
            ->assertJsonPath('outcome', 'reserved')
            ->assertJsonPath('billing_account', 'bg.3');

        $this->assertSame(
            $account->id,
            BillingAccountReservation::query()->firstOrFail()->starlink_account_id,
            'the reservation was filed against the wrong account',
        );
    }

    /**
     * The transfer regression, at the API boundary.
     *
     * LEVANT holds `ACC-OLD`; the provider now reports `ACC-NEW` for the same
     * dish. Under the previous contract this answered `account_not_matched`
     * and an operator was told a device in front of them belonged to nobody.
     */
    public function test_a_transferred_device_can_still_reserve(): void
    {
        $account = $this->account('1036');
        $account->forceFill([
            'serial_number' => '4PBA068083778CT',
            'acc_number' => 'ACC-OLD-1111111-11111-11',
        ])->saveQuietly();

        $this->withToken($this->token)->postJson(self::RESERVE, [
            'dish_serial_number' => '4PBA068083778CT',
            'account_reference_id' => 'ACC-NEW-2222222-22222-22',
            'billing_day' => 3,
        ])->assertStatus(201)->assertJsonPath('billing_account', 'bg.3');

        $this->assertSame(
            $account->id,
            BillingAccountReservation::query()->firstOrFail()->starlink_account_id,
        );

        // Reserving does not rewrite provider metadata: ACC is owned by the
        // synchronisation workflow, not by a billing call. See the report.
        $this->assertSame('ACC-OLD-1111111-11111-11', $account->fresh()->acc_number);
    }

    /**
     * Identifying a device does NOT mean Billing is allowed — and today
     * nothing stops it.
     *
     * Recorded because the two questions are genuinely separate and it would be
     * easy to read this suite as saying otherwise. Billing today has **no
     * service-status rule at all**: `BillingAccountAllocator`,
     * `OperationsAuthorizer` and `BillingReservationController` contain no
     * reference to `service_status`, so every account the caller can reach and
     * identify may take a mailbox, in any state the vocabulary allows.
     *
     * That is asserted here rather than assumed, one status at a time, for two
     * reasons. It is the honest answer to "can غير مفعل بعد be billed?" — yes,
     * and identifying such an account by its device is a new capability, since
     * ACC matching could not find one whose provider reference had never been
     * synchronised. And if a rule is ever wanted, this test is what turns
     * adding it into a deliberate change: the new refusal would land here
     * first, with its own machine code, instead of being folded into
     * `account_not_matched` — which would tell an operator a device we DID
     * identify does not exist.
     */
    public function test_every_service_status_can_currently_be_billed(): void
    {
        // `cases()`, not a hand-written list. This test's claim is EVERY
        // status, and the list version quietly stopped meaning that the moment
        // `محجوز للنقل` was added to the vocabulary: it kept passing while no
        // longer covering the new value. Iterating is what makes a future case
        // arrive here on its own.
        $statuses = ServiceStatus::cases();

        $number = 900;
        foreach ($statuses as $status) {
            $number++;
            $account = $this->account((string) $number);
            $account->forceFill(['service_status' => $status->value])->saveQuietly();

            $this->withToken($this->token)->postJson(self::RESERVE, [
                'dish_serial_number' => $account->fresh()->serial_number,
                'billing_day' => 4,
            ])->assertStatus(201, "status {$status->value} was refused; a rule was added without updating this test");
        }

        $this->assertSame(count($statuses), BillingAccountReservation::query()->count());
    }

    /**
     * Two identifiers off one terminal naming different accounts is refused.
     *
     * Not resolved by rank. This endpoint writes a billing mailbox, and a
     * disputed account is the one thing it must not act on.
     */
    public function test_contradictory_device_identifiers_are_refused(): void
    {
        $serialAccount = $this->account('1036');
        $serialAccount->forceFill(['serial_number' => '4PBA068083778CT'])->saveQuietly();

        $kitAccount = $this->account('2048');
        $kitAccount->forceFill(['kit_number' => 'KIT406770602WWC'])->saveQuietly();

        $this->withToken($this->token)->postJson(self::RESERVE, [
            'dish_serial_number' => '4PBA068083778CT',
            'kit_number' => 'KIT406770602WWC',
            'billing_day' => 3,
        ])->assertStatus(409)->assertJsonPath('code', 'identity_conflict');

        $this->assertSame(0, BillingAccountReservation::query()->count());
    }

    public function test_the_operational_account_number_still_resolves(): void
    {
        // The control. Widening WHICH COLUMN identifies an account must not
        // break the identifier the rest of the platform uses.
        $this->account('1036');

        $this->reserve('1036', 3)->assertStatus(201)->assertJsonPath('billing_account', 'bg.3');
    }

    public function test_an_unknown_provider_identifier_is_not_matched(): void
    {
        $this->account('1036');

        $this->reserve('ACC-0000000-00000-00', 3)
            ->assertStatus(404)
            ->assertJsonPath('code', 'account_not_matched');
    }

    public function test_the_provider_acc_identifies_nothing_even_without_a_scope_limit(): void
    {
        /*
         * This used to say the resolver was handed an already-scoped query, so
         * an ACC could not reach a row the caller could not see. Under the
         * Extension rule the operations resolver is estate-wide (an operator
         * reaches every account), so the property that remains is the stronger
         * one: ACC is never an identity at all, whoever is asking and whatever
         * their website scope. The account is outside that scope here and the
         * answer is still `account_not_matched`.
         */
        $account = $this->account('4242');
        $account->forceFill(['acc_number' => 'ACC-9999999-99999-99'])->saveQuietly();

        DB::table('platform_role_permissions as rp')
            ->join('platform_permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('rp.role', User::ROLE_EMPLOYEE)
            ->where('p.key', 'starlink-accounts.view.all')
            ->delete();

        $this->reserve('ACC-9999999-99999-99', 3)
            ->assertStatus(404)
            ->assertJsonPath('code', 'account_not_matched');

        $this->assertSame(0, BillingAccountReservation::query()->count());
    }

    /**
     * A hyphenated identifier still passes validation — and the identifier that
     * needs it is now the terminal id, not ACC.
     *
     * This used to send `ACC-8424247-23264-13`, because the shape gate had once
     * refused hyphens and rejected the provider's account reference before the
     * resolver saw it. ACC is no longer an identity at all, so the case that
     * matters is `userTerminalId` — `2130880c-80616403-d992e656` — which is
     * hyphenated by the provider's own format and must reach the resolver
     * intact.
     */
    public function test_a_hyphenated_terminal_id_passes_validation_and_resolves(): void
    {
        $account = $this->account('1036');
        $account->forceFill(['ut_number' => '2130880c-80616403-d992e656'])->saveQuietly();

        $this->withToken($this->token)->postJson(self::RESERVE, [
            'user_terminal_id' => '2130880c-80616403-d992e656',
            'billing_day' => 3,
        ])->assertStatus(201);
    }

    /**
     * An ACC is accepted as metadata and never resolves anything.
     *
     * The replacement for the old "hyphens reach the resolver" case. Sending
     * only `account_reference_id` carries no identity evidence, so the request
     * is refused by validation — a device must be named by the device.
     */
    public function test_an_account_reference_alone_is_not_identity(): void
    {
        $account = $this->account('1036');
        $account->forceFill(['acc_number' => 'ACC-8424247-23264-13'])->saveQuietly();

        $this->withToken($this->token)->postJson(self::RESERVE, [
            'account_reference_id' => 'ACC-8424247-23264-13',
            'billing_day' => 3,
        ])->assertStatus(422)->assertJsonPath('code', 'validation_error');

        $this->assertSame(0, BillingAccountReservation::query()->count());
    }

    /**
     * An extension from before the identity change fails safely.
     *
     * The rollout is coordinated, so this is not a compatibility layer — it is
     * the assertion that the uncoordinated case is harmless. A 0.5.3 client
     * sends `account_number` holding the provider's ACC and no device
     * identifiers; the server does not resolve it, does not silently pick an
     * account, and reserves nothing. A refusal, never a wrong write.
     */
    public function test_a_pre_device_client_payload_is_refused_without_writing(): void
    {
        $account = $this->account('1036');
        $account->forceFill(['acc_number' => 'ACC-8424247-23264-13'])->saveQuietly();

        $this->withToken($this->token)->postJson(self::RESERVE, [
            'account_number' => 'ACC-8424247-23264-13',
            'billing_day' => 3,
        ])->assertStatus(422)->assertJsonPath('code', 'validation_error');

        $this->assertSame(0, BillingAccountReservation::query()->count());
        $this->assertNull($account->fresh()->billing_account);
    }

    public function test_whitespace_and_oversize_identifiers_are_still_refused(): void
    {
        // Whitespace-only is no evidence at all, not a value to look up.
        $this->withToken($this->token)->postJson(self::RESERVE, [
            'dish_serial_number' => '   ',
            'billing_day' => 3,
        ])->assertStatus(422)->assertJsonPath('code', 'validation_error');

        $this->withToken($this->token)->postJson(self::RESERVE, [
            'dish_serial_number' => str_repeat('A', 65),
            'billing_day' => 3,
        ])->assertStatus(422)->assertJsonPath('code', 'validation_error');
    }

    // ---- capacity ------------------------------------------------------------

    public function test_a_mailbox_with_room_is_used(): void
    {
        $this->account('1036');
        $this->fill('bg.2', 74);

        $this->reserve('1036', 2)
            ->assertStatus(201)
            ->assertJsonPath('outcome', 'reserved')
            ->assertJsonPath('billing_account', 'bg.2')
            ->assertJsonPath('billing_email', 'bg-2@shamstar.site')
            ->assertJsonPath('capacity', 75);
    }

    public function test_a_full_mailbox_hands_over(): void
    {
        $this->account('1036');
        $this->fill('bg.2', 75);

        $this->reserve('1036', 2)->assertJsonPath('billing_account', 'bg.2.01');
    }

    public function test_a_mailbox_past_the_ceiling_hands_over_too(): void
    {
        $this->account('1036');
        $this->fill('bg.2', 80);

        $this->reserve('1036', 2)->assertJsonPath('billing_account', 'bg.2.01');
    }

    public function test_the_reconciled_day_28_scenario(): void
    {
        /*
         * The production census, over the wire. `bg.28.03` holds 85 and was
         * absent from the extension's deny-list entirely, so the old client
         * would have added an eighty-sixth account to it. The server skips it
         * for the only reason that matters — it is at or past the ceiling.
         */
        $this->account('1036');
        $this->fill('bg.28', 75);
        $this->fill('bg.28.01', 75);
        $this->fill('bg.28.02', 75);
        $this->fill('bg.28.03', 85);

        $this->reserve('1036', 28)->assertJsonPath('billing_account', 'bg.28.04');
    }

    public function test_the_bg6_case_is_available(): void
    {
        /*
         * The other half of the same finding: `bg.6` IS on the legacy
         * deny-list and holds 74, so the old client refused a mailbox with
         * room. Occupancy is the only axis, and 74 is available.
         */
        $this->account('1036');
        $this->fill('bg.6', 74);

        $this->reserve('1036', 6)->assertJsonPath('billing_account', 'bg.6');
    }

    public function test_a_billing_day_past_28_is_administered_as_28(): void
    {
        $this->account('1036');

        $this->reserve('1036', 31)->assertJsonPath('billing_account', 'bg.28');
    }

    public function test_an_impossible_billing_day_is_refused_by_validation(): void
    {
        $this->account('1036');

        $this->reserve('1036', 0)->assertStatus(422)->assertJsonPath('code', 'validation_error');
        $this->reserve('1036', 44)->assertStatus(422);
    }

    // ---- outcomes ------------------------------------------------------------

    public function test_an_already_assigned_account_on_the_live_day_returns_its_canonical_mailbox(): void
    {
        $account = $this->account('1036');
        $account->forceFill(['billing_account' => 'bg.18.02'])->saveQuietly();

        // Reuse is valid within the provider's billing day. A stored mailbox
        // from another family must no longer win over that live day.
        $this->reserve('1036', 18)
            ->assertStatus(200)
            ->assertJsonPath('outcome', 'already_assigned')
            ->assertJsonPath('reservation_id', null)
            ->assertJsonPath('billing_account', 'bg.18.02')
            ->assertJsonPath('billing_email', 'bg-18-02@shamstar.site');

        $this->assertSame(0, BillingAccountReservation::query()->count());
    }

    public function test_a_stale_sixteenth_mailbox_is_replaced_from_the_live_seventeenth_family_on_commit(): void
    {
        $account = $this->account('1036', 'bg.16.01');
        $this->fill('bg.17', BillingAccountAllocator::CAPACITY);

        $response = $this->reserve('1036', 17)
            ->assertStatus(201)
            ->assertJsonPath('outcome', 'reserved')
            ->assertJsonPath('billing_account', 'bg.17.01')
            ->assertJsonPath('billing_email', 'bg-17-01@shamstar.site')
            ->assertJsonMissingPath('previous_billing_account');
        $this->assertSame('bg.16.01', $account->fresh()->billing_account);

        $id = $response->json('reservation_id');
        $this->withToken($this->token)->postJson(self::RESERVE."/{$id}/commit")
            ->assertOk()
            ->assertJsonPath('billing_account', 'bg.17.01');
        $this->assertSame('bg.17.01', $account->fresh()->billing_account);
    }

    public function test_a_live_day_change_cannot_reuse_a_previous_active_reservation(): void
    {
        $this->account('1036');
        $this->reserve('1036', 16)->assertStatus(201);

        $this->reserve('1036', 17)
            ->assertStatus(409)
            ->assertJsonPath('code', 'billing_account_conflict');
        $this->assertSame(1, BillingAccountReservation::query()->count());
        $this->assertSame(16, BillingAccountReservation::query()->firstOrFail()->billing_day);
    }

    public function test_a_same_family_edit_during_an_active_replacement_returns_conflict_not_a_new_contact(): void
    {
        $account = $this->account('1036', 'bg.16.01');
        $first = $this->reserve('1036', 17)->assertStatus(201);
        $account->forceFill(['billing_account' => 'bg.17.02'])->saveQuietly();

        $this->reserve('1036', 17)
            ->assertStatus(409)
            ->assertJsonPath('code', 'billing_account_conflict')
            ->assertJsonMissingPath('billing_email');

        $held = BillingAccountReservation::query()->firstOrFail();
        $this->assertSame($first->json('reservation_id'), $held->public_id);
        $this->assertSame(BillingAccountReservation::STATUS_ACTIVE, $held->status);
        $this->assertSame(1, BillingAccountReservation::query()->count());
        $this->assertSame('bg.17.02', $account->fresh()->billing_account);
    }

    public function test_reserving_twice_returns_the_same_reservation(): void
    {
        // Execute All pressed twice must not consume two slots.
        $this->account('1036');

        $first = $this->reserve('1036', 2);
        $second = $this->reserve('1036', 2);

        $this->assertSame($first->json('reservation_id'), $second->json('reservation_id'));
        $this->assertSame(1, BillingAccountReservation::query()->count());
    }

    // ---- commit and release --------------------------------------------------

    public function test_commit_writes_exactly_the_reserved_mailbox(): void
    {
        $account = $this->account('1036');
        $this->fill('bg.2', 75);
        $id = $this->reserve('1036', 2)->json('reservation_id');

        $this->withToken($this->token)
            ->postJson(self::RESERVE."/{$id}/commit")
            ->assertOk()
            ->assertJsonPath('billing_account', 'bg.2.01');

        $this->assertSame('bg.2.01', $account->fresh()->billing_account);
    }

    public function test_release_frees_the_slot_and_is_idempotent(): void
    {
        $this->account('1036');
        $id = $this->reserve('1036', 2)->json('reservation_id');

        $this->withToken($this->token)->deleteJson(self::RESERVE."/{$id}")->assertOk();
        $this->withToken($this->token)->deleteJson(self::RESERVE."/{$id}")->assertOk();

        $this->assertSame(
            BillingAccountReservation::STATUS_RELEASED,
            BillingAccountReservation::query()->firstOrFail()->status,
        );
    }

    public function test_an_expired_reservation_cannot_commit(): void
    {
        // Task 1's guarantee, unweakened by having an HTTP surface in front
        // of it.
        $this->account('1036');
        $id = $this->reserve('1036', 2)->json('reservation_id');
        BillingAccountReservation::query()->firstOrFail()
            ->forceFill(['expires_at' => now()->subMinute()])->saveQuietly();

        $this->withToken($this->token)->postJson(self::RESERVE."/{$id}/commit")
            ->assertStatus(409)
            ->assertJsonPath('code', 'reservation_expired');
    }

    public function test_another_users_reservation_is_not_found(): void
    {
        /*
         * A reservation handle must not become an oracle either: somebody
         * else's public id answers exactly like an id that never existed.
         *
         * This used to rest on the scope resolver refusing the account behind
         * it, which only ever stopped a colleague whose website scope excluded
         * that account. Under the Extension rule every operator reaches every
         * account, so the handle is now the caller's own by rule — and the
         * account below is deliberately out of this operator's website scope
         * AND reachable by them, so only ownership can refuse it.
         */
        $stranger = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $stranger->forceFill(['role' => User::ROLE_EMPLOYEE])->saveQuietly();
        $account = $this->account('1036');

        $reservation = BillingAccountReservation::query()->create([
            'public_id' => (string) Str::ulid(),
            'billing_account' => 'bg.2',
            'billing_day' => 2,
            'starlink_account_id' => $account->id,
            'user_id' => $stranger->id,
            'status' => BillingAccountReservation::STATUS_ACTIVE,
            'active_slot' => 1,
            'expires_at' => now()->addMinutes(10),
        ]);

        // Narrow this operator's WEBSITE scope; the Extension still reaches
        // the account, so the refusal below can only be ownership.
        DB::table('platform_role_permissions as rp')
            ->join('platform_permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('rp.role', User::ROLE_EMPLOYEE)
            ->where('p.key', 'starlink-accounts.view.all')
            ->delete();

        $this->withToken($this->token)
            ->postJson(self::RESERVE."/{$reservation->public_id}/commit")
            ->assertStatus(404)
            ->assertJsonPath('code', 'reservation_not_found');
    }

    public function test_an_unknown_reservation_is_not_found(): void
    {
        $this->withToken($this->token)
            ->deleteJson(self::RESERVE.'/01ABCDEFGHJKMNPQRSTVWXYZ00')
            ->assertStatus(404)
            ->assertJsonPath('code', 'reservation_not_found');
    }

    // ---- helpers -------------------------------------------------------------

    /** @param string $identifier the operational number OR a provider identifier */
    private function reserve(string $identifier, int $day): TestResponse
    {
        return $this->withToken($this->token)
            ->postJson(self::RESERVE, [
                'dish_serial_number' => $this->serialFor($identifier),
                'billing_day' => $day,
            ]);
    }

    private function account(string $number, ?string $billing = null): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        // Identity is the DEVICE now, so every fixture account carries one.
        $account->forceFill(['serial_number' => self::serial($account->id)])->saveQuietly();
        $account->forceFill(['billing_account' => $billing])->saveQuietly();

        return $account->fresh();
    }

    private function fill(string $mailbox, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->account((string) (600000 + (++self::$sequence)), $mailbox);
        }
    }

    public function test_the_ceiling_reported_matches_the_business_invariant(): void
    {
        $this->account('1036');

        $this->reserve('1036', 2)->assertJsonPath('capacity', BillingAccountAllocator::CAPACITY);
    }

    /**
     * A device serial for a fixture account, derived from its id so it is
     * unique without a counter.
     *
     * Identity moved from the provider's ACC to the physical device: an ACC
     * changes when a device is transferred, the dish does not. These suites
     * still speak in operational account numbers because that is what they are
     * about; `serialFor()` is the translation to what the API now takes.
     */
    private static function serial(int|string $id): string
    {
        return '4PBA'.str_pad((string) $id, 8, '0', STR_PAD_LEFT);
    }

    /** The serial of the account with this operational number. */
    private function serialFor(string $number): string
    {
        $account = StarlinkAccount::query()->where('account_number', $number)->first();

        // A number no fixture created resolves to nothing, which is what a test
        // asking about an unknown account wants.
        return $account?->serial_number ?? '4PBA99999999';
    }
}
