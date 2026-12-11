<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingCapturer;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use App\Platform\Tokens\Services\PairingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * What one supplier may learn about another's mailbox. The answer is nothing.
 *
 * Two suppliers hold the same permission and each is assigned a different
 * billing mailbox. Neither is a LEVANT employee, neither has a hierarchy grant,
 * and the accounts behind the two mailboxes belong to different classifications.
 *
 * A capture handle must not become an oracle — the same rule
 * `BillingReservationController::reservationFor()` already follows for a
 * reservation public id, and the reason it is written down there is that the
 * natural implementation forgets it.
 */
final class ProviderBillingDisclosureTest extends TestCase
{
    use RefreshDatabase;

    private const CAPTURE = '/api/starlink/provider-billing/entries';

    private const CONTEXT = '/api/starlink/provider-billing/context';

    private const FOREIGN_ACC = 'ACC-DF-80000001-80000-81';

    /**
     * The instant every test here runs at, frozen before anything is created.
     *
     * A capture is filed on the Europe/Istanbul day it is made, and the rows
     * this file plants by hand say `2026-09`. On the real clock the duplicate
     * probe compared September's planted row with a capture filed in whatever
     * month the suite ran in, so the refusals these tests assert only happened
     * in September 2026. 12:00 UTC is 15:00 in Istanbul: one day on both
     * calendars.
     */
    private const NOW = '2026-09-09 12:00:00';

    private User $mine;

    private string $myToken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(self::NOW);

        RateLimiter::clear('starlink-pb:1');
        RateLimiter::clear('starlink-pb:2');
        Cache::flush();

