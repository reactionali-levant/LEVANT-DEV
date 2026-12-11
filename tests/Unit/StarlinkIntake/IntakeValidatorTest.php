<?php

declare(strict_types=1);

namespace Tests\Unit\StarlinkIntake;

use App\Modules\StarlinkIntake\Services\IntakeValidator;
use InvalidArgumentException;
use Tests\TestCase;

final class IntakeValidatorTest extends TestCase
{
    private function v(): IntakeValidator
    {
        return new IntakeValidator((array) config('starlink_intake.validation'));
    }

    /**
     * Activation V2: the identifier IS the serial, in the two families the
     * estate holds. This test used to pin the opposite boundary — a UT was
     * accepted and classified — and was restated when UT/KIT stopped being
     * activation identifiers. UTs remain valid *device references* for the
     * fault and password flows (`validateDeviceRef`, below, unchanged).
     */
    public function test_accepts_only_the_estate_serial_families_and_normalizes(): void
    {
        // With the device type each family is — derived, since the wizard no
        // longer asks for it (owner, 2026-10-14).
        $this->assertSame(['type' => 'serial', 'value' => 'M1HT12345678', 'device_type' => 'mini'], $this->v()->validateIdentifier(' m1ht12345678 '));
        $this->assertSame(['type' => 'serial', 'value' => '4PBA059189104K8', 'device_type' => 'standard'], $this->v()->validateIdentifier('4pba059189104k8'));
    }

    public function test_a_ut_is_no_longer_an_activation_identifier(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_identifier');
        $this->v()->validateIdentifier('ut00508d06-01c9851c-18cf9437');
    }

    public function test_a_kit_is_not_an_activation_identifier(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_identifier');
        $this->v()->validateIdentifier('KIT301846868');
    }

    public function test_the_old_loose_serial_shapes_are_refused(): void
    {
        // `M12AB34` passed the old `^[M4][A-Z0-9]{5,}$` rule; the estate
        // grammar has a digit block and fixed lengths, and this is not one.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_identifier');
        $this->v()->validateIdentifier('M12AB34');
    }

    public function test_rejects_bad_identifier(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_identifier');
        $this->v()->validateIdentifier('hello world');
    }

    public function test_name_accepts_arabic_and_english_and_trims(): void
    {
        $this->assertSame('Ahmad Ali', $this->v()->validateName('  Ahmad Ali '));
        $this->assertSame('أحمد علي', $this->v()->validateName('أحمد علي'));
    }

    public function test_name_rejects_digits_and_too_short(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_name');
        $this->v()->validateName('Ahmad123');
    }

    public function test_customer_party_accepts_text_and_compacts_spaces(): void
    {
        $this->assertSame('جهة الاختبار', $this->v()->validateCustomerParty("  جهة\nالاختبار  "));
    }

    public function test_customer_party_rejects_empty(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_customer_party');
        $this->v()->validateCustomerParty('   ');
    }

    public function test_type_normalizes_arabic_and_english(): void
    {
        $this->assertSame('mini', $this->v()->normalizeType('ميني'));
        $this->assertSame('mini', $this->v()->normalizeType('Mini'));
        $this->assertSame('standard', $this->v()->normalizeType('ستاندارد'));
        $this->assertSame('standard', $this->v()->normalizeType('standard'));
    }

    public function test_type_rejects_unknown(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_type');
        $this->v()->normalizeType('large');
    }

    /**
     * `validateDeviceRef()` (the loose device-token acceptor) is gone: the
     * account-scoped flows resolve any stored identifier — account number,
     * Serial, UT, KIT, ACC — through `AccountIdentifierResolver`, which is a
     * different rule (exact match against the estate, inside scope) rather
     * than a looser spelling of this one. Its boundary now lives in
     * `AccountIdentifierResolverTest` and `DeviceIdentifierIntakeTest`.
     */
    public function test_the_loose_device_ref_acceptor_stays_deleted(): void
    {
        $this->assertFalse(
            method_exists(IntakeValidator::class, 'validateDeviceRef'),
            'validateDeviceRef() came back — the resolver owns device identification now',
        );
    }

    public function test_problem_accepts_text_and_rejects_empty(): void
    {
        $this->assertSame('الجهاز لا يعمل', $this->v()->validateProblem('  الجهاز لا يعمل '));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_problem');
        $this->v()->validateProblem('   ');
    }
}
