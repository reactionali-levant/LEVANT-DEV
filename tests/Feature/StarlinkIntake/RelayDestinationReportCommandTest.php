<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\StarlinkIntake\Console\Commands\ReportRelayDestinationsCommand;
use App\Modules\StarlinkIntake\Models\IntakeGroup;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakeRelayThread;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\TestCase;

/**
 * The audit that comes before any repair.
 *
 * Stale mappings are inert in both directions now, so nothing is urgent — but
 * they are the only record of which conversations the environment fallback
 * misrouted, and a repair has to be designed against real rows rather than a
 * guess. This command produces those rows and changes nothing.
 */
final class RelayDestinationReportCommandTest extends TestCase
{
    use RefreshDatabase;
    use ResolvesClassificationForParty;

    private const GROUP_A = '-100111';

    private const GROUP_B = '-100222';

    private function party(string $name): IntakeParty
    {
        return IntakeParty::create(['name' => $name, 'is_active' => true]);
    }

    /**
     * An Operator of the party's Classification relaying into this group —
     * where its conversations go (restored 2026-10-22).
     */
    private function operatorFor(IntakeParty $party, ?string $chatId, string $telegramId): IntakeOperator
    {
        $operator = IntakeOperator::create([
            'user_id' => User::factory()->create()->id,
            'telegram_id' => $telegramId,
            'relay_chat_id' => $chatId,
            'relay_enabled' => true,
            'is_active' => true,
        ]);
        $this->assignOperators($party, (int) $operator->id);

        return $operator;
    }

    private function sender(IntakeParty $party, string $telegramId): IntakeSender
    {
        return IntakeSender::create([
            'telegram_id' => $telegramId,
            'label' => 'Sender',
            'is_active' => true,
            'party_id' => $party->id,
            'classification_id' => $this->classificationFor($party),
        ]);
    }

    private function runAndCapture(): string
    {
        // `Artisan::call` rather than `$this->artisan()`: only the former
        // buffers the output this needs to parse.
        $exit = Artisan::call('intake:report-relay-destinations', ['--json' => true]);
        $this->assertSame(0, $exit, 'the read-only report exited non-zero');

        return Artisan::output();
    }

    /**
     * The report, run ONCE per test.
     *
     * Cached because several assertions read it and the command was otherwise
     * executed two or three times per test — wasted work, and a false comfort:
     * a command that behaved differently on a second run would have looked
     * fine.
     *
     * @return array<string,mixed>
     */
    private ?array $cached = null;

    /** @return array<string,mixed> */
    private function report(): array
    {
        return $this->cached ??= (json_decode($this->runAndCapture(), true) ?? []);
    }

    // ---- a clean estate ------------------------------------------------------

    public function test_a_clean_estate_reports_nothing_and_succeeds(): void
    {
        $party = $this->party('تصنيف أ');
        $this->operatorFor($party, self::GROUP_A, '9001');
        $this->sender($party, '500');
        IntakeRelayThread::create(['telegram_chat_id' => self::GROUP_A, 'telegram_user_id' => '500', 'topic_id' => 42]);

        $this->artisan('intake:report-relay-destinations')
            ->expectsOutputToContain('0 suspicious mappings.')
            ->assertExitCode(0);

        $report = $this->report();
        $this->assertSame(1, $report['summary']['total']);
        $this->assertSame([], $report['suspicious']);
        $this->assertSame(1, $report['summary']['by_reason']['valid']);
    }

    public function test_an_empty_table_succeeds(): void
    {
        $this->artisan('intake:report-relay-destinations')->assertExitCode(0);
        $this->assertSame(0, $this->report()['summary']['total']);
    }

    // ---- each class it can prove --------------------------------------------

    public function test_a_wrong_destination_row_is_flagged_with_safe_identifiers(): void
    {
        $partyA = $this->party('تصنيف أ');
        $this->operatorFor($partyA, self::GROUP_A, '9001');
        $sender = $this->sender($partyA, '500');

        // Written while the environment fallback existed.
        $thread = IntakeRelayThread::create(['telegram_chat_id' => self::GROUP_B, 'telegram_user_id' => '500', 'topic_id' => 77]);

        $report = $this->report();
        $this->assertCount(1, $report['suspicious']);

        $row = $report['suspicious'][0];
        $this->assertSame('wrong_destination', $row['reason']);
        $this->assertSame((int) $thread->id, $row['relay_thread_id']);
        $this->assertSame('500', $row['telegram_user_id']);
        $this->assertSame(self::GROUP_B, $row['stored_telegram_chat_id']);
        $this->assertSame(77, $row['topic_id']);
        $this->assertSame($sender->id, $row['sender_id']);
        $this->assertSame([self::GROUP_A], $row['current_destination_chat_ids']);
    }

