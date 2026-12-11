<?php

declare(strict_types=1);

namespace Tests\Unit\Accounts;

use App\Modules\Accounts\ValueObjects\UserTerminalId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * One rule for when two spellings are the same terminal.
 *
 * Starlink sends the id bare; the estate usually stores it behind a lowercase
 * `ut`. The lookup and the write must both treat those as one value, and must
 * treat nothing else as that value.
 */
final class UserTerminalIdTest extends TestCase
{
    private const HEX = '2130880c-80616403-d992e656';

    #[DataProvider('spellingsOfOneTerminal')]
    public function test_every_spelling_canonicalises_to_the_prefixed_lowercase_form(string $raw): void
    {
        self::assertSame('ut'.self::HEX, UserTerminalId::canonical($raw));
        self::assertSame(['ut'.self::HEX, self::HEX], UserTerminalId::lookupForms($raw));
    }

    /** @return array<string,array{string}> */
    public static function spellingsOfOneTerminal(): array
    {
        return [
            'bare, as Starlink sends it' => [self::HEX],
            'prefixed, as the estate stores it' => ['ut'.self::HEX],
            'uppercase' => [strtoupper('ut'.self::HEX)],
            'surrounding whitespace' => ["  \u{00A0}".self::HEX."\u{200F} "],
        ];
    }

    public function test_the_two_stored_spellings_are_the_same_terminal(): void
    {
        self::assertTrue(UserTerminalId::same(self::HEX, 'ut'.self::HEX));
        self::assertTrue(UserTerminalId::same('UT'.strtoupper(self::HEX), self::HEX));
        self::assertFalse(UserTerminalId::same(self::HEX, 'ut2130880c-80616403-d992e657'));
        self::assertFalse(UserTerminalId::same(self::HEX, null));
        self::assertFalse(UserTerminalId::same(null, null), 'two absent values are not one terminal');
    }

    #[DataProvider('notATerminal')]
    public function test_a_value_outside_the_grammar_is_never_canonicalised(string $raw): void
    {
        // Compared exactly as typed, so a historic row stays findable by its
        // own spelling — and nothing is padded, truncated or prefixed onto it.
        self::assertNull(UserTerminalId::canonical($raw));
        self::assertSame([mb_strtolower(trim($raw))], UserTerminalId::lookupForms($raw));
    }

    /** @return array<string,array{string}> */
    public static function notATerminal(): array
    {
        return [
            'one group short' => ['2130880c-80616403'],
            'a digit short' => ['2130880c-80616403-d992e65'],
            'a digit long' => ['2130880c-80616403-d992e6560'],
            'not hex' => ['2130880z-80616403-d992e656'],
            'a longer string containing it' => ['x'.self::HEX],
            'a different prefix' => ['id'.self::HEX],
            // The fragments the lookup bot's retired suffix search used to
            // resolve: `canonical()` is that bot's proof a UT is complete.
            'the last group' => ['d992e656'],
            'the last two groups' => ['80616403-d992e656'],
            'a truncated first group' => ['0880c-80616403-d992e656'],
            'ut and the last group' => ['utd992e656'],
        ];
    }

    public function test_blank_input_has_nothing_to_look_up(): void
    {
        self::assertNull(UserTerminalId::canonical(null));
        self::assertNull(UserTerminalId::canonical("  \u{00A0} "));
        self::assertSame([], UserTerminalId::lookupForms(null));
        self::assertSame([], UserTerminalId::lookupForms(''));
    }
}
