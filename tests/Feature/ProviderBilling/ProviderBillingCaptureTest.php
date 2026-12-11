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
 * The supplier's one capability, seen through the wire the extension uses.
 *
 * The extension is evidence, never authority. The assertions that matter here
 * are the ones that look least like features: a claimed billing mailbox only
 * ever SELECTS among mailboxes the server already assigned, an unmatched ACC
 * never becomes an oracle, and a retried request is never a second cost.
 */
final class ProviderBillingCaptureTest extends TestCase
{
    use RefreshDatabase;

    private const CAPTURE = '/api/starlink/provider-billing/entries';

    private const CONTEXT = '/api/starlink/provider-billing/context';

    /** The mailbox the supplier is assigned, in canonical dot form. */
    private const MAILBOX = 'bg.6';

    /** A provider ACC in the estate's real shape. Never a customer's. */
    private const ACC = 'ACC-DF-10000001-20002-31';

    /**
     * The instant every test here runs at, frozen before anything is created.
     *
     * The fixtures are September 2026 — `due_date` 2026-09-06, a month of
     * `2026-09` — and a capture is filed on the Europe/Istanbul day of the
     * moment it is made (`ProviderBillingBusinessTime`). On the real clock
     * these tests passed only while the suite happened to run in September
     * 2026, and the one comparing against `now()` also failed between 21:00
     * and 24:00 UTC on a month's last day, when Istanbul is already in the
     * next month. 12:00 UTC is 15:00 in Istanbul: one day on both calendars.
     * The midnight boundary itself is pinned in
     * `ProviderBillingBusinessTimezoneTest`.
     */
    private const NOW = '2026-09-09 12:00:00';

    private User $supplier;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(self::NOW);

        RateLimiter::clear('starlink-ops:1');
        Cache::flush();

        $this->supplier = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $this->grant(PlatformPermissionService::PROVIDER_BILLING_CAPTURE);
        $this->assign(self::MAILBOX);

