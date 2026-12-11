<?php

declare(strict_types=1);

namespace Tests\Unit\Accounts;

use App\Modules\Accounts\Enums\ServiceStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The canonical vocabulary, and the one canonicalizer everything shares.
 *
 * Activation V2 makes `service_status` the business source of truth for
 * activation eligibility, so the vocabulary shrank to the owner's approved
 * list and
 * gained a deliberate, closed normalisation step: trim, whitespace collapse,
 * Unicode NFC, tatweel/diacritic stripping, and an explicit alias table for
 * known harmless spelling variants (the hamza-less `ايقاف مؤقت` production
 * has carried since before the vocabulary existed).
 *
 * This REPLACES the earlier rule that a missing hamza is a different value —
 * the owner decided the variant is the same status and should canonicalise on
 * new writes. What did NOT change: unknown words are still refused, never
 * guessed. The alias table is closed; there is no distance matching.
 */
final class ServiceStatusCanonicalizationTest extends TestCase
{
    public function test_the_vocabulary_is_the_canonical_six_in_the_owners_order(): void
    {
        $this->assertSame([
            'إيقاف مؤقت',
            'جاهز للتفعيل',
            'غير مفعل بعد',
            'فعال',
            'محظور',
            'مفعل من قبل الجهة',
            // Added as a live operational status. It is NOT activation-eligible:
            // the activation paths name their statuses individually rather than
            // accepting any enum member, and `ServiceStatusNotActivatableTest`
            // is the assertion that keeps it that way.
            'محجوز للنقل',
        ], ServiceStatus::values());
    }

    /** @return array<string, array{string, ServiceStatus}> */
    public static function canonicalises(): array
    {
        return [
            'ready for activation, exact' => ['جاهز للتفعيل', ServiceStatus::ReadyForActivation],
            'not yet activated, exact' => ['غير مفعل بعد', ServiceStatus::NotYetActivated],
            'hamza-less suspended alias' => ['ايقاف مؤقت', ServiceStatus::Suspended],
            'surrounding whitespace' => ['  فعال  ', ServiceStatus::Active],
            'internal whitespace collapses' => ["غير  مفعل \u{00A0}بعد", ServiceStatus::NotYetActivated],
            // NFD splits إ into a bare alef + combining hamza-below; some
            // clients send exactly that. Written with escapes so the file
            // itself stays composed.
            'decomposed unicode recomposes' => ["\u{0627}\u{0655}يقاف مؤقت", ServiceStatus::Suspended],
            'tatweel is stripped' => ['فعـال', ServiceStatus::Active],
            'a haraka is stripped' => ['فَعال', ServiceStatus::Active],
            'alias with surrounding noise' => ["\u{200F} ايقاف  مؤقت ", ServiceStatus::Suspended],
        ];
    }

    #[DataProvider('canonicalises')]
    public function test_a_harmless_variant_canonicalises(string $raw, ServiceStatus $expected): void
    {
        $this->assertSame($expected, ServiceStatus::match($raw));
    }

    /** @return array<string, array{?string}> */
    public static function refuses(): array
    {
        return [
            // The two retired statuses are legacy data now, not vocabulary.
            'reserved is no longer approved' => ['محجوز'],
            'inactive is no longer approved' => ['غير فعال'],
            'legacy free text' => ['عطل كهرباء'],
            // The control that proves aliasing did not become guessing: one
            // letter away from an approved value must still be refused.
            'a near-miss of a canonical value' => ['فعالة'],
            'empty' => [''],
            'whitespace only' => ['   '],
            'null' => [null],
        ];
    }

    #[DataProvider('refuses')]
    public function test_anything_outside_the_vocabulary_is_refused(?string $raw): void
    {
        $this->assertNull(ServiceStatus::match($raw));
        $this->assertFalse(ServiceStatus::isApproved($raw));
    }

    public function test_canonical_answers_the_stored_form_for_variants_and_null_for_strangers(): void
    {
        $this->assertSame('إيقاف مؤقت', ServiceStatus::canonical('ايقاف مؤقت'));
        $this->assertSame('جاهز للتفعيل', ServiceStatus::canonical(' جاهز  للتفعيل '));
        $this->assertNull(ServiceStatus::canonical('محجوز'));
        $this->assertNull(ServiceStatus::canonical(null));
    }

    public function test_the_two_eligibility_statuses_are_named_constants(): void
    {
        // The resolver and Smart Import read these rather than repeating the
        // Arabic literal; a respelled constant would fail here first.
        $this->assertSame('جاهز للتفعيل', ServiceStatus::ReadyForActivation->value);
        $this->assertSame('غير مفعل بعد', ServiceStatus::NotYetActivated->value);
    }
}
