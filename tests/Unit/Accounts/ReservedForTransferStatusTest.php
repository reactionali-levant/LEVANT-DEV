<?php

declare(strict_types=1);

namespace Tests\Unit\Accounts;

use App\Modules\Accounts\Enums\ServiceStatus;
use PHPUnit\Framework\TestCase;

/**
 * `محجوز للنقل` — a live operational status, and deliberately not an activatable one.
 *
 * ## Why it had to exist
 *
 * The word is already in use by the business. Smart Import refused every row
 * carrying it and reported an unknown reason, which is the worst shape a
 * refusal can take: the operator is told the row failed and not told what to
 * type instead. The vocabulary is the one authority every surface reads, so the
 * fix belongs in the enum rather than in an importer.
 *
 * ## The risk this file exists to pin down
 *
 * Adding a case to an enum is the kind of change that widens something nobody
 * intended. Here the thing that must NOT widen is activation eligibility: a
 * device held because it is being moved is spoken for, and drawing it from the
 * ready pool would hand one device to two places.
 *
 * It is safe today because both activation paths name their statuses
 * individually — `ActivationSerialResolver` compares against
 * `NotYetActivated`, and `ActivationInventoryReadinessService` queries
 * `WHERE service_status = 'جاهز للتفعيل'` — rather than accepting any enum
 * member. That is a property of how those two are written, not a guarantee of
 * the enum, so it is asserted here where a future refactor toward
 * "any approved status may activate" would fail.
 */
final class ReservedForTransferStatusTest extends TestCase
{
    public function test_it_is_part_of_the_canonical_vocabulary(): void
    {
        $this->assertContains('محجوز للنقل', ServiceStatus::values());
        $this->assertTrue(ServiceStatus::isApproved('محجوز للنقل'));
        $this->assertSame('محجوز للنقل', ServiceStatus::canonical('محجوز للنقل'));
    }

    public function test_surrounding_whitespace_and_decoration_still_canonicalise(): void
    {
        // The same normalisation every other status gets: a value pasted out of
        // a workbook carries bidi marks and stray spaces and is still the word.
        $this->assertSame('محجوز للنقل', ServiceStatus::canonical('  محجوز للنقل  '));
        $this->assertSame('محجوز للنقل', ServiceStatus::canonical("محجوز\u{00A0}للنقل"));
    }

    public function test_it_is_not_the_retired_reserved_word(): void
    {
        /*
         * `محجوز` was an abandoned inventory-intent rollout and survives only as
         * legacy data. The new status merely starts with the same word, and
         * `isReservedIntent()` compares the whole normalised string — so the two
         * cannot be confused for one another in either direction.
         */
        $this->assertFalse(ServiceStatus::isReservedIntent('محجوز للنقل'));
        $this->assertTrue(ServiceStatus::isReservedIntent('محجوز'));
        $this->assertNull(ServiceStatus::canonical('محجوز'), 'the retired word must stay outside the vocabulary');
    }

    public function test_it_is_not_activation_eligible(): void
    {
        $status = ServiceStatus::match('محجوز للنقل');

        $this->assertNotSame(ServiceStatus::ReadyForActivation, $status);
        $this->assertNotSame(ServiceStatus::NotYetActivated, $status);
        $this->assertSame(ServiceStatus::ReservedForTransfer, $status);
    }

    /**
     * The structural half of the rule above.
     *
     * Asserted by reading the two activation files rather than by exercising a
     * workflow, because the defect to catch is a REFACTOR — somebody replacing
     * a named comparison with "is this an approved status". A behavioural test
     * would keep passing right up until that refactor and then start letting a
     * reserved device be activated.
     */
    public function test_the_activation_paths_name_their_statuses_individually(): void
    {
        // dirname rather than base_path(): this is a plain unit test and does
        // not boot the framework, which is the point — the assertion is about
        // the source text, not about a running application.
        $root = dirname(__DIR__, 3);
        $resolver = (string) file_get_contents($root.'/app/Modules/StarlinkIntake/Services/ActivationSerialResolver.php');
        $readiness = (string) file_get_contents($root.'/app/Modules/StarlinkIntake/Services/ActivationInventoryReadinessService.php');

        $this->assertStringContainsString('ServiceStatus::NotYetActivated', $resolver);
        $this->assertStringContainsString('ServiceStatus::ReadyForActivation', $readiness);

        foreach (['isApproved', 'ServiceStatus::values()', 'ServiceStatus::cases()'] as $widening) {
            $this->assertStringNotContainsString(
                $widening,
                $resolver,
                'activation eligibility must not be decided by enum membership',
            );
            $this->assertStringNotContainsString(
                $widening,
                $readiness,
                'pool membership must not be decided by enum membership',
            );
        }
    }
}
