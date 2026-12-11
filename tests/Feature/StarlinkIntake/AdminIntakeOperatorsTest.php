<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class AdminIntakeOperatorsTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithFreshAdmin;

    /** Only the user is named; the row copies the chat that user holds (2026-10-17). */
    public function test_admin_can_create_operator_and_it_is_audited(): void
    {
        $this->freshAdmin();
        $target = User::factory()->create(['telegram_chat_id' => '90001']);

        $this->postJson('/api/platform/admin/intake/operators', ['user_id' => $target->id])
            ->assertCreated()
            ->assertJsonPath('operator.user_id', $target->id)
            ->assertJsonPath('operator.telegram_id', '90001')
            ->assertJsonPath('operator.telegram_state', 'linked')
            // No relay group yet: it is set afterwards, on the Operators page.
            ->assertJsonPath('operator.relay_chat_id', null);

        $this->assertDatabaseHas('intake_operators', ['user_id' => $target->id, 'telegram_id' => '90001']);
        $this->assertDatabaseHas('audit_events', [
            'module' => 'starlink-intake', 'action' => 'intake.operator.added',
        ]);
    }

    public function test_same_user_cannot_be_operator_twice(): void
    {
        $this->freshAdmin();
        $target = User::factory()->create(['telegram_chat_id' => '90001']);
        IntakeOperator::create(['user_id' => $target->id, 'telegram_id' => '90001']);

        $this->postJson('/api/platform/admin/intake/operators', ['user_id' => $target->id])
            ->assertStatus(422)->assertJsonPath('code', 'intake_operator_exists');
        $this->assertSame(1, IntakeOperator::query()->count());
    }

    /**
     * Was: a typed `telegram_id` another Operator held was
     * `intake_operator_telegram_taken`. Nothing is typed now; a chat another
     * identity still answers to — a row that drifted onto it, or one with no
     * user — is the same `intake_chat_in_use` the Users page answers.
     */
    public function test_a_chat_another_operator_still_answers_to_is_refused(): void
    {
        $this->freshAdmin();
        IntakeOperator::create(['user_id' => User::factory()->create()->id, 'telegram_id' => '90001']);
        $target = User::factory()->create(['telegram_chat_id' => '90001']);

        $this->postJson('/api/platform/admin/intake/operators', ['user_id' => $target->id])
            ->assertStatus(409)->assertJsonPath('code', 'intake_chat_in_use');
        $this->assertSame(1, IntakeOperator::query()->count());
    }

    /** Nobody to put on duty: refused like an id that is nobody, and nothing is written. */
    public function test_a_disabled_or_deleted_user_is_not_made_an_operator(): void
    {
        $this->freshAdmin();
        $disabled = User::factory()->create(['telegram_chat_id' => '90003', 'disabled_at' => now()]);
        $deleted = User::factory()->create(['telegram_chat_id' => '90004']);
        $deleted->forceFill(['deleted_at' => now(), 'disabled_at' => now()])->save();

        foreach ([$disabled, $deleted] as $user) {
            $this->postJson('/api/platform/admin/intake/operators', ['user_id' => $user->id])
                ->assertStatus(422)->assertJsonPath('code', 'validation_error')->assertJsonValidationErrors('user_id');
        }
        $this->assertSame(0, IntakeOperator::query()->count());
    }

    /**
     * The page shows each Operator's Telegram read-only, and says when the
     * bot cannot reach them: no chat on the user, or a row left on another
     * chat from before the rows followed their user.
     */
    public function test_each_operator_says_where_its_telegram_stands(): void
    {
        $this->freshAdmin();
        $linked = IntakeOperator::create(['user_id' => User::factory()->create(['telegram_chat_id' => '90011'])->id, 'telegram_id' => '90011', 'relay_chat_id' => '-100500', 'relay_chat_title' => 'دعم', 'relay_enabled' => true]);
        $unlinkedUser = User::factory()->create();
        $unlinked = IntakeOperator::create(['user_id' => $unlinkedUser->id, 'telegram_id' => 'pending:'.$unlinkedUser->id]);
        $drifted = IntakeOperator::create(['user_id' => User::factory()->create(['telegram_chat_id' => '90013'])->id, 'telegram_id' => '90012']);

        $rows = collect($this->getJson('/api/platform/admin/intake/operators')->assertOk()->json('operators'))->keyBy('id');

        $this->assertSame(['90011', 'linked'], [$rows[$linked->id]['telegram_id'], $rows[$linked->id]['telegram_state']]);
        $this->assertSame([null, 'unlinked'], [$rows[$unlinked->id]['telegram_id'], $rows[$unlinked->id]['telegram_state']]);
        $this->assertSame(['90012', 'drifted'], [$rows[$drifted->id]['telegram_id'], $rows[$drifted->id]['telegram_state']]);
        // The Operator's own chat and their relay group are different fields:
        // where the bot talks to the person, and where they handle their
        // Classifications' conversations (restored 2026-10-22).
        $this->assertSame(['90011', '-100500', 'دعم', true], [
            $rows[$linked->id]['telegram_id'], $rows[$linked->id]['relay_chat_id'],
            $rows[$linked->id]['relay_chat_title'], $rows[$linked->id]['relay_enabled'],
        ]);
        $this->assertNull($rows[$unlinked->id]['relay_chat_id']);
    }

    public function test_can_deactivate_and_delete_operator(): void
    {
        $this->freshAdmin();
        $op = IntakeOperator::create(['user_id' => User::factory()->create(['telegram_chat_id' => '90001'])->id, 'telegram_id' => '90001']);

        $this->patchJson("/api/platform/admin/intake/operators/{$op->id}", ['is_active' => false])
            ->assertOk()->assertJsonPath('operator.is_active', false);

        $this->deleteJson("/api/platform/admin/intake/operators/{$op->id}")->assertOk();
        $this->assertDatabaseMissing('intake_operators', ['id' => $op->id]);
    }

    public function test_non_admin_cannot_list_operators(): void
    {
        $this->freshEmployee();
        $this->getJson('/api/platform/admin/intake/operators')->assertStatus(403);
    }
}