    public function test_each_provable_state_gets_its_own_reason(): void
    {
        // valid
        $partyA = $this->party('تصنيف أ');
        $this->operatorFor($partyA, self::GROUP_A, '9001');
        $this->sender($partyA, '500');
        IntakeRelayThread::create(['telegram_chat_id' => self::GROUP_A, 'telegram_user_id' => '500', 'topic_id' => 42]);

        // wrong_destination
        IntakeRelayThread::create(['telegram_chat_id' => self::GROUP_B, 'telegram_user_id' => '500', 'topic_id' => 43]);

        // sender_missing
        IntakeRelayThread::create(['telegram_chat_id' => self::GROUP_A, 'telegram_user_id' => '901', 'topic_id' => 44]);

        // classification_missing
        IntakeSender::create(['telegram_id' => '902', 'label' => 'S', 'is_active' => true, 'classification_id' => null]);
        IntakeRelayThread::create(['telegram_chat_id' => self::GROUP_A, 'telegram_user_id' => '902', 'topic_id' => 45]);

        // no_current_destination
        $partyC = $this->party('تصنيف ج');
        $this->sender($partyC, '903');
        IntakeRelayThread::create(['telegram_chat_id' => self::GROUP_A, 'telegram_user_id' => '903', 'topic_id' => 46]);

        // placeholder_topic
        IntakeRelayThread::create(['telegram_chat_id' => self::GROUP_A, 'telegram_user_id' => '904', 'topic_id' => 0]);

        // destination_missing (predates per-operator groups)
        IntakeRelayThread::create(['telegram_chat_id' => null, 'telegram_user_id' => '500', 'topic_id' => 47]);

        $report = $this->report();
        $byReason = $report['summary']['by_reason'];

        $this->assertSame(1, $byReason['valid']);
        $this->assertSame(1, $byReason['wrong_destination']);
        $this->assertSame(1, $byReason['sender_missing']);
        $this->assertSame(1, $byReason['classification_missing']);
        $this->assertSame(1, $byReason['no_current_destination']);
        $this->assertSame(1, $byReason['placeholder_topic']);
        $this->assertSame(1, $byReason['destination_missing']);
        $this->assertSame(7, $report['summary']['total']);
    }

    /**
     * Everything that is not `valid` is reported. There is no narrower
     * definition.
     *
     * Asserted as an identity rather than a count, because the tempting bug is
     * to treat only `wrong_destination` as actionable — and the other five are
     * mappings that cannot deliver either. A conversation whose sender has no
     * destination is exactly as stuck as one pointing at the wrong group; it
     * simply got there differently.
     */
    public function test_every_non_valid_reason_is_reported_as_suspicious(): void
    {
        $partyA = $this->party('تصنيف أ');
        $this->operatorFor($partyA, self::GROUP_A, '9001');
        $this->sender($partyA, '500');

        IntakeRelayThread::create(['telegram_chat_id' => self::GROUP_A, 'telegram_user_id' => '500', 'topic_id' => 42]);
        IntakeRelayThread::create(['telegram_chat_id' => self::GROUP_B, 'telegram_user_id' => '500', 'topic_id' => 43]);
        IntakeRelayThread::create(['telegram_chat_id' => self::GROUP_A, 'telegram_user_id' => '901', 'topic_id' => 44]);
        IntakeSender::create(['telegram_id' => '902', 'label' => 'S', 'is_active' => true, 'classification_id' => null]);
        IntakeRelayThread::create(['telegram_chat_id' => self::GROUP_A, 'telegram_user_id' => '902', 'topic_id' => 45]);
        $partyC = $this->party('تصنيف ج');
        $this->sender($partyC, '903');
        IntakeRelayThread::create(['telegram_chat_id' => self::GROUP_A, 'telegram_user_id' => '903', 'topic_id' => 46]);
        IntakeRelayThread::create(['telegram_chat_id' => self::GROUP_A, 'telegram_user_id' => '904', 'topic_id' => 0]);
        IntakeRelayThread::create(['telegram_chat_id' => null, 'telegram_user_id' => '500', 'topic_id' => 47]);

        $report = $this->report();

        $nonValid = 0;
        foreach ($report['summary']['by_reason'] as $reason => $count) {
            if ($reason !== 'valid') {
                $nonValid += $count;
            }
        }

        $this->assertSame($nonValid, count($report['suspicious']));
        $this->assertSame(6, count($report['suspicious']), 'six of the seven fixtures cannot deliver');

        // And every one of them names itself, so none is silently folded in.
        $this->assertEqualsCanonicalizing(
            [
                'wrong_destination',
                'sender_missing',
                'classification_missing',
                'no_current_destination',
                'placeholder_topic',
                'destination_missing',
            ],
            array_column($report['suspicious'], 'reason'),
        );

        // The human table reports the same number as the JSON.
        $this->artisan('intake:report-relay-destinations')
            ->expectsOutputToContain('6 suspicious mapping(s):')
            ->assertExitCode(0);
    }