        $this->token = $this->supplier->createToken('supplier', [
            PairingService::TOKEN_ABILITY,
            PairingService::PROVIDER_BILLING_ABILITY,
        ], now()->addDay())->plainTextToken;
    }

    // ---- the happy path ----------------------------------------------------

    public function test_an_authorized_supplier_captures_a_matched_account(): void
    {
        $account = $this->account(self::ACC, self::MAILBOX);

        $response = $this->capture();

        $response->assertStatus(201)
            ->assertJsonPath('outcome', 'recorded')
            ->assertJsonPath('match_state', 'matched');

        $entry = ProviderBillingEntry::query()->sole();
        $this->assertSame($account->id, $entry->starlink_account_id);
        $this->assertSame(self::ACC, $entry->acc_snapshot);
        $this->assertSame(self::MAILBOX, $entry->billing_account);
        $this->assertSame('115.00', $entry->amount_usd);
        $this->assertSame('2026-09', $entry->billing_month);
    }

    // ---- who may capture ---------------------------------------------------

    public function test_a_disabled_capturer_is_refused(): void
    {
        $this->supplier->forceFill(['disabled_at' => now()])->saveQuietly();

        // Refused at the token gate since RequireTokenAbility checks the
        // owner (401 account_disabled); the service's own disabled check stays
        // behind it as defence in depth.
        $this->capture()->assertStatus(401)->assertJsonPath('code', 'account_disabled');
        $this->assertSame(0, ProviderBillingEntry::query()->count());
    }

    public function test_an_unrelated_employee_without_the_permission_is_refused(): void
    {
        $other = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $token = $other->createToken('x', [
            PairingService::TOKEN_ABILITY,
            PairingService::PROVIDER_BILLING_ABILITY,
        ], now()->addDay())->plainTextToken;

        $this->capture(token: $token)->assertStatus(403);
        $this->assertSame(0, ProviderBillingEntry::query()->count());
    }

    public function test_a_token_without_the_provider_billing_ability_is_refused(): void
    {
        $token = $this->supplier
            ->createToken('code-only', [PairingService::TOKEN_ABILITY], now()->addDay())
            ->plainTextToken;

        $this->capture(token: $token)->assertStatus(403);
        $this->assertSame(0, ProviderBillingEntry::query()->count());
    }

    // ---- the billing mailbox is assigned, never claimed ---------------------

    public function test_refuses_a_billing_account_the_capturer_is_not_assigned(): void
    {
        $this->capture(['provider_billing_email' => 'bg-9@example.test'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'billing_account_not_assigned');

        $this->assertSame(0, ProviderBillingEntry::query()->count());
    }

    public function test_a_capturer_with_no_assignment_at_all_captures_nothing(): void
    {
        ProviderBillingCapturer::query()->delete();

        $this->capture()->assertStatus(403)
            ->assertJsonPath('code', 'billing_account_not_assigned');
    }

    public function test_an_inactive_assignment_is_not_an_assignment(): void
    {
        ProviderBillingCapturer::query()->update(['is_active' => false]);

        $this->capture()->assertStatus(403)
            ->assertJsonPath('code', 'billing_account_not_assigned');
    }

    // ---- matching ----------------------------------------------------------

    public function test_an_unmatched_acc_is_recorded_without_disclosing_anything(): void
    {
        $response = $this->capture()->assertStatus(201)
            ->assertJsonPath('outcome', 'recorded')
            ->assertJsonPath('match_state', 'unmatched');

        $entry = ProviderBillingEntry::query()->sole();
        $this->assertNull($entry->starlink_account_id);
        $this->assertSame(self::ACC, $entry->acc_snapshot);

        $body = $response->json();
        foreach (['account', 'account_id', 'account_number', 'classification', 'entity', 'notes'] as $leak) {
            $this->assertArrayNotHasKey($leak, $body, "response leaked {$leak}");
        }
    }

    public function test_matched_and_unmatched_responses_have_the_same_shape(): void
    {
        $unmatched = $this->capture()->json();

        ProviderBillingEntry::query()->delete();
        $this->account(self::ACC, self::MAILBOX);
        $matched = $this->capture(['submission_uuid' => (string) Str::uuid()])->json();

        $this->assertSame(array_keys($unmatched), array_keys($matched));
    }

    public function test_matching_is_exact_and_never_a_prefix_or_first_row(): void
    {
        $this->account(self::ACC.'9', self::MAILBOX);
        $this->account('ACC-DF-99999999-99999-99', self::MAILBOX);

        $this->capture()->assertStatus(201)->assertJsonPath('match_state', 'unmatched');
        $this->assertNull(ProviderBillingEntry::query()->sole()->starlink_account_id);
    }

    // ---- billing-account mismatch ------------------------------------------

    public function test_an_account_on_a_different_mailbox_becomes_review_not_a_rewrite(): void
    {
        $account = $this->account(self::ACC, 'bg.28.03');

        $this->capture()->assertStatus(201)
            ->assertJsonPath('match_state', 'billing_account_mismatch');

        $entry = ProviderBillingEntry::query()->sole();
        $this->assertSame($account->id, $entry->starlink_account_id);
        $this->assertSame(self::MAILBOX, $entry->billing_account, 'the assigned mailbox is what was captured');
        $this->assertSame('bg.28.03', $entry->account_billing_account_snapshot);

        $this->assertSame('bg.28.03', $account->fresh()->billing_account,
            'this feature records provider truth; it never allocates');
    }

    // ---- the money contract ------------------------------------------------

    /** @return list<array{0:mixed}> */
    public static function badAmounts(): array
    {
        return [
            // No padded variants here: the platform's global TrimStrings
            // middleware normalises them before a rule ever sees them, so a
            // refusal asserted at this layer would be asserting the framework.
            // `UsdAmountTest` covers the value object's own answer to them.
            ['0'], ['-1'], [''], ['abc'], ['1e5'], ['0x1A'], [null],
            // Nine digits is past the ceiling, which exists to stop a slipped
            // keyboard rather than to bound the business.
            ['999999999'],
            /*
             * The decimal spellings — the boundary this file used to assert the
             * other way round.
             *
             * It accepted `52.75` and `0.01` while an amount was "money with two
             * places". The owner's rule is that packages are priced in whole
             * dollars (115, 120, 97), so the decimal point never carries
             * information, and one number with two spellings is a contract every
             * consumer has to guess at. `115.00` is refused alongside `115.5`:
             * the WRITE contract is integer syntax, while reads still return the
             * stored `115.00`.
             */
            ['115.5'], ['115.00'], ['0.01'], ['12.345'], ['-0.01'],
        ];
    }

    #[DataProvider('badAmounts')]
    public function test_rejects_an_amount_that_is_not_exact_positive_money(mixed $amount): void
    {
        $this->capture(['amount_usd' => $amount])->assertStatus(422);
        $this->assertSame(0, ProviderBillingEntry::query()->count());
    }

    /**
     * Integer in, two decimal places stored.
     *
     * The write contract and the read contract differ on purpose: narrowing the
     * column to whole dollars would be a migration whose only effect is to make
     * a future half-dollar unrepresentable — a product decision, not a schema
     * one. `UsdAmount` is where it is enforced instead.
     */
    public function test_a_whole_dollar_amount_is_stored_with_the_columns_scale(): void
    {
        $this->capture(['amount_usd' => '1'])->assertStatus(201);
        $this->assertSame('1.00', ProviderBillingEntry::query()->sole()->amount_usd);
    }

    public function test_an_integer_json_number_is_the_same_amount_as_its_string(): void
    {
        $this->capture(['amount_usd' => 115])->assertStatus(201);
        $this->assertSame('115.00', ProviderBillingEntry::query()->sole()->amount_usd);
    }

    public function test_the_provider_amount_never_becomes_the_levent_amount(): void
    {
        $this->capture([
            'amount_usd' => '115',
            'provider_amount' => '3100.50',
            'provider_currency' => 'PHP',
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->sole();
        // The provider's figure keeps its cents; ours is whole dollars. They are
        // different facts in different currencies and are never reconciled.
        $this->assertSame('115.00', $entry->amount_usd);
        $this->assertSame('3100.50', $entry->provider_amount);
        $this->assertSame('PHP', $entry->provider_currency);
    }

    // ---- the billing month rule --------------------------------------------

    /**
     * The month is the month it was PAID, not the month the invoice is due.
     *
     * This asserted `Y-m` of `due_date`. Starlink bills ahead, so a payment
     * recorded in September against an invoice due in October was filed under
     * October and the supplier could not find it in the month they had just
     * worked. The month is still derived server-side and still never accepted
     * from a client — only its source moved to the capture instant.
     */
    public function test_billing_month_is_the_month_the_payment_was_recorded(): void
    {
        $this->capture(['due_date' => '2026-08-06'])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->sole();

        // The capture instant's month and day — not August, the invoice's.
        $this->assertSame('2026-09', $entry->billing_month);
        // The invoice keeps its own meaning and its own column.
        $this->assertSame('2026-08-06', $entry->due_date->toDateString());
        // And the day, which a correction inherits so it cannot drift.
        $this->assertSame('2026-09-09', $entry->paid_on->toDateString());
    }

    /**
     * Refused, not ignored.
     *
     * This test first asserted that a client-sent `billing_month` was silently
     * overridden by the derived one. That is the weaker rule: an ignored
     * parameter reads to the next maintainer like an accepted one, and the
     * attempt leaves no trace. Refusing puts it in a log and in this file.
     */
    public function test_a_client_supplied_billing_month_is_refused(): void
    {
        $this->capture(['due_date' => '2026-09-06', 'billing_month' => '2020-01'])
            ->assertStatus(422)
            ->assertJsonPath('errors.billing_month.0', __('platform.validation_error'));

        $this->assertSame(0, ProviderBillingEntry::query()->count());
    }

    public function test_a_due_date_outside_the_sane_window_is_refused(): void
    {
        foreach (['2019-01-06', '2031-01-06'] as $far) {
            $this->capture(['due_date' => $far, 'submission_uuid' => (string) Str::uuid()])
                ->assertStatus(422);
        }

        $this->assertSame(0, ProviderBillingEntry::query()->count());
    }

    // ---- idempotency and duplicates ----------------------------------------

    public function test_a_retry_with_the_same_submission_uuid_returns_the_original_entry(): void
    {
        $uuid = (string) Str::uuid();

        $first = $this->capture(['submission_uuid' => $uuid])->assertStatus(201);
        $again = $this->capture(['submission_uuid' => $uuid, 'amount_usd' => '999'])
            ->assertStatus(200);

        $this->assertSame(1, ProviderBillingEntry::query()->count());
        $this->assertSame($first->json('entry_id'), $again->json('entry_id'));
        $this->assertSame('115.00', ProviderBillingEntry::query()->sole()->amount_usd,
            'a replayed request must not change the committed amount');
    }

    public function test_a_second_entry_for_the_same_period_needs_explicit_acknowledgement(): void
    {
        $this->capture()->assertStatus(201);

        $this->capture(['submission_uuid' => (string) Str::uuid()])
            ->assertStatus(409)
            ->assertJsonPath('code', 'provider_billing_duplicate_exists');

        $this->assertSame(1, ProviderBillingEntry::query()->count());
    }

    public function test_a_deliberate_second_entry_is_possible(): void
    {
        $this->capture()->assertStatus(201);

        $this->capture([
            'submission_uuid' => (string) Str::uuid(),
            'acknowledge_duplicate' => true,
            'amount_usd' => '10',
        ])->assertStatus(201);

        $this->assertSame(2, ProviderBillingEntry::query()->count());
    }

    public function test_the_context_endpoint_shows_what_already_exists(): void
    {
        $this->capture()->assertStatus(201);

        $this->withToken($this->token)
            ->postJson(self::CONTEXT, ['acc' => self::ACC, 'due_date' => '2026-09-06'])
            ->assertStatus(200)
            ->assertJsonPath('already_recorded', true)
            ->assertJsonPath('billing_month', '2026-09')
            ->assertJsonPath('existing.0.amount_usd', '115.00');
    }

    // ---- the optional supplier note ----------------------------------------

    public function test_the_note_is_optional_and_absent_by_default(): void
    {
        $this->capture()->assertStatus(201);

        $this->assertNull(ProviderBillingEntry::query()->sole()->supplier_note);
    }

    public function test_a_note_is_stored_with_the_capture(): void
    {
        $this->capture(['supplier_note' => 'باقة نادرة — سعر خاص'])->assertStatus(201);

        $this->assertSame('باقة نادرة — سعر خاص', ProviderBillingEntry::query()->sole()->supplier_note);
    }

    /**
     * A whitespace-only note is no note.
     *
     * Storing `"   "` would put an empty cell in the workspace's note column and
     * read as "the supplier said something", which is worse than silence.
     */
    public function test_a_whitespace_only_note_is_stored_as_nothing(): void
    {
        $this->capture(['supplier_note' => '   	  '])->assertStatus(201);

        $this->assertNull(ProviderBillingEntry::query()->sole()->supplier_note);
    }

    public function test_a_note_is_trimmed(): void
    {
        $this->capture(['supplier_note' => '   حالة خاصة   '])->assertStatus(201);

        $this->assertSame('حالة خاصة', ProviderBillingEntry::query()->sole()->supplier_note);
    }

    public function test_an_overlong_note_is_refused(): void
    {
        $this->capture(['supplier_note' => str_repeat('ا', 1001)])->assertStatus(422);

        $this->assertSame(0, ProviderBillingEntry::query()->count());
    }

    /**
     * The note is part of the historical capture and is never edited.
     *
     * A replay carrying a different note returns the committed row unchanged —
     * the same rule that stops a retry editing the amount. Restating a payment
     * is what the append-only correction is for.
     */
    public function test_a_replay_cannot_rewrite_a_committed_note(): void
    {
        $uuid = (string) Str::uuid();

        $this->capture(['submission_uuid' => $uuid, 'supplier_note' => 'الأصلية'])->assertStatus(201);
        $this->capture(['submission_uuid' => $uuid, 'supplier_note' => 'محاولة تعديل'])->assertStatus(200);

        $this->assertSame('الأصلية', ProviderBillingEntry::query()->sole()->supplier_note);
    }

    /**
     * The audit row says a note exists and how long it was, never what it said.
     *
     * It is the one value on the row the supplier controls freely, so it is the
     * one that does not belong in a trail people read while investigating money.
     */
    public function test_the_audit_row_records_the_notes_length_and_not_its_text(): void
    {
        $this->capture(['supplier_note' => 'سر تجاري لا ينبغي تسجيله'])->assertStatus(201);

        $row = DB::table('audit_events')
            ->where('action', 'provider_billing.entry.recorded')->latest('id')->first();

        $metadata = (string) $row->metadata;
        $this->assertStringNotContainsString('سر تجاري', $metadata);
        $this->assertStringContainsString('supplier_note_length', $metadata);
        $this->assertSame(24, json_decode($metadata, true)['supplier_note_length']);
    }

    /** An entry captured before the column existed keeps working. */
    public function test_an_entry_with_a_null_note_still_reads(): void
    {
        $this->capture()->assertStatus(201);
        $entry = ProviderBillingEntry::query()->sole();

        $this->assertNull($entry->supplier_note);
        $this->assertSame('115.00', $entry->amount_usd);
    }

    // ---- no internal ids cross the boundary --------------------------------

    public function test_a_levent_account_id_in_the_body_is_refused_not_ignored(): void
    {
        $this->account(self::ACC, self::MAILBOX);

        $this->capture(['starlink_account_id' => 1])->assertStatus(422);
        $this->assertSame(0, ProviderBillingEntry::query()->count());
    }

    public function test_the_response_never_carries_an_internal_id(): void
    {
        $this->account(self::ACC, self::MAILBOX);
        $body = $this->capture()->json();

        $this->assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{26}$/', (string) $body['entry_id'],
            'the external handle must be a ULID, never a row id');
    }

    // ---- ACC charset -------------------------------------------------------

    public function test_an_acc_outside_the_safe_charset_is_refused(): void
    {
        foreach (['=cmd|calc', "ACC-1\n2", 'ACC-<script>', str_repeat('A', 200), ''] as $bad) {
            $this->capture(['acc' => $bad, 'submission_uuid' => (string) Str::uuid()])
                ->assertStatus(422);
        }

        $this->assertSame(0, ProviderBillingEntry::query()->count());
    }

    // ---- helpers -----------------------------------------------------------

    /** @param  array<string,mixed>  $overrides */
    private function capture(array $overrides = [], ?string $token = null): TestResponse
    {
        return $this->withToken($token ?? $this->token)->postJson(self::CAPTURE, array_merge([
            'submission_uuid' => (string) Str::uuid(),
            'acc' => self::ACC,
            'provider_billing_email' => 'bg-6@example.test',
            'provider_subject_id' => '11111111-2222-3333-4444-555555555555',
            'amount_usd' => '115',
            'due_date' => '2026-09-06',
            'provider_currency' => 'PHP',
        ], $overrides));
    }

    private function account(string $acc, string $mailbox): StarlinkAccount
    {
        static $n = 0;
        $n++;

        $account = StarlinkAccount::createWithNumber([
            'account_number' => (string) (500000 + $n),
            'device_type' => 'standard',
            'acc_number' => $acc,
        ]);

        // `billing_account` is a SENSITIVE_FIELD and deliberately not fillable —
        // mass-assigning it here would have silently created every fixture with
        // a NULL mailbox and made the mismatch assertions pass for the wrong
        // reason.
        $account->forceFill(['billing_account' => $mailbox])->save();

        return $account->fresh();
    }

    private function grant(string $permission): void
    {
        app(PlatformPermissionService::class)->bootstrapGrant(
            $this->supplier->fresh(),
            $permission,
            new GrantExplicitPermissionCommand,
        );
    }

    private function assign(string $mailbox): void
    {
        ProviderBillingCapturer::query()->create([
            'user_id' => $this->supplier->id,
            'billing_account' => $mailbox,
            'is_active' => true,
        ]);
    }
}