        $this->mine = $this->capturer('bg.6');
        $this->myToken = $this->tokenFor($this->mine);
    }

    /**
     * The context endpoint answers about the caller's own mailbox, or not at all.
     *
     * Before this test it answered about any ACC anybody had ever captured: a
     * supplier holding `bg.6` could type another mailbox's account number and be
     * told the amount somebody else recorded, the month, and the match state.
     * No guessing was needed — just an account number.
     */
    public function test_context_does_not_disclose_another_mailboxs_entry(): void
    {
        $this->foreignEntry();

        $this->withToken($this->myToken)
            ->postJson(self::CONTEXT, ['acc' => self::FOREIGN_ACC, 'due_date' => '2026-09-06'])
            ->assertStatus(200)
            ->assertJsonPath('already_recorded', false)
            ->assertJsonPath('existing', []);
    }

    public function test_context_still_shows_the_callers_own_entry(): void
    {
        $this->ownEntry();

        $this->withToken($this->myToken)
            ->postJson(self::CONTEXT, ['acc' => 'ACC-DF-90000001-90000-91', 'due_date' => '2026-09-06'])
            ->assertStatus(200)
            ->assertJsonPath('already_recorded', true)
            ->assertJsonPath('existing.0.amount_usd', '11.00');
    }

    public function test_a_capturer_with_no_assignment_learns_nothing(): void
    {
        $this->foreignEntry();
        ProviderBillingCapturer::query()->where('user_id', $this->mine->id)->delete();

        $this->withToken($this->myToken)
            ->postJson(self::CONTEXT, ['acc' => self::FOREIGN_ACC, 'due_date' => '2026-09-06'])
            ->assertStatus(200)
            ->assertJsonPath('existing', []);
    }

    /**
     * A submission uuid is a handle, and a handle is not an oracle.
     *
     * The replay path returned whatever row carried the uuid, without asking
     * whose it was — so presenting another capturer's key returned their amount,
     * month and match state. A v4 uuid is not guessable, which is why this is a
     * hardening finding rather than an open door; it is also why the fix is one
     * `where` and costs nothing.
     */
    public function test_replaying_another_capturers_submission_uuid_discloses_nothing(): void
    {
        $foreign = $this->foreignEntry();

        $response = $this->withToken($this->myToken)->postJson(self::CAPTURE, [
            'submission_uuid' => $foreign->submission_uuid,
            'acc' => self::FOREIGN_ACC,
            'provider_billing_email' => 'bg-6@example.test',
            'amount_usd' => '1',
            'due_date' => '2026-09-06',
        ]);

        $this->assertNotSame($foreign->public_id, $response->json('entry_id'),
            'the foreign entry must never be handed back');
        $this->assertNotSame('99.00', $response->json('amount_usd'),
            'nor its amount');

        // The foreign row is untouched whatever else happened.
        $this->assertSame('99.00', $foreign->fresh()->amount_usd);
    }

    /** The caller's OWN retry must still be absorbed — the control for the test above. */
    public function test_the_callers_own_retry_is_still_a_replay(): void
    {
        $uuid = (string) Str::uuid();
        $body = [
            'submission_uuid' => $uuid,
            'acc' => 'ACC-DF-90000001-90000-91',
            'provider_billing_email' => 'bg-6@example.test',
            'amount_usd' => '12',
            'due_date' => '2026-09-06',
        ];

        $first = $this->withToken($this->myToken)->postJson(self::CAPTURE, $body)->assertStatus(201);
        $again = $this->withToken($this->myToken)->postJson(self::CAPTURE, $body)->assertStatus(200);

        $this->assertSame($first->json('entry_id'), $again->json('entry_id'));
        $this->assertSame(1, ProviderBillingEntry::query()->count());
    }

    /**
     * The duplicate refusal is the same oracle wearing a different hat.
     *
     * The probe asked "has ANY entry been recorded for this ACC and month?", so
     * a supplier who typed another mailbox's account number got a 409 telling
     * them somebody had already paid it. The refusal is a convenience against a
     * double-charge by ONE person; it was never meant to answer questions about
     * another supplier's books.
     *
     * Scoped to the caller's own mailboxes rather than to the single mailbox
     * being captured, so a supplier holding two mailboxes is still stopped from
     * recording the same ACC twice under different ones.
     */
    public function test_another_mailboxs_entry_does_not_trigger_a_duplicate_refusal(): void
    {
        $this->foreignEntry();

        $this->withToken($this->myToken)->postJson(self::CAPTURE, [
            'submission_uuid' => (string) Str::uuid(),
            'acc' => self::FOREIGN_ACC,
            'provider_billing_email' => 'bg-6@example.test',
            'amount_usd' => '5',
            'due_date' => '2026-09-06',
        ])->assertStatus(201);
    }

    /** The control: the caller's OWN prior entry still refuses. */
    public function test_the_callers_own_prior_entry_still_refuses(): void
    {
        $this->ownEntry();

        $this->withToken($this->myToken)->postJson(self::CAPTURE, [
            'submission_uuid' => (string) Str::uuid(),
            'acc' => 'ACC-DF-90000001-90000-91',
            'provider_billing_email' => 'bg-6@example.test',
            'amount_usd' => '5',
            'due_date' => '2026-09-06',
        ])->assertStatus(409)->assertJsonPath('code', 'provider_billing_duplicate_exists');
    }

    /** And a second mailbox the SAME person holds is still their own book. */
    public function test_a_second_mailbox_the_same_person_holds_still_refuses(): void
    {
        ProviderBillingCapturer::query()->create([
            'user_id' => $this->mine->id,
            'billing_account' => 'bg.7',
            'is_active' => true,
        ]);
        $this->entry($this->mine, 'ACC-DF-90000001-90000-91', 'bg.7', '3.00');

        $this->withToken($this->myToken)->postJson(self::CAPTURE, [
            'submission_uuid' => (string) Str::uuid(),
            'acc' => 'ACC-DF-90000001-90000-91',
            'provider_billing_email' => 'bg-6@example.test',
            'amount_usd' => '5',
            'due_date' => '2026-09-06',
        ])->assertStatus(409);
    }

    // ---- helpers -----------------------------------------------------------

    private function capturer(string $mailbox): User
    {
        $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user->fresh(),
            PlatformPermissionService::PROVIDER_BILLING_CAPTURE,
            new GrantExplicitPermissionCommand,
        );
        ProviderBillingCapturer::query()->create([
            'user_id' => $user->id,
            'billing_account' => $mailbox,
            'is_active' => true,
        ]);

        return $user->fresh();
    }

    private function tokenFor(User $user): string
    {
        return $user->createToken('t', [
            PairingService::TOKEN_ABILITY,
            PairingService::PROVIDER_BILLING_ABILITY,
        ], now()->addDay())->plainTextToken;
    }

    /** An entry recorded by somebody else, under a mailbox this caller does not hold. */
    private function foreignEntry(): ProviderBillingEntry
    {
        $other = $this->capturer('bg.9');

        return $this->entry($other, self::FOREIGN_ACC, 'bg.9', '99.00');
    }

    private function ownEntry(): ProviderBillingEntry
    {
        return $this->entry($this->mine, 'ACC-DF-90000001-90000-91', 'bg.6', '11.00');
    }

    private function entry(User $actor, string $acc, string $mailbox, string $amount): ProviderBillingEntry
    {
        $entry = new ProviderBillingEntry;
        foreach ([
            'public_id' => (string) Str::ulid(),
            'submission_uuid' => (string) Str::uuid(),
            'acc_snapshot' => $acc,
            'billing_account' => $mailbox,
            'amount_usd' => $amount,
            'billing_month' => '2026-09',
            'due_date' => '2026-09-06',
            'match_state' => ProviderBillingEntry::UNMATCHED,
            'recorded_by_user_id' => $actor->id,
            'recorded_at' => now(),
        ] as $key => $value) {
            $entry->{$key} = $value;
        }
        $entry->save();

        return $entry;
    }
}
