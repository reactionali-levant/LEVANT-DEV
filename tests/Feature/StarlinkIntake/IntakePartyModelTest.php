<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Models\IntakeGroup;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\TestCase;

final class IntakePartyModelTest extends TestCase
{
    use RefreshDatabase;
    use ResolvesClassificationForParty;

    public function test_party_groups_senders_under_a_supervising_operator(): void
    {
        $operator = IntakeOperator::create([
            'user_id' => User::factory()->create()->id,
            'telegram_id' => '5551212',
        ]);
        $party = IntakeParty::create(['name' => 'الجهة الفلانية', 'operator_id' => $operator->id]);

        $sender = IntakeSender::create([
            'telegram_id' => '12345',
            'label' => 'Ops Partner',
            'party_id' => $party->id,
        ]);

        $party->refresh();
        $this->assertSame($operator->id, $party->operator->id);
        $this->assertCount(1, $party->senders);
        $this->assertSame($party->id, $sender->party->id);
        $this->assertSame($operator->id, $sender->party->operator->id);
    }

    public function test_party_may_be_unassigned(): void
    {
        $party = IntakeParty::create(['name' => 'بلا مشرف']);

        $this->assertNull($party->operator_id);
        $this->assertNull($party->operator);
    }

    public function test_party_can_belong_to_group(): void
    {
        $group = IntakeGroup::create(['name' => 'مجموعة الجنوب', 'telegram_chat_id' => '-100222']);
        $party = IntakeParty::create(['name' => 'جهة الجنوب', 'group_id' => $group->id]);

        $this->assertSame($group->id, $party->group->id);
    }

    public function test_party_can_have_multiple_assigned_operators(): void
    {
        $first = IntakeOperator::create(['user_id' => User::factory()->create()->id, 'telegram_id' => '700']);
        $second = IntakeOperator::create(['user_id' => User::factory()->create()->id, 'telegram_id' => '701']);
        $party = IntakeParty::create(['name' => 'جهة مشتركة']);

        $this->assignOperators($party, [$first->id, $second->id]);

        $operatorIds = $party->operators()->pluck('intake_operators.id')->all();
        sort($operatorIds);

        $this->assertSame([$first->id, $second->id], $operatorIds);
    }

    public function test_duplicate_operator_assignment_is_rejected(): void
    {
        $operator = IntakeOperator::create(['user_id' => User::factory()->create()->id, 'telegram_id' => '700']);
        $classification = Classification::create(['name' => 'جهة']);
        $classification->operators()->attach($operator->id);

        // The index is on (operator, classification): an operator cannot serve
        // the same classification twice.
        $this->expectException(UniqueConstraintViolationException::class);
        $classification->operators()->attach($operator->id);
    }
}
