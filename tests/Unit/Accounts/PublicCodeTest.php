<?php

declare(strict_types=1);

namespace Tests\Unit\Accounts;

use App\Modules\Accounts\ValueObjects\PublicCode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The format itself: what a public code is, and what it refuses to be.
 *
 * Pure — no database, no container. Everything about uniqueness lives in
 * DistributionPlacePublicCodeTest, which needs a table to be unique in.
 */
final class PublicCodeTest extends TestCase
{
    // ---- generation ---------------------------------------------------------

    public function test_a_generated_code_is_exactly_six_characters(): void
    {
        for ($i = 0; $i < 200; $i++) {
            self::assertSame(6, strlen(PublicCode::generate()));
        }
    }

    public function test_a_generated_code_uses_only_the_approved_alphabet(): void
    {
        $allowed = str_split(PublicCode::ALPHABET);

        for ($i = 0; $i < 200; $i++) {
            foreach (str_split(PublicCode::generate()) as $character) {
                self::assertContains($character, $allowed, "[{$character}] is outside the approved alphabet");
            }
        }
    }

    public function test_a_generated_code_never_contains_an_ambiguous_character(): void
    {
        // The whole reason for a custom alphabet. `I`/`1` and `O`/`0` are the
        // pairs that get misread when a code is spoken or handwritten.
        for ($i = 0; $i < 500; $i++) {
            $code = PublicCode::generate();
            self::assertSame(0, preg_match('/[IO01]/', $code), "[{$code}] contains an ambiguous character");
        }
    }

    public function test_the_alphabet_is_thirty_two_distinct_characters(): void
    {
        $characters = str_split(PublicCode::ALPHABET);

        self::assertCount(32, $characters);
        self::assertSame($characters, array_values(array_unique($characters)), 'the alphabet repeats a character');
    }

    public function test_every_generated_code_matches_the_published_pattern(): void
    {
        for ($i = 0; $i < 200; $i++) {
            self::assertTrue(PublicCode::isValid(PublicCode::generate()));
        }
    }

    public function test_generation_is_not_a_predictable_sequence(): void
    {
        // Not a statistical test — a smoke test that the generator is not a
        // counter or a constant. A CSPRNG producing 200 identical draws from
        // 1.07 billion possibilities is not something to plan around.
        $codes = [];
        for ($i = 0; $i < 200; $i++) {
            $codes[] = PublicCode::generate();
        }

        self::assertGreaterThan(190, count(array_unique($codes)));
    }

    // ---- normalization ------------------------------------------------------

    #[DataProvider('normalizable')]
    public function test_normalize_accepts_and_canonicalises(string $raw, string $expected): void
    {
        self::assertSame($expected, PublicCode::normalize($raw));
    }

    /** @return array<string,array{string,string}> */
    public static function normalizable(): array
    {
        return [
            'already canonical' => ['7KM4QX', '7KM4QX'],
            'lowercase' => ['7km4qx', '7KM4QX'],
            'mixed case' => ['7Km4Qx', '7KM4QX'],
            'leading space' => ['  7KM4QX', '7KM4QX'],
            'trailing space' => ['7KM4QX  ', '7KM4QX'],
            'surrounding whitespace of every kind' => ["\t\n 7KM4QX \r\n", '7KM4QX'],
            'the second example' => ['b29rht', 'B29RHT'],
        ];
    }

    #[DataProvider('rejected')]
    public function test_normalize_rejects(string $label, ?string $raw): void
    {
        self::assertNull(PublicCode::normalize($raw), "[{$label}] should not normalize to a code");
    }

    /** @return array<string,array{string,?string}> */
    public static function rejected(): array
    {
        return [
            'null' => ['null', null],
            'empty' => ['empty', ''],
            'only whitespace' => ['only whitespace', '   '],
            'too short' => ['too short', '7KM4Q'],
            'too long' => ['too long', '7KM4QX9'],
            // The four excluded characters, one test each. A code containing
            // them is not repaired into a different code — it is not a code.
            'contains I' => ['contains I', '7KM4QI'],
            'contains O' => ['contains O', '7KM4QO'],
            'contains 0' => ['contains 0', '7KM4Q0'],
            'contains 1' => ['contains 1', '7KM4Q1'],
            'internal space' => ['internal space', '7KM 4QX'],
            'hyphenated' => ['hyphenated', '7KM-4Q'],
            'punctuation' => ['punctuation', '7KM4Q.'],
            'arabic digits' => ['arabic digits', '٧KM٤QX'],
            'arabic letters' => ['arabic letters', 'مكانن'],
            'sql fragment' => ['sql fragment', "' OR 1"],
            'wildcard' => ['wildcard', '7KM4Q%'],
        ];
    }

    public function test_normalization_never_removes_an_internal_character(): void
    {
        // `7KM 4QX` has six code characters and one space. Stripping the space
        // would make it resolve to `7KM4QX` — a different place, silently.
        self::assertNull(PublicCode::normalize('7KM 4QX'));
        self::assertNull(PublicCode::normalize('7KM-4QX'));
        self::assertNull(PublicCode::normalize('7K.M4QX'));
    }

    public function test_an_ambiguous_character_is_never_substituted_for_its_lookalike(): void
    {
        // Accepting `O` as `0` would reintroduce exactly the ambiguity the
        // alphabet was chosen to remove — and `0` is not in the alphabet
        // either, so there is nothing to substitute it *to*.
        self::assertNull(PublicCode::normalize('7KM4QO'));
        self::assertNull(PublicCode::normalize('7KM4Q0'));
        self::assertNull(PublicCode::normalize('IKM4QX'));
        self::assertNull(PublicCode::normalize('1KM4QX'));
    }

    // ---- isValid vs normalize ----------------------------------------------

    public function test_is_valid_asks_whether_a_value_is_already_canonical(): void
    {
        // The distinction matters: `normalize` decides what a person typed,
        // `isValid` decides whether a *stored* value is acceptable. A stored
        // lowercase code is a defect, not an input to be tidied.
        self::assertTrue(PublicCode::isValid('7KM4QX'));
        self::assertFalse(PublicCode::isValid('7km4qx'));
        self::assertFalse(PublicCode::isValid(' 7KM4QX '));
        self::assertFalse(PublicCode::isValid(null));
        self::assertSame('7KM4QX', PublicCode::normalize('7km4qx'));
    }

    // ---- from() -------------------------------------------------------------

    public function test_from_wraps_a_canonical_value(): void
    {
        self::assertSame('B29RHT', PublicCode::from('b29rht')->value);
    }

    public function test_from_throws_on_anything_that_is_not_a_code(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('invalid_public_code');

        PublicCode::from('7KM4Q0');
    }

    public function test_the_published_pattern_and_the_alphabet_agree(): void
    {
        // Two statements of the same rule, so they are checked against each
        // other rather than trusted to stay in step.
        foreach (str_split(PublicCode::ALPHABET) as $character) {
            self::assertTrue(
                PublicCode::isValid(str_repeat($character, 6)),
                "[{$character}] is in the alphabet but the pattern rejects it",
            );
        }
        foreach (['I', 'O', '0', '1', 'a', '-', ' ', '.'] as $forbidden) {
            self::assertFalse(
                PublicCode::isValid(str_repeat($forbidden, 6)),
                "[{$forbidden}] is not in the alphabet but the pattern accepts it",
            );
        }
    }
}