    /**
     * The Operator's relay switch decides whether its group is still a
     * destination: switched off, the mapping is suspicious. The
     * Classification's Intake Group decides nothing — switching THAT off
     * changes nothing here (the 2026-10-16 to 2026-10-22 rule, retired).
     */
    public function test_an_operator_relay_switched_off_makes_its_mapping_suspicious(): void
    {
        $party = $this->party('تصنيف أ');
        $operator = $this->operatorFor($party, self::GROUP_A, '9001');
        $groupId = $this->requestGroupFor($party, self::GROUP_A);
        $this->sender($party, '500');
        IntakeRelayThread::create(['telegram_chat_id' => self::GROUP_A, 'telegram_user_id' => '500', 'topic_id' => 42]);

        IntakeGroup::query()->whereKey($groupId)->update(['is_active' => false]);
        $this->assertSame([], $this->report()['suspicious'], 'the Intake Group still decided');

        $this->cached = null;
        $operator->forceFill(['relay_enabled' => false])->save();
        $this->assertSame('no_current_destination', $this->report()['suspicious'][0]['reason']);
    }

    // ---- where each Classification's conversations go ----------------------------

    /**
     * Per Classification: its Intake Group (requests) and its Operators' relay
     * groups (conversations) — one, several, or none, never inferred from the
     * Intake Group.
     */
    public function test_each_classification_says_where_its_conversations_go(): void
    {
        $one = $this->party('مجموعة واحدة');
        $this->operatorFor($one, self::GROUP_A, '9001');
        $this->requestGroupFor($one, '-100301');

        $several = $this->party('عدة مجموعات');
        $this->operatorFor($several, '-100312', '9002');
        $this->operatorFor($several, '-100311', '9003');
        $this->operatorFor($several, '-100311', '9006');

        $nowhere = $this->party('بلا مجموعة');
        $this->operatorFor($nowhere, null, '9005');
        $this->requestGroupFor($nowhere, '-100331');

        $rows = collect($this->report()['classifications'])->keyBy('classification_id');

        $row = $rows[$this->classificationFor($one)];
        $this->assertSame(['-100301', [self::GROUP_A], 'relays_to_one_operator_group'], [$row['intake_group_chat_id'], $row['operator_relay_chat_ids'], $row['outcome']]);

        $row = $rows[$this->classificationFor($several)];
        $this->assertSame([null, ['-100311', '-100312'], 'relays_to_several_operator_groups'], [$row['intake_group_chat_id'], $row['operator_relay_chat_ids'], $row['outcome']]);

        $row = $rows[$this->classificationFor($nowhere)];
        $this->assertSame(['-100331', [], 'relays_nowhere_until_an_operator_group_is_set'], [$row['intake_group_chat_id'], $row['operator_relay_chat_ids'], $row['outcome']]);
    }

    // ---- read-only -----------------------------------------------------------

    /**
     * The command changes nothing — asserted on the data, not on intent.
     */
    public function test_the_report_mutates_nothing(): void
    {
        $partyA = $this->party('تصنيف أ');
        $this->operatorFor($partyA, self::GROUP_A, '9001');
        $this->sender($partyA, '500');
        $wrong = IntakeRelayThread::create(['telegram_chat_id' => self::GROUP_B, 'telegram_user_id' => '500', 'topic_id' => 77]);

        $before = IntakeRelayThread::query()->orderBy('id')->get()->map->toArray()->all();
        $senders = IntakeSender::query()->orderBy('id')->get()->map->toArray()->all();

        $this->artisan('intake:report-relay-destinations')->assertExitCode(0);

        $this->assertEquals($before, IntakeRelayThread::query()->orderBy('id')->get()->map->toArray()->all());
        $this->assertEquals($senders, IntakeSender::query()->orderBy('id')->get()->map->toArray()->all());
        $this->assertDatabaseHas('intake_relay_threads', [
            'id' => $wrong->id,
            'telegram_chat_id' => self::GROUP_B,
            'topic_id' => 77,
        ]);
    }

    /**
     * And structurally: the class contains no write, no delete and no Telegram
     * call.
     *
     * The data assertion above proves this run changed nothing; this proves the
     * command has no way to change anything on a run the tests do not cover —
     * a `--fix` added later would have to fail this deliberately.
     */
    public function test_the_command_contains_no_mutating_call(): void
    {
        $source = (string) file_get_contents(
            (new \ReflectionClass(ReportRelayDestinationsCommand::class))->getFileName(),
        );

        foreach ([
            '->update(', '->delete(', '->save(', '->forceFill(', '->create(',
            '->insert(', '->truncate(', 'DB::statement', 'createForumTopic',
            'sendMessage', 'copyMessage', 'deleteForumTopic',
        ] as $forbidden) {
            $this->assertStringNotContainsString(
                $forbidden,
                $source,
                "the read-only report gained a mutating call: {$forbidden}",
            );
        }
    }

    /** The report never carries conversation text — there is no column for it, and no read of one. */
    public function test_the_report_carries_no_message_content(): void
    {
        $partyA = $this->party('تصنيف أ');
        $this->operatorFor($partyA, self::GROUP_A, '9001');
        $this->sender($partyA, '500');
        IntakeRelayThread::create(['telegram_chat_id' => self::GROUP_B, 'telegram_user_id' => '500', 'topic_id' => 77]);

        $row = $this->report()['suspicious'][0];

        $this->assertSame([
            'relay_thread_id',
            'telegram_user_id',
            'stored_telegram_chat_id',
            'topic_id',
            'sender_id',
            'classification_id',
            'current_destination_chat_ids',
            'reason',
        ], array_keys($row));
    }
}
