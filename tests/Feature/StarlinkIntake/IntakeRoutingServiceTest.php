<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Models\IntakeGroup;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Services\IntakeRoutingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\TestCase;

final class IntakeRoutingServiceTest extends TestCase
{
    use RefreshDatabase;
    use ResolvesClassificationForParty;

    public function test_party_with_active_group_routes_new_activation_to_group_thread(): void
    {
        config()->set('starlink_intake.chat_id', '-100env');
        config()->set('starlink_intake.threads.new_activation', '10');
        $sender = $this->senderWithGroup('-100111', ['thread_new_activation' => 101]);

        $destination = $this->routing()->destinationFor($sender->classification, 'new_activation');

        $this->assertSame('-100111', $destination?->chatId);
        $this->assertSame(101, $destination->threadId);
        $this->assertSame($sender->classification->intake_group_id, $destination->groupId);
    }

    public function test_party_with_active_group_routes_fault_to_fault_thread(): void
    {
        $sender = $this->senderWithGroup('-100222', ['thread_fault' => 202]);

        $destination = $this->routing()->destinationFor($sender->classification, 'fault');

        $this->assertSame('-100222', $destination?->chatId);
        $this->assertSame(202, $destination->threadId);
    }

    /**
     * The THREAD fallback survives the group fallback's removal, on purpose.
     *
     * A configured topic id is a topic inside the group the request already
     * belongs to; it never picks the chat. Only the GROUP fallback was wrong.
     */
    public function test_null_group_thread_falls_back_to_configured_thread_but_keeps_group_chat(): void
    {
        config()->set('starlink_intake.threads.fault', '55');
        $sender = $this->senderWithGroup('-100333');

        $destination = $this->routing()->destinationFor($sender->classification, 'fault');

        $this->assertSame('-100333', $destination?->chatId);
        $this->assertSame(55, $destination->threadId);
    }

    /*
     * The three tests below asserted `env_fallback` until 2026-09-25: a
     * Classification without a usable group had its requests forwarded to the
     * group named by STARLINK_INTAKE_CHAT_ID. The owner retired that — a request
     * goes to its own Classification's group or to none — so each case now
     * asserts NO destination, with the old variable still populated to prove it
     * is not being read.
     */
    public function test_classification_without_group_has_no_destination_even_with_the_old_env_set(): void
    {
        config()->set('starlink_intake.chat_id', '-100env');
        config()->set('starlink_intake.threads.password_change', '77');
        $party = IntakeParty::create(['name' => 'جهة']);
        $sender = IntakeSender::create(['telegram_id' => '500', 'label' => 'P', 'classification_id' => $this->classificationFor($party)]);

        $this->assertNull($this->routing()->destinationFor($sender->classification, 'password_change'));
    }

    public function test_inactive_group_has_no_destination(): void
    {
        config()->set('starlink_intake.chat_id', '-100env');
        config()->set('starlink_intake.threads.new_activation', '88');
        $sender = $this->senderWithGroup('-100444', ['thread_new_activation' => 404, 'is_active' => false]);

        $this->assertNull($this->routing()->destinationFor($sender->classification, 'new_activation'));
        $this->assertNull($this->routing()->routableGroupFor($sender->classification));
    }

    public function test_malformed_group_chat_id_has_no_destination(): void
    {
        config()->set('starlink_intake.chat_id', '-100env');
        config()->set('starlink_intake.threads.new_activation', '89');
        $sender = $this->senderWithGroup('not-a-chat', ['thread_new_activation' => 405]);

        $this->assertNull($this->routing()->destinationFor($sender->classification, 'new_activation'));
        $this->assertNull($this->routing()->routableGroupFor($sender->classification));
    }

    public function test_empty_group_chat_id_has_no_destination(): void
    {
        config()->set('starlink_intake.chat_id', '-100env');
        $sender = $this->senderWithGroup('', ['thread_fault' => 406]);

        $this->assertNull($this->routing()->destinationFor($sender->classification, 'fault'));
    }

