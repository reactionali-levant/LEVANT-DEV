<?php

declare(strict_types=1);

namespace Tests\Feature\Concerns;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Models\IntakeGroup;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use Illuminate\Support\Facades\DB;

/**
 * Gives a test fixture the classification its intake party maps to.
 *
 * After the consolidation, `classification_id` is what the application reads —
 * senders, supervisors, submissions, jobs and the allocation queue all key on
 * it. Fixtures that only set a party would build a shape production no longer
 * has, so they call this to get the same one-to-one mapping the data migration
 * produces.
 */
trait ResolvesClassificationForParty
{
    /**
     * The classification for this party, created and configured on first use.
     *
     * The classification also inherits the party's Telegram group, so a fixture
     * that set `group_id` on a party ends up with routing that works without
     * every test having to know where the group column moved to.
     *
     * It deliberately does NOT carry the party's legacy single operator: that is
     * migration 000006's job, and doing it here would add a pivot row the
     * fixture did not ask for.
     *
     * Idempotent per party, so several fixtures in one test share one
     * classification exactly as the real mapping does. Existing configuration is
     * never overwritten — only filled when absent.
     */
    protected function classificationFor(IntakeParty $party): int
    {
        $party->refresh();

        $classification = $party->classification_id !== null
            ? Classification::query()->find($party->classification_id)
            : (Classification::query()->firstWhere('name', $party->name)
                ?? Classification::create(['name' => $party->name]));

        if ($party->classification_id === null) {
            $party->forceFill(['classification_id' => $classification->id])->save();
        }

        if ($classification->intake_group_id === null && $party->group_id !== null) {
            $classification->forceFill(['intake_group_id' => $party->group_id])->save();
        }

        return (int) $classification->id;
    }

    /**
     * Assigns operators to the classification a party maps to.
     *
     * Replaces `$party->operators()->attach(...)`, which wrote only the
     * deprecated pivot column and so produced an assignment the routing code no
     * longer reads.
     *
     * @param  int|list<int>  $operatorIds
     */
    protected function assignOperators(IntakeParty $party, int|array $operatorIds): void
    {
        $classificationId = $this->classificationFor($party);

        foreach ((array) $operatorIds as $operatorId) {
            DB::table('intake_operator_party')->insertOrIgnore([
                'intake_operator_id' => (int) $operatorId,
                'classification_id' => $classificationId,
                'intake_party_id' => $party->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * Gives the classification a party maps to a conversation group on this
     * chat: an active Operator serving it whose relay group is the chat —
     * where its Senders' private conversations are relayed (restored
     * 2026-10-22; from 2026-10-16 until then it was the Classification's
     * Intake Group). Returns the Operator's id. Its Intake Group, where
     * requests go, is not touched: `requestGroupFor()` sets that.
     */
    protected function conversationGroupFor(IntakeParty $party, string $chatId): int
    {
        static $sequence = 0;
        $telegramId = (string) (880000000 + (++$sequence));

        $user = User::factory()->create();
        $user->forceFill(['telegram_chat_id' => $telegramId, 'telegram_linked_at' => now()])->save();
        $operator = IntakeOperator::create([
            'user_id' => $user->id,
            'telegram_id' => $telegramId,
            'relay_chat_id' => $chatId,
            'relay_enabled' => true,
            'is_active' => true,
        ]);
        $this->assignOperators($party, (int) $operator->id);

        return (int) $operator->id;
    }

    /**
     * Gives the classification a party maps to an Intake Group on this chat —
     * where its requests go. Reuses a group already on the chat, so two
     * classifications can share one as they may in production. Returns the
     * group's id.
     */
    protected function requestGroupFor(IntakeParty $party, string $chatId): int
    {
        $classification = Classification::query()->findOrFail($this->classificationFor($party));
        $group = IntakeGroup::query()->firstOrCreate(
            ['telegram_chat_id' => $chatId],
            ['name' => 'مجموعة '.$classification->name, 'is_active' => true],
        );
        $classification->forceFill(['intake_group_id' => $group->id])->save();

        return (int) $group->id;
    }
}
