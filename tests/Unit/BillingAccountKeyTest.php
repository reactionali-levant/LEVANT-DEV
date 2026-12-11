<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Accounts\ValueObjects\BillingAccountKey;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The billing mailbox grammar, and the day rule it is built on.
 *
 * Two spellings of the same mailbox are already in the estate — the Activation
 * Data Entry block Billing types by hand stores `bg.28.03`
 * (tests/Feature/Accounts/ActivationDataEntryTest.php:432) while the Excel sync
 * fixtures carry `bg-7` — because `starlink_accounts.billing_account` is a
 * free-text column with no parser behind it. Counting those apart would report
 * one mailbox holding 150 accounts as two mailboxes holding 75 each, so this
 * object reads both separators and writes exactly one.
 *
 * It refuses everything else rather than guessing. A value an operator typed by
 * hand is reportable, never silently repaired.
 */
final class BillingAccountKeyTest extends TestCase
{
    // ---- parsing and formatting ---------------------------------------------

    public function test_a_base_key_parses_and_formats(): void
    {
        $key = BillingAccountKey::parse('bg.2');

        $this->assertSame('bg.2', $key->value);
        $this->assertSame(2, $key->day);
        $this->assertNull($key->sequence);
        $this->assertTrue($key->isBase());
    }

    public function test_the_first_child_parses_and_formats(): void
    {
        $key = BillingAccountKey::parse('bg.2.01');

        $this->assertSame('bg.2.01', $key->value);
        $this->assertSame(2, $key->day);
        $this->assertSame(1, $key->sequence);
        $this->assertFalse($key->isBase());
    }

    public function test_the_second_child_parses_and_formats(): void
    {
        $key = BillingAccountKey::parse('bg.2.02');

        $this->assertSame('bg.2.02', $key->value);
        $this->assertSame(2, $key->sequence);
    }

    public function test_the_mailbox_spelling_parses_to_the_canonical_one(): void
    {
        // The extension writes `bg-2-01` (extensions/levant-ops-report/content.js:1146)
        // and the workbook writes `bg.2.01`. One mailbox, one key.
        $this->assertSame('bg.2.01', BillingAccountKey::parse('bg-2-01')->value);
        $this->assertSame('bg.2', BillingAccountKey::parse('bg-2')->value);
        $this->assertSame('bg.2.01', BillingAccountKey::parse('  BG-2.01 ')->value);
    }

    public function test_the_canonical_value_converts_to_a_mailbox(): void
    {
        $key = BillingAccountKey::parse('bg.28.03');

        $this->assertSame('bg-28-03', $key->mailboxLocalPart());
        $this->assertSame('bg-28-03@example.test', $key->email('example.test'));
        $this->assertSame('bg-2', BillingAccountKey::parse('bg.2')->mailboxLocalPart());
    }

    /**
     * @return list<array{0:string}>
     */
    public static function malformedValues(): array
    {
        return [
            [''],
            ['   '],
            ['bg'],
            ['bg2'],
            ['bg.'],
            ['bg.0'],            // there is no day zero
            ['bg.32'],           // nor a 32nd
            ['bg.2.1'],          // the sequence is always two digits
            ['bg.2.001'],
            ['bg.2.00'],         // .00 is the base, spelled wrongly
            ['bg:28:03'],        // stored today; a parser test, never a grammar
            ['bg.2.01.03'],
            ['bg.2 .01'],
            ['xg.2'],
            ['bg.2x'],
        ];
    }

    #[DataProvider('malformedValues')]
    public function test_a_malformed_value_fails_safely(string $raw): void
    {
        $this->assertNull(BillingAccountKey::tryParse($raw), "tryParse accepted {$raw}");
    }

    public function test_parse_throws_where_try_parse_returns_null(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(BillingAccountKey::ERR_INVALID);

        BillingAccountKey::parse('bg:28:03');
    }

    public function test_try_parse_tolerates_null(): void
    {
        // The column is nullable, and the census reads whatever is in it.
        $this->assertNull(BillingAccountKey::tryParse(null));
    }

    public function test_day_two_does_not_collide_with_day_twenty(): void
    {
        $two = BillingAccountKey::parse('bg.2');
        $twenty = BillingAccountKey::parse('bg.20');

        $this->assertSame(2, $two->day);
        $this->assertSame(20, $twenty->day);
        $this->assertNotSame($two->value, $twenty->value);
        $this->assertFalse($two->equals($twenty));

        // And the child of one is not the base of the other, which is the shape
        // a prefix match would confuse.
        $this->assertNotSame(
            BillingAccountKey::parse('bg.2.01')->value,
            BillingAccountKey::parse('bg.20')->value,
        );
    }

    // ---- day normalization ---------------------------------------------------

    /**
     * The rule is transcribed from extensions/levant-ops-report/content.js:1137,
     * not re-derived. 29, 30 and 31 clamp to 28 because a subscription billed on
     * a date February does not have is administered on the 28th.
     *
     * @return list<array{0:mixed,1:int|null}>
     */
    public static function days(): array
    {
        return [
            [1, 1],
            [2, 2],
            [27, 27],
            [28, 28],
            [29, 28],
            [30, 28],
            [31, 28],
            ['15', 15],
            [0, null],
            [-1, null],
            [32, null],
            [2.5, null],
            ['abc', null],
            [null, null],
            ['', null],
            [true, null],
        ];
    }

