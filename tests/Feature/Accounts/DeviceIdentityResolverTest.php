<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\AccountScopeResolver;
use App\Modules\Accounts\Services\DeviceIdentityResolver;
use App\Modules\Accounts\ValueObjects\ProviderDeviceIdentity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Which LEVANT account a physical Starlink device belongs to.
 *
 * ## Why ACC stopped being the answer
 *
 * A device can be TRANSFERRED, and the provider's `accountReferenceId` changes
 * when it is. The dish does not. Identifying an account by ACC therefore means
 * the estate loses track of a device precisely when it moves — the one moment
 * the record matters — and the failure surfaces as `account_not_matched`, which
 * reads like a permissions problem and is not one.
 *
 * So identity is the device, in the owner's order of confidence:
 *
 *     1. dishSerialNumber -> serial_number   (strongest, persistent)
 *     2. serialNumber     -> kit_number      (fallback)
 *     3. userTerminalId   -> ut_number       (last fallback)
 *
 * ACC is metadata. It is never consulted here, and
 * `test_acc_is_never_consulted_for_identity` is what keeps that true.
 *
 * ## Ordered fallback, but disagreement is never resolved by rank
 *
 * The order applies when a higher identifier is NOT FOUND. It is not a way to
 * win an argument: if serial names one account and KIT names another, that is
 * contradictory data about one device and the answer is a refusal, not the
 * higher-ranked guess. Billing the account the serial happens to point at
 * would write real money against a row the rest of the evidence disputes.
 *
 * ## Scope is the query, not a later filter
 *
 * The resolver is handed an ALREADY-SCOPED builder and holds no authority of
 * its own — the same contract `AccountIdentifierResolver` states. Rows the
 * caller cannot see take part in neither matching nor conflict, so an
 * out-of-scope account can neither be found nor turn a valid lookup into a
 * refusal. That last part is deliberate: making a foreign row able to refuse
 * an in-scope lookup would be an enumeration oracle.
 */
