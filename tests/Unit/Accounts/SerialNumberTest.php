<?php

declare(strict_types=1);

namespace Tests\Unit\Accounts;

use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\ValueObjects\SerialNumber;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The serial grammar the owner confirmed for the current estate:
 *
 *     ^(?:4PBA|M1HT)\d{8}(?:[A-Z0-9]{3})?$ | ^M1FV\d{8}[A-Z0-9]{3}$
 *
 * after trimming surrounding whitespace and uppercasing Latin letters. This is
 * the business validator for the device families LEVANT actually holds — not a
 * claim about Starlink serial formats globally — so the families live in one
 * place. The exact M1FV family is a Mini; no other unknown M-prefix is
 * accepted or inferred by its first letter.
 *
 * M1FV's suffix was letters only, read off one label (`…TRK`); a real label
 * ending `…D9D` was refused as invalid (2026-11-14). It is letters-or-digits
 * like the other families', and still required.
 *
 * KIT and UT identifiers must fail by construction: activation identity is the
 * serial and nothing else.
 */
final class SerialNumberTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function validSerials(): array
    {
        return [
            'M1HT twelve characters' => ['M1HT12345678', 'M1HT12345678'],
            'M1HT fifteen characters' => ['M1HT12345678KJ7', 'M1HT12345678KJ7'],
            '4PBA twelve characters' => ['4PBA00418279', '4PBA00418279'],
            '4PBA fifteen characters' => ['4PBA059189104K8', '4PBA059189104K8'],
            'M1FV fifteen characters' => ['m1fv01061750trk', 'M1FV01061750TRK'],
            'M1FV with a digit in its suffix (the refused label shape)' => ['m1fv00012345d9d', 'M1FV00012345D9D'],
            'M1FV with digits in its suffix, as the other families allow' => ['M1FV12345678A12', 'M1FV12345678A12'],
            'lowercase input is uppercased' => ['m1ht12345678', 'M1HT12345678'],
            'lowercase suffix is uppercased' => ['4PBA05918910xk2', '4PBA05918910XK2'],
            'surrounding spaces are trimmed' => ['  4PBA05918910  ', '4PBA05918910'],
            'surrounding tabs and newlines are trimmed' => ["\t M1HT00000014 \n", 'M1HT00000014'],
            'surrounding no-break space is trimmed' => ["\u{00A0}4PBA05918910\u{00A0}", '4PBA05918910'],
            'surrounding directional marks are trimmed' => ["\u{200F}M1HT12345678\u{200E}", 'M1HT12345678'],
        ];
    }

    #[DataProvider('validSerials')]
    public function test_a_valid_serial_normalises(string $raw, string $expected): void
    {
        $this->assertSame($expected, SerialNumber::from($raw)->value);
    }

    /** @return array<string, array{string}> */
    public static function invalidSerials(): array
    {
        return [
            'a KIT identifier' => ['KIT301846868'],
            'a UT identifier' => ['ut00508d06-01c9851c-18cf9437'],
            'an unknown 4-prefix family' => ['4PBB12345678'],
            'an unknown M-prefix family' => ['M2HT12345678'],
            'the old permissive shape the estate never had' => ['M500'],
            'eleven characters' => ['4PBA1234567'],
            'thirteen characters' => ['4PBA123456789'],
            'a two-character suffix' => ['4PBA12345678AB'],
            'a four-character suffix' => ['4PBA12345678ABCD'],
            // Still required for M1FV: every label seen carries it.
            'M1FV missing its three-character suffix' => ['M1FV12345678'],
            'M1FV with a short suffix' => ['M1FV12345678AB'],
            'M1FV with a four-character suffix' => ['M1FV12345678ABCD'],
            'M1FV with a symbol in its suffix' => ['M1FV12345678D-D'],
            'a letter inside the digit block' => ['4PBA1234S678'],
            'a dash inside the suffix' => ['4PBA12345678A-1'],
            'arabic-indic digits' => ['4PBA١٢٣٤٥٦٧٨'],
            'internal whitespace' => ['4PBA 12345678'],
            'empty' => [''],
            'whitespace only' => ['   '],
        ];
    }

    #[DataProvider('invalidSerials')]
    public function test_an_invalid_serial_is_refused(string $raw): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_serial_number');

        SerialNumber::from($raw);
    }

    public function test_try_from_answers_null_instead_of_throwing(): void
    {
        $this->assertNull(SerialNumber::tryFrom('KIT301846868'));
        $this->assertNull(SerialNumber::tryFrom(null));
        $this->assertSame('M1HT12345678', SerialNumber::tryFrom('m1ht12345678')?->value);
    }

    /**
     * The lookup key for values that may predate the grammar.
     *
     * Import and database lookups need "the same trim and case rules, without
     * the shape veto": a historic serial that does not fit today's families
     * must still be findable, and refusing to normalise it would make the
     * stored value and the typed value miss each other.
     */
    public function test_normalize_applies_the_same_case_and_trim_rules_without_validating(): void
    {
        $this->assertSame('M1HT12345678', SerialNumber::normalize(' m1ht12345678 '));
        $this->assertSame('OLDSTYLE99', SerialNumber::normalize('oldstyle99'));
        $this->assertSame('', SerialNumber::normalize("  \u{00A0}"));
    }

    // ---- the device type is the serial's -----------------------------------------

    /** @return array<string,array{0:string,1:DeviceType}> */
    public static function typedSerials(): array
    {
        return [
            'M1HT is a Mini' => ['M1HT12345678', DeviceType::Mini],
            'M1HT with a batch suffix' => ['M1HT12345678AB9', DeviceType::Mini],
            'M1FV is a Mini' => ['M1FV01061750TRK', DeviceType::Mini],
            'M1FV with a digit in its suffix is a Mini' => ['M1FV00012345D9D', DeviceType::Mini],
            '4PBA is a Standard' => ['4PBA00012345', DeviceType::Standard],
            '4PBA with a batch suffix' => ['4PBA059189104K8', DeviceType::Standard],
            'normalised first, then typed' => [" m1ht12345678 \u{200F}", DeviceType::Mini],
        ];
    }

    /**
     * The New Activation wizard no longer asks Mini or Standard (owner,
     * 2026-10-14): the validated serial's exact family says it.
     */
    #[DataProvider('typedSerials')]
    public function test_a_valid_serial_names_its_device_type(string $raw, DeviceType $expected): void
    {
        $this->assertSame($expected, SerialNumber::from($raw)->deviceType());
    }

    public function test_every_accepted_family_has_an_exact_device_type_mapping(): void
    {
        foreach (['4PBA12345678', 'M1HT12345678', 'M1FV12345678ABC'] as $serial) {
            $this->assertInstanceOf(DeviceType::class, SerialNumber::from($serial)->deviceType());
        }
    }

    /** The examples people are shown are real serials of their own family. */
    public function test_every_family_has_one_valid_example_and_nothing_else_does(): void
    {
        $this->assertSame(SerialNumber::FAMILIES, array_keys(SerialNumber::EXAMPLES));
        foreach (SerialNumber::EXAMPLES as $family => $example) {
            $this->assertSame($example, SerialNumber::from($example)->value);
            $this->assertStringStartsWith($family, $example);
        }
        $this->assertSame([false, false, true], array_map(SerialNumber::suffixRequired(...), SerialNumber::FAMILIES));
    }

    /**
     * A first letter is not a family.
     *
     * Each of these starts like one of the supported families — an `M` or a `4`, even the
     * first three characters of a family — and none is a serial, so none can
     * be typed. `ProviderDeviceType::fromDishSerial()`, which reads Starlink's
     * dish serials, calls anything starting with `M` a Mini; the activation
     * path never asks it.
     *
     * @return array<string,array{0:string}>
     */
    public static function lookalikes(): array
    {
        return [
            'M and digits' => ['M12345678901'],
            'M1H and digits' => ['M1H123456789'],
            'M1HX' => ['M1HX12345678'],
            'M2FV' => ['M2FV12345678ABC'],
            '4 and digits' => ['412345678901'],
            '4PB and digits' => ['4PB123456789'],
            '4PBX' => ['4PBX12345678'],
            'a family with seven digits' => ['M1HT1234567'],
            'a family with a two-character suffix' => ['4PBA12345678AB'],
        ];
    }

    #[DataProvider('lookalikes')]
    public function test_a_lookalike_is_refused_before_any_type_is_read(string $raw): void
    {
        $this->assertNull(SerialNumber::tryFrom($raw), "{$raw} passed the grammar");
    }
}