    #[DataProvider('days')]
    public function test_the_billing_day_rule_is_preserved(mixed $raw, ?int $expected): void
    {
        $this->assertSame($expected, BillingAccountKey::normalizeDay($raw));
    }

    // ---- sequencing ----------------------------------------------------------

    public function test_the_candidate_walk_starts_at_the_base_and_has_no_five_ceiling(): void
    {
        /*
         * The defect this replaces: `buildCandidates` in the extension
         * (content.js:1146) stops at `bg-D-05`, so a sixth mailbox needs a code
         * change and a reshipped extension.
         */
        $candidates = BillingAccountKey::candidatesForDay(2);

        $this->assertSame('bg.2', $candidates[0]->value);
        $this->assertSame('bg.2.01', $candidates[1]->value);
        $this->assertSame('bg.2.05', $candidates[5]->value);
        $this->assertSame('bg.2.06', $candidates[6]->value);
        $this->assertSame('bg.2.99', $candidates[99]->value);
        $this->assertCount(100, $candidates);
    }

    public function test_next_walks_the_sequence_and_ends_at_the_grammar(): void
    {
        $this->assertSame('bg.2.01', BillingAccountKey::parse('bg.2')->next()?->value);
        $this->assertSame('bg.2.02', BillingAccountKey::parse('bg.2.01')->next()?->value);
        $this->assertSame('bg.2.06', BillingAccountKey::parse('bg.2.05')->next()?->value);
        $this->assertNull(BillingAccountKey::parse('bg.2.99')->next());
    }

    public function test_the_address_spelling_parses_to_a_key(): void
    {
        /*
         * The extension deny-list is 29 mailbox ADDRESSES
         * (`extensions/levant-ops-report/content.js:1085`), and the owner has
         * to be able to paste it at `accounts:billing-capacity --compare`
         * verbatim to find out what it ever meant. Taking the local part is a
         * grammar question, so it lives here rather than in a command.
         */
        $this->assertSame('bg.1', BillingAccountKey::tryParseMailbox('bg-1@shamstar.site')?->value);
        $this->assertSame('bg.28.02', BillingAccountKey::tryParseMailbox('BG-28-02@Example.Test')?->value);

        // A bare key is accepted too — the list may be written either way.
        $this->assertSame('bg.2.01', BillingAccountKey::tryParseMailbox('bg.2.01')?->value);

        $this->assertNull(BillingAccountKey::tryParseMailbox('notabilling@example.test'));
        $this->assertNull(BillingAccountKey::tryParseMailbox('bg-1@one@two'));
        $this->assertNull(BillingAccountKey::tryParseMailbox('@example.test'));
        $this->assertNull(BillingAccountKey::tryParseMailbox(null));
    }

    public function test_the_family_match_terms_are_anchored(): void
    {
        /*
         * The SQL a prefix match would get wrong. `LIKE 'bg.2%'` reads every
         * one of day 20's accounts as day 2's, which would report a full
         * mailbox as empty and put a seventy-sixth account in it.
         */
        $terms = BillingAccountKey::familyMatchTerms(2);

        $this->assertSame(['bg.2', 'bg-2'], $terms['exact']);
        $this->assertSame(['bg.2.', 'bg.2-', 'bg-2.', 'bg-2-'], $terms['prefixes']);

        foreach ($terms['prefixes'] as $prefix) {
            $this->assertStringStartsNotWith('bg.20', $prefix);
            // Every prefix ends in a separator, so a child cannot be a longer
            // day number.
            $this->assertContains(substr($prefix, -1), BillingAccountKey::SEPARATORS);
        }
    }

    public function test_a_mailbox_serves_the_billing_day_its_family_names(): void
    {
        // Through the day rule, never raw: 29–31 are the 28th's.
        $this->assertTrue(BillingAccountKey::parse('bg.15.02')->servesBillingDay(15));
        $this->assertTrue(BillingAccountKey::parse('bg.28')->servesBillingDay(30));
        $this->assertTrue(BillingAccountKey::parse('bg.28.03')->servesBillingDay('31'));
        $this->assertFalse(BillingAccountKey::parse('bg.30')->servesBillingDay(30));
        $this->assertFalse(BillingAccountKey::parse('bg.2')->servesBillingDay(20));
        $this->assertFalse(BillingAccountKey::parse('bg.28')->servesBillingDay(27));
        // No day is no answer — never a match.
        foreach ([null, 0, 32, 'x', true, 15.5] as $none) {
            $this->assertFalse(BillingAccountKey::parse('bg.15')->servesBillingDay($none), var_export($none, true));
        }
    }

    public function test_a_key_can_be_built_without_a_string(): void
    {
        $this->assertSame('bg.28', BillingAccountKey::base(28)->value);
        $this->assertSame('bg.28.03', BillingAccountKey::child(28, 3)->value);
    }

    public function test_building_outside_the_grammar_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        BillingAccountKey::child(2, 100);
    }
}
