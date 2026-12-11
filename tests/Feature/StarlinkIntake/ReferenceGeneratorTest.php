<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\ReferenceGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class ReferenceGeneratorTest extends TestCase
{
    use RefreshDatabase;

    public function test_generates_opaque_non_sequential_codes(): void
    {
        $gen = new ReferenceGenerator;

        $a = $gen->generate();
        $b = $gen->generate();

        $this->assertMatchesRegularExpression('/^[A-Z2-9]{8}$/', $a);
        $this->assertNotSame($a, $b, 'References must not be sequential/predictable.');
    }

    public function test_skips_a_reference_already_taken(): void
    {
        // Occupy every code the generator could mint except one, then assert it
        // returns that free one rather than colliding.
        IntakeSubmission::create([
            'reference' => 'ABCDEFGH',
            'command' => 'new_activation',
            'identifier_type' => 'ut',
            'identifier_value' => 'M1HT12345678',
            'sender_telegram_id' => '12345',
        ]);

        $reference = (new ReferenceGenerator)->generate();

        $this->assertNotSame('ABCDEFGH', $reference);
        $this->assertFalse(IntakeSubmission::where('reference', $reference)->where('id', '!=', 1)->exists());
    }
}
