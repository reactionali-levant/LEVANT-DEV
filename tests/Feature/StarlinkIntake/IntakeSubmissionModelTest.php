<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\TestCase;

final class IntakeSubmissionModelTest extends TestCase
{
    use RefreshDatabase;
    use ResolvesClassificationForParty;

    public function test_defaults_to_pending_status(): void
    {
        $s = IntakeSubmission::create([
            'command' => 'new_activation',
            'identifier_type' => 'serial',
            'identifier_value' => 'M1HT12345678',
            'holder_name' => 'Ahmad Ali',
            'customer_party' => 'جهة الاختبار',
            'device_type' => 'mini',
            'sender_telegram_id' => '12345',
            'sender_label' => 'Ops Partner',
        ]);

        $s->refresh();
        $this->assertSame('pending', $s->status);
        $this->assertSame('جهة الاختبار', $s->customer_party);
        $this->assertNull($s->note);
    }

    public function test_carries_reference_and_owner_operator(): void
    {
        $operator = IntakeOperator::create([
            'user_id' => User::factory()->create()->id,
            'telegram_id' => '777',
        ]);

        $s = IntakeSubmission::create([
            'reference' => 'PQRSTUVW',
            'command' => 'new_activation',
            'identifier_type' => 'serial',
            'identifier_value' => 'M1HT12345678',
            'sender_telegram_id' => '12345',
            'owner_operator_id' => $operator->id,
        ]);

        $s->refresh();
        $this->assertSame('PQRSTUVW', $s->reference);
        $this->assertSame($operator->id, $s->ownerOperator->id);
    }

    public function test_carries_its_classification(): void
    {
        $classification = Classification::create(['name' => 'جهة الاختبار']);

        $s = IntakeSubmission::create([
            'command' => 'fault',
            'identifier_type' => 'device',
            'identifier_value' => 'M500',
            'sender_telegram_id' => '12345',
            'classification_id' => $classification->id,
        ]);

        $this->assertSame($classification->id, $s->classification->id);
    }
}