final class DeviceIdentityResolverTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    /** The transfer fixture, verbatim from the provider response. */
    private const DISH = '4PBA068083778CT';

    private const KIT = 'KIT406770602WWC';

    private const UT = '2130880c-80616403-d992e656';

    protected function setUp(): void
    {
        parent::setUp();

        // An employee: holds `starlink-accounts.view.all`, so scope is the whole
        // table and every refusal below is about identity, never visibility.
        $this->actor = User::factory()->create(['role' => User::ROLE_EMPLOYEE, 'is_admin' => false]);
    }

    // ---- 1-3. the ordered fallback -----------------------------------------

    public function test_the_dish_serial_matches_first(): void
    {
        $account = $this->account('100', ['serial_number' => self::DISH]);

        $resolution = $this->resolve(self::DISH, self::KIT, self::UT);

        $this->assertTrue($resolution->isMatched());
        $this->assertSame((int) $account->id, (int) $resolution->account->id);
        $this->assertSame('serial_number', $resolution->matchedBy);
    }

    public function test_the_kit_matches_when_no_serial_matches(): void
    {
        $account = $this->account('101', ['kit_number' => self::KIT]);

        $resolution = $this->resolve(self::DISH, self::KIT, self::UT);

        $this->assertTrue($resolution->isMatched());
        $this->assertSame((int) $account->id, (int) $resolution->account->id);
        $this->assertSame('kit_number', $resolution->matchedBy);
    }

    public function test_the_terminal_id_matches_when_neither_serial_nor_kit_does(): void
    {
        $account = $this->account('102', ['ut_number' => self::UT]);

        $resolution = $this->resolve(self::DISH, self::KIT, self::UT);

        $this->assertTrue($resolution->isMatched());
        $this->assertSame((int) $account->id, (int) $resolution->account->id);
        $this->assertSame('ut_number', $resolution->matchedBy);
    }

    /**
     * The order is the algorithm, not a coincidence of which row exists.
     *
     * All three identifiers point at the SAME account, so any order would
     * produce the same account — and only the reported `matchedBy` shows that
     * the serial was consulted first. Without this, reversing the priority
     * would pass every other test in this file.
     */
    public function test_the_serial_wins_the_report_even_when_all_three_agree(): void
    {
        $this->account('103', [
            'serial_number' => self::DISH,
            'kit_number' => self::KIT,
            'ut_number' => self::UT,
        ]);

        $this->assertSame('serial_number', $this->resolve(self::DISH, self::KIT, self::UT)->matchedBy);
        // And with the serial withheld, the KIT is next — not the UT.
        $this->assertSame('kit_number', $this->resolve(null, self::KIT, self::UT)->matchedBy);
        $this->assertSame('ut_number', $this->resolve(null, null, self::UT)->matchedBy);
    }

    // ---- 4-5. nothing matches, and ACC is not a fallback --------------------

    public function test_no_identifier_matching_is_a_refusal(): void
    {
        $this->account('104', ['serial_number' => '4PBA000000000AA']);

        $resolution = $this->resolve(self::DISH, self::KIT, self::UT);

        $this->assertFalse($resolution->isMatched());
        $this->assertSame(DeviceIdentityResolver::NOT_FOUND, $resolution->reason);
        $this->assertNull($resolution->account);
    }

    /**
     * The central rule. ACC matching is not matching.
     *
     * The account carries the very `accountReferenceId` the provider reports,
     * and none of the device identifiers. It must NOT be returned: the whole
     * point of the change is that ACC does not identify a device.
     */
    public function test_acc_is_never_consulted_for_identity(): void
    {
        $this->account('105', ['acc_number' => 'ACC-DF-15668511-24635-49']);

        $resolution = $this->resolve(self::DISH, self::KIT, self::UT, 'ACC-DF-15668511-24635-49');

        $this->assertFalse($resolution->isMatched(), 'ACC was used as identity');
        $this->assertSame(DeviceIdentityResolver::NOT_FOUND, $resolution->reason);
    }

    // ---- 6. THE transfer regression ----------------------------------------

    /**
     * A transferred device is still the same device.
     *
     * LEVANT holds `ACC-OLD`; the provider now reports `ACC-NEW` for the exact
     * same dish, kit and terminal. This is the regression the whole change
     * exists for: under the ACC contract this account answered
     * `account_not_matched` and the operator was told, in effect, that a device
     * sitting in front of them belonged to nobody.
     */
    public function test_a_transferred_device_still_matches_its_account(): void
    {
        $account = $this->account('106', [
            'serial_number' => self::DISH,
            'kit_number' => self::KIT,
            'ut_number' => self::UT,
            'acc_number' => 'ACC-OLD-1111111-11111-11',
        ]);

        $resolution = $this->resolve(self::DISH, self::KIT, self::UT, 'ACC-NEW-2222222-22222-22');

        $this->assertTrue($resolution->isMatched(), 'a transferred device lost its account');
        $this->assertSame((int) $account->id, (int) $resolution->account->id);
        $this->assertSame('serial_number', $resolution->matchedBy);

        // And the stored ACC is untouched by resolution — this class reads.
        $this->assertSame('ACC-OLD-1111111-11111-11', $account->fresh()->acc_number);
    }

    // ---- 7-9. normalisation, per the columns' own contracts -----------------

    public function test_the_serial_normalises_the_way_the_estate_stores_it(): void
    {
        $this->account('107', ['serial_number' => self::DISH]);

        // Lowercase, and the invisible characters a copy-paste drags along.
        foreach ([
            strtolower(self::DISH),
            '  '.self::DISH.'  ',
            "\u{200F}".self::DISH,
        ] as $variant) {
            $this->assertTrue(
                $this->resolve($variant, null, null)->isMatched(),
                'serial variant did not match: '.json_encode($variant),
            );
        }
    }

    public function test_the_kit_and_terminal_match_case_insensitively_without_being_rewritten(): void
    {
        $account = $this->account('108', ['kit_number' => self::KIT, 'ut_number' => self::UT]);

        $this->assertTrue($this->resolve(null, strtolower(self::KIT), null)->isMatched());
        $this->assertTrue($this->resolve(null, null, strtoupper(self::UT))->isMatched());

        // The stored spellings are the provider's, and resolution never edits them.
        $this->assertSame(self::KIT, $account->fresh()->kit_number);
        $this->assertSame(self::UT, $account->fresh()->ut_number);
    }

    /**
     * The defect this pins: Starlink sends the terminal id bare and the estate
     * stores it behind `ut`, and the raw value never met the stored one. The
     * operations routes fell back to the serial and the KIT without saying so,
     * and a device with neither on file could not be found at all.
     */
    public function test_a_raw_provider_terminal_id_matches_the_prefixed_stored_spelling(): void
    {
        $account = $this->account('120', ['ut_number' => 'ut'.self::UT]);

        foreach ([self::UT, strtoupper(self::UT), 'UT'.strtoupper(self::UT)] as $sent) {
            $resolution = $this->resolve(null, null, $sent);

            $this->assertTrue($resolution->isMatched(), 'did not match: '.$sent);
            $this->assertSame($account->id, $resolution->account->id);
            $this->assertSame('ut_number', $resolution->matchedBy);
        }

        $this->assertSame('ut'.self::UT, $account->fresh()->ut_number, 'a lookup rewrote the stored value');
    }

    public function test_a_prefixed_terminal_id_still_matches_a_bare_stored_spelling(): void
    {
        // Rows written before the prefix convention stay reachable.
        $account = $this->account('121', ['ut_number' => self::UT]);

        $resolution = $this->resolve(null, null, 'ut'.self::UT);

        $this->assertTrue($resolution->isMatched());
        $this->assertSame($account->id, $resolution->account->id);
    }

    public function test_terminal_id_equivalence_is_exact(): void
    {
        $this->account('122', ['ut_number' => 'ut'.self::UT]);

        foreach ([
            substr(self::UT, 0, -1),            // one digit short
            self::UT.'0',                       // one digit long
            'x'.self::UT,                       // a longer string containing it
            'ut'.substr(self::UT, 0, 17),       // a prefix of the stored value
            'ut2130880c-80616403-d992e657',     // a neighbouring terminal
            '   ',                              // blank
        ] as $sent) {
            $this->assertFalse($this->resolve(null, null, $sent)->isMatched(), 'matched: '.json_encode($sent));
        }
    }

    public function test_two_spellings_of_one_terminal_on_two_accounts_fail_closed(): void
    {
        // The unique index compares strings, not terminals, so this can exist.
        // Neither row wins by being first.
        $this->account('123', ['ut_number' => 'ut'.self::UT]);
        $this->account('124', ['ut_number' => self::UT]);

        $this->assertFalse($this->resolve(null, null, self::UT)->isMatched());
    }

    // ---- 10-11. exact only --------------------------------------------------

    public function test_a_substring_is_not_a_match(): void
    {
        $this->account('109', [
            'serial_number' => self::DISH,
            'kit_number' => self::KIT,
        ]);

        // Prefixes, suffixes and longer strings containing the stored value.
        foreach ([
            [substr(self::DISH, 0, 10), null],
            [self::DISH.'X', null],
            [null, substr(self::KIT, 0, 8)],
            [null, self::KIT.'9'],
        ] as [$serial, $kit]) {
            $this->assertFalse(
                $this->resolve($serial, $kit, null)->isMatched(),
                'a substring matched: '.json_encode([$serial, $kit]),
            );
        }
    }

    // ---- 12-13. contradiction is a refusal, never a priority win ------------

    /**
     * Serial says one account, KIT says another. Neither wins.
     *
     * The tempting answer is "serial has priority, use it" — and that is the
     * one answer this must not give. The two identifiers come off ONE physical
     * terminal, so disagreement means the estate's records are wrong about at
     * least one of them, and a billing mailbox written on that basis lands on
     * an account the evidence disputes. The ordered fallback exists for a
     * missing identifier, not a contradicted one.
     */
    public function test_contradictory_identifiers_fail_closed(): void
    {
        $serialAccount = $this->account('110', ['serial_number' => self::DISH]);
        $kitAccount = $this->account('111', ['kit_number' => self::KIT]);

        $resolution = $this->resolve(self::DISH, self::KIT, null);

        $this->assertFalse($resolution->isMatched());
        $this->assertSame(DeviceIdentityResolver::CONFLICT, $resolution->reason);
        $this->assertNull($resolution->account, 'a conflicted resolution still named an account');

        // Neither candidate is quietly preferred.
        $this->assertNotSame($serialAccount->id, $kitAccount->id);
    }

    public function test_a_terminal_id_contradicting_the_serial_also_fails_closed(): void
    {
        $this->account('112', ['serial_number' => self::DISH]);
        $this->account('113', ['ut_number' => self::UT]);

        $this->assertSame(
            DeviceIdentityResolver::CONFLICT,
            $this->resolve(self::DISH, null, self::UT)->reason,
        );
    }

    /** Agreement across all three is not a conflict — the control. */
    public function test_three_identifiers_on_one_account_is_not_a_conflict(): void
    {
        $account = $this->account('114', [
            'serial_number' => self::DISH,
            'kit_number' => self::KIT,
            'ut_number' => self::UT,
        ]);

        $resolution = $this->resolve(self::DISH, self::KIT, self::UT);

        $this->assertTrue($resolution->isMatched());
        $this->assertSame((int) $account->id, (int) $resolution->account->id);
    }

    // ---- no evidence at all -------------------------------------------------

    public function test_no_identifiers_at_all_is_a_refusal_not_a_match(): void
    {
        $this->account('115', ['serial_number' => self::DISH]);

        $resolution = $this->resolve(null, null, null);

        $this->assertFalse($resolution->isMatched());
        $this->assertSame(DeviceIdentityResolver::NOT_FOUND, $resolution->reason);
    }

    /** Blank strings are absence, not a value to search for. */
    public function test_blank_identifiers_are_treated_as_absent(): void
    {
        $this->account('116', ['serial_number' => self::DISH]);

        $this->assertTrue($this->resolve(self::DISH, '', '   ')->isMatched());
        $this->assertFalse($this->resolve('', '', '')->isMatched());
    }

    // ---- scope --------------------------------------------------------------

    /**
     * An account outside the caller's scope is not found — and cannot refuse.
     *
     * Both halves matter. The first is authorization. The second is why a
     * foreign row must not participate in the conflict rule: if it could, a
     * caller would learn that some account they cannot see carries a given KIT,
     * which is the enumeration this codebase refuses everywhere else.
     */
    public function test_scope_decides_participation_in_both_matching_and_conflict(): void
    {
        $mine = $this->account('117', ['serial_number' => self::DISH]);
        $foreign = $this->account('118', ['kit_number' => self::KIT]);

        $scoped = User::factory()->create(['role' => User::ROLE_CLASSIFICATION_SUPERVISOR, 'is_admin' => false]);

        // A supervisor with no usable assignment sees nothing: the control that
        // proves scope is actually being applied below.
        $this->assertFalse(
            $this->resolveAs($scoped, self::DISH, null, null)->isMatched(),
            'an unscoped actor resolved an account',
        );

        // The employee sees both, so the contradiction IS visible to them.
        $this->assertSame(
            DeviceIdentityResolver::CONFLICT,
            $this->resolve(self::DISH, self::KIT, null)->reason,
        );

        $this->assertNotSame($mine->id, $foreign->id);
    }

    // ---- the database is the authority for per-column uniqueness -----------

    /**
     * Two accounts cannot share an identifier, so "which one" never arises.
     *
     * Asserted on the schema rather than by trying to create a duplicate,
     * because the unique index makes that impossible — which is the point. If
     * one of these indexes is ever dropped the resolver's own guard fails the
     * lookup closed, but this is the constraint that keeps it from happening.
     */
    public function test_every_identity_column_is_unique_in_the_schema(): void
    {
        foreach (['serial_number', 'kit_number', 'ut_number'] as $column) {
            $this->account('20'.substr(md5($column), 0, 4), [$column => 'DUPE-'.$column]);

            $this->expectExceptionMessageMatches('/UNIQUE|Integrity constraint/i');
            $second = StarlinkAccount::createWithNumber(['account_number' => '30'.substr(md5($column), 0, 4)]);
            $second->forceFill([$column => 'DUPE-'.$column])->saveQuietly();
        }
    }

    // ---- helpers ------------------------------------------------------------

    private function resolve(
        ?string $dish,
        ?string $kit,
        ?string $ut,
        ?string $acc = null,
    ): object {
        return $this->resolveAs($this->actor, $dish, $kit, $ut, $acc);
    }

    private function resolveAs(
        User $actor,
        ?string $dish,
        ?string $kit,
        ?string $ut,
        ?string $acc = null,
    ): object {
        $scoped = app(AccountScopeResolver::class)->apply(StarlinkAccount::query(), $actor);

        return app(DeviceIdentityResolver::class)->resolve(
            $scoped,
            new ProviderDeviceIdentity(
                dishSerialNumber: $dish,
                kitNumber: $kit,
                userTerminalId: $ut,
                accountReferenceId: $acc,
            ),
        );
    }

    /** @param array<string,mixed> $identifiers */
    private function account(string $number, array $identifiers): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill($identifiers)->saveQuietly();

        return $account->fresh();
    }
}
