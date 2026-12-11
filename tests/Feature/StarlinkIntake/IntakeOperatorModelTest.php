<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class IntakeOperatorModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_links_to_user_and_supervises_parties(): void
    {
        $user = User::factory()->create();

        $operator = IntakeOperator::create([
            'user_id' => $user->id,
            'telegram_id' => '987654',
            'is_active' => true,
        ]);

        IntakeParty::create(['name' => 'الجهة الأولى', 'operator_id' => $operator->id]);
        IntakeParty::create(['name' => 'الجهة الثانية', 'operator_id' => $operator->id]);

        $operator->refresh();
        $this->assertTrue($operator->is_active);
        $this->assertSame($user->id, $operator->user->id);
        $this->assertCount(2, $operator->parties);
    }

    public function test_operator_can_be_assigned_to_multiple_classifications_through_pivot(): void
    {
        $operator = IntakeOperator::create([
            'user_id' => User::factory()->create()->id,
            'telegram_id' => '987655',
        ]);
        $first = Classification::create(['name' => 'جهة أ']);
        $second = Classification::create(['name' => 'جهة ب']);

        $operator->assignedClassifications()->attach([$first->id, $second->id]);

        $ids = $operator->assignedClassifications()->pluck('classifications.id')->all();
        sort($ids);

        $this->assertSame([$first->id, $second->id], $ids);
    }
}
