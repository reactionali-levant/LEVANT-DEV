<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Services\Commands\FaultCommand;
use App\Modules\StarlinkIntake\Services\Commands\PasswordChangeCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The two short account-scoped flows collect their answers in order and never
 * enter destination routing.
 *
 * The identifier step RESOLVES rather than validates since the device-identity
 * widening: the conversation's chat has to belong to a real initiator and the
 * identifier to an account inside their scope — which is why these tests seed
 * the entity-bound fixture instead of driving the handler with a naked row.
 */
final class FaultAndPasswordCommandTest extends TestCase
{
    use RefreshDatabase;

    private const CHAT = '700100';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('starlink_intake.entity_bound.enabled', true);
        $this->seedSenderWithAccounts();
    }

    public function test_fault_collects_account_then_problem_without_destination_routing(): void
    {
        $command = app(FaultCommand::class);
        $first = $command->handleAnswer($this->conversation('ask_identifier'), '1300');
        $this->assertFalse($first->failed);
        $this->assertSame('ask_problem', $first->nextStep);
        $this->assertSame('account_number', $first->patch['identifier_type']);
        $this->assertSame('1300', $first->patch['identifier_value']);

        $second = $command->handleAnswer($this->conversation('ask_problem', $first->patch), 'لا يوجد اتصال');
        $this->assertSame('ask_priority', $second->nextStep);

        $final = $command->handleAnswer(
            $this->conversation('ask_priority', $first->patch + $second->patch),
            'urgent',
        );
        $this->assertTrue($final->finished);
        $this->assertSame('fault', $final->attributes['command']);
        $this->assertSame('1300', $final->attributes['identifier_value']);
        $this->assertSame('لا يوجد اتصال', $final->attributes['payload']['problem']);
    }

    public function test_password_change_collects_account_then_priority_without_destination_routing(): void
    {
        $command = app(PasswordChangeCommand::class);
        $first = $command->handleAnswer($this->conversation('ask_identifier'), 'M1500');
        $this->assertFalse($first->failed);
        $this->assertSame('ask_priority', $first->nextStep);
        $this->assertSame('account_number', $first->patch['identifier_type']);

        $final = $command->handleAnswer($this->conversation('ask_priority', $first->patch), 'low');
        $this->assertTrue($final->finished);
        $this->assertSame('password_change', $final->attributes['command']);
        $this->assertSame('M1500', $final->attributes['identifier_value']);
    }

    /** @param array<string,mixed> $collected */
    private function conversation(string $step, array $collected = []): IntakeConversation
    {
        return new IntakeConversation([
            'telegram_id' => self::CHAT,
            'step' => $step,
            'collected' => $collected,
        ]);
    }

    private function seedSenderWithAccounts(): void
    {
        $classification = Classification::create(['name' => 'شركة الشام']);
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => 'فرع الشمال'])->save();
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => 'مدرسة الزهور'])->save();

        $user = User::factory()->create();
        $user->forceFill([
            'role' => User::ROLE_SENDER,
            'telegram_chat_id' => self::CHAT,
            'telegram_linked_at' => now(),
        ])->save();
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id,
            'scope_key' => 'e:'.$entity->id,
            'entity_id' => $entity->id,
            'granted_at' => now(),
        ])->save();
        (new IntakeSender)->forceFill([
            'user_id' => $user->id,
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
            'telegram_id' => self::CHAT,
            'label' => 'المرسل',
            'is_active' => true,
        ])->save();

        foreach ([['1300', DeviceType::Standard], ['M1500', DeviceType::Mini]] as [$number, $type]) {
            $account = (new StarlinkAccount)->forceFill(['account_number' => $number, 'type' => 'legacy']);
            $account->forceFill([
                'device_type' => $type,
                'classification_id' => $classification->id,
                'entity_id' => $entity->id,
                'distribution_place_id' => $place->id,
                'is_active' => true,
            ])->save();
        }
    }
}
