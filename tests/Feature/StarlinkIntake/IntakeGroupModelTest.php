<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\StarlinkIntake\Models\IntakeGroup;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class IntakeGroupModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_group_stores_telegram_group_and_thread_config(): void
    {
        $group = IntakeGroup::create([
            'name' => 'مجموعة الشمال',
            'telegram_chat_id' => '-1001234567890',
            'thread_new_activation' => 10,
            'thread_fault' => 20,
            'thread_password_change' => 30,
            'thread_violations' => 40,
            'added_by_user_id' => User::factory()->create()->id,
        ]);

        $group->refresh();

        $this->assertSame('-1001234567890', $group->telegram_chat_id);
        $this->assertSame(10, $group->thread_new_activation);
        $this->assertTrue($group->is_active);
    }

    public function test_group_has_many_parties(): void
    {
        $group = IntakeGroup::create(['name' => 'مجموعة مشتركة', 'telegram_chat_id' => '-1001']);
        IntakeParty::create(['name' => 'جهة أ', 'group_id' => $group->id]);
        IntakeParty::create(['name' => 'جهة ب', 'group_id' => $group->id]);

        $this->assertSame(2, $group->parties()->count());
    }
}