    public function test_no_classification_has_no_destination(): void
    {
        config()->set('starlink_intake.chat_id', '-100env');

        $this->assertNull($this->routing()->destinationFor(null, 'fault'));
    }

    public function test_two_parties_can_share_same_group_and_route_correctly(): void
    {
        $group = IntakeGroup::create(['name' => 'مشتركة', 'telegram_chat_id' => '-100333444', 'thread_fault' => 9]);
        $first = $this->senderForParty(IntakeParty::create(['name' => 'أ', 'group_id' => $group->id]), '501');
        $second = $this->senderForParty(IntakeParty::create(['name' => 'ب', 'group_id' => $group->id]), '502');

        $this->assertSame('-100333444', $this->routing()->destinationFor($first->classification, 'fault')?->chatId);
        $this->assertSame('-100333444', $this->routing()->destinationFor($second->classification, 'fault')?->chatId);
    }

    public function test_two_parties_with_different_groups_route_to_different_groups(): void
    {
        $first = $this->senderWithGroup('-100501');
        $second = $this->senderWithGroup('-100502', [], '502');

        $this->assertSame('-100501', $this->routing()->destinationFor($first->classification, 'fault')?->chatId);
        $this->assertSame('-100502', $this->routing()->destinationFor($second->classification, 'fault')?->chatId);
    }

    public function test_operator_resolution_returns_active_assigned_operators_in_order(): void
    {
        $active = $this->operator('700');
        $inactive = $this->operator('701', active: false);
        $second = $this->operator('702');
        $party = IntakeParty::create(['name' => 'جهة']);
        $this->assignOperators($party, [$active->id, $inactive->id, $second->id]);
        $classification = Classification::findOrFail($this->classificationFor($party));

        $operators = $this->routing()->operatorsFor($classification);

        $this->assertSame([$active->id, $second->id], $operators->pluck('id')->all());
        // Two eligible Operators: no automatic owner — the request waits to be
        // claimed (2026-10-22). It used to be the first of them.
        $this->assertNull($this->routing()->autoOwnerFor($classification));

        // One left eligible: that one owns it without a claim.
        $second->forceFill(['is_active' => false])->save();
        $classification->unsetRelation('operators');
        $this->assertSame($active->id, $this->routing()->autoOwnerFor($classification)?->id);
    }

    public function test_a_classification_with_no_assignment_has_no_operator(): void
    {
        // No per-classification fallback operator exists. The intake party had
        // one column for that; migration 000006 turned every such value into a
        // real pivot assignment, so an empty pivot genuinely means unassigned.
        $classification = Classification::create(['name' => 'جهة']);

        $this->assertTrue($this->routing()->operatorsFor($classification)->isEmpty());
        $this->assertNull($this->routing()->autoOwnerFor($classification));
    }

    private function routing(): IntakeRoutingService
    {
        return app(IntakeRoutingService::class);
    }

    /** @param array<string,mixed> $groupOverrides */
    private function senderWithGroup(string $chatId, array $groupOverrides = [], string $senderId = '500'): IntakeSender
    {
        $group = IntakeGroup::create(array_merge(['name' => 'مجموعة', 'telegram_chat_id' => $chatId], $groupOverrides));
        // A distinct name per call: two parties with the same name map to one
        // classification, which would make "two classifications" a fiction.
        $party = IntakeParty::create(['name' => 'جهة '.$chatId, 'group_id' => $group->id]);

        return $this->senderForParty($party, $senderId);
    }

    private function senderForParty(IntakeParty $party, string $senderId): IntakeSender
    {
        return IntakeSender::create(['telegram_id' => $senderId, 'label' => 'P'.$senderId, 'classification_id' => $this->classificationFor($party)]);
    }

    private function operator(string $telegramId, bool $active = true): IntakeOperator
    {
        return IntakeOperator::create([
            'user_id' => User::factory()->create()->id,
            'telegram_id' => $telegramId,
            'is_active' => $active,
        ]);
    }
}
