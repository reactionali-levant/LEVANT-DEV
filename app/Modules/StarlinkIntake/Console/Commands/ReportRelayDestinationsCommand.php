<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Console\Commands;

use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Models\IntakeRelayThread;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Services\IntakeRoutingService;
use Illuminate\Console\Command;

/**
 * Which relay mappings point somewhere their sender no longer relays to — and,
 * per Classification, where its conversations go now.
 *
 * ## The destinations (restored 2026-10-22)
 *
 * A Sender's conversation is relayed into the relay group of every Operator
 * serving their Classification (`IntakeRoutingService::relayDestinationsFor()`).
 * That was the rule until 2026-10-16; from then until 2026-10-22 it went to
 * the Classification's Intake Group, and the topics written there in those
 * days are reported below as `wrong_destination` unless an Operator links that
 * group. The second section lists, per Classification, its Intake Group and
 * its Operators' relay groups, so an administrator sees which Classifications
 * relay nowhere until an Operator's group is set, and where two Operators
 * mean two copies of each conversation.
 *
 * ## Why this exists and why it only reads
 *
 * While the relay had an environment fallback, a sender whose classification
 * had no operator group was mirrored into whichever group that setting named.
 * The fallback is gone and both directions now re-derive the destination, so a
 * stale row can no longer carry a message either way — but the rows are still
 * there, and they are the only record of which conversations were affected.
 *
 * They are deliberately not repaired here. Rewriting a mapping moves a live
 * conversation between groups, and doing that from a guess — before anyone has
 * looked at real rows — is how a containment fix becomes a second incident. So
 * this reports, and a repair procedure is designed afterwards against what it
 * finds.
 *
 * **Read-only, and provably so**: no write, no delete, no Telegram call.
 * `RelayDestinationReportCommandTest` asserts the class contains none of them.
 *
 * ## What it never prints
 *
 * No message text. A relay thread is a private conversation; the identifiers
 * below are what an administrator needs to act, and nothing else is any of an
 * operator's business.
 */
final class ReportRelayDestinationsCommand extends Command
{
    protected $signature = 'intake:report-relay-destinations {--json : machine-readable output}';

    protected $description = 'Read-only report of relay threads whose stored group is not a current destination, and of where each Classification\'s conversations are relayed.';

    /** The mapping's group is still one the sender routes to. */
    private const VALID = 'valid';

    /** The sender routes somewhere, and this is not one of those places. */
    private const WRONG_DESTINATION = 'wrong_destination';

    /** No active `intake_senders` row carries this telegram id at all. */
    private const SENDER_MISSING = 'sender_missing';

    /** The sender exists but carries no classification, so it routes nowhere. */
    private const CLASSIFICATION_MISSING = 'classification_missing';

    /** No Operator serving the classification has a relay group it may use. */
    private const NO_CURRENT_DESTINATION = 'no_current_destination';

    /** Its conversations reach exactly one Operator group. */
    private const ONE_GROUP = 'relays_to_one_operator_group';

    /** Its Operators link different groups: each conversation is copied into each. */
    private const SEVERAL_GROUPS = 'relays_to_several_operator_groups';

    /** No Operator of it has a relay group: its conversations go nowhere. */
    private const NOWHERE = 'relays_nowhere_until_an_operator_group_is_set';

    /** A claim row whose topic was never written: no conversation behind it. */
    private const PLACEHOLDER_TOPIC = 'placeholder_topic';

    /** The row carries no group at all — it predates per-operator groups. */
    private const DESTINATION_MISSING = 'destination_missing';

    public function __construct(private readonly IntakeRoutingService $routing)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $report = $this->build();

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->line(sprintf('Relay mappings inspected: %d', $report['summary']['total']));
        foreach ($report['summary']['by_reason'] as $reason => $count) {
            $this->line(sprintf('  %-24s %d', $reason, $count));
        }
        $this->line('');

        if ($report['suspicious'] === []) {
            $this->info('0 suspicious mappings.');
            $this->printConsolidation($report['classifications']);

            return self::SUCCESS;
        }

        $this->warn(sprintf('%d suspicious mapping(s):', count($report['suspicious'])));
        $this->table(
            ['id', 'telegram_user_id', 'stored_chat_id', 'topic_id', 'sender_id', 'classification_id', 'current_destinations', 'reason'],
            array_map(static fn (array $row): array => [
                $row['relay_thread_id'],
                $row['telegram_user_id'],
                $row['stored_telegram_chat_id'] ?? '—',
                $row['topic_id'],
                $row['sender_id'] ?? '—',
                $row['classification_id'] ?? '—',
                $row['current_destination_chat_ids'] === [] ? '—' : implode(', ', $row['current_destination_chat_ids']),
                $row['reason'],
            ], $report['suspicious']),
        );

        $this->printConsolidation($report['classifications']);
        $this->line('');
        $this->comment('Read-only. Nothing was changed. A stale mapping is already inert in both directions.');

        return self::SUCCESS;
    }

    /** The per-Classification section, printed after the mappings. */
    private function printConsolidation(array $rows): void
    {
        $this->line('');
        $this->line('Conversations by Classification (requests: its Intake Group; conversations: its Operators\' relay groups):');
        $this->table(
            ['classification_id', 'intake_group_chat_id', 'operator_relay_chat_ids', 'outcome'],
            array_map(static fn (array $row): array => [
                $row['classification_id'],
                $row['intake_group_chat_id'] ?? '—',
                $row['operator_relay_chat_ids'] === [] ? '—' : implode(', ', $row['operator_relay_chat_ids']),
                $row['outcome'],
            ], $rows),
        );
    }

    /**
     * @return array{summary: array{total:int, by_reason: array<string,int>}, suspicious: list<array<string,mixed>>, classifications: list<array<string,mixed>>}
     */
    private function build(): array
    {
        $byReason = [];
        $suspicious = [];
        $total = 0;

        /*
         * Chunked, and the sender lookup is per row rather than a join: the
         * authority is "this sender's CURRENT destinations", which lives in
         * `IntakeRoutingService`, and reproducing it in SQL here would be a
         * second answer to the question the relay already answers.
         */
        IntakeRelayThread::query()->orderBy('id')->chunk(200, function ($threads) use (&$byReason, &$suspicious, &$total): void {
            foreach ($threads as $thread) {
                $total++;
                $row = $this->classify($thread);
                $byReason[$row['reason']] = ($byReason[$row['reason']] ?? 0) + 1;

                if ($row['reason'] !== self::VALID) {
                    $suspicious[] = $row;
                }
            }
        });

        ksort($byReason);

        return [
            'summary' => ['total' => $total, 'by_reason' => $byReason],
            'suspicious' => $suspicious,
            'classifications' => $this->consolidation(),
        ];
    }

    /**
     * Per Classification: its Intake Group (requests) and the relay groups of
     * the Operators serving it (conversations) — the same answer the relay
     * uses. Chat ids only; never a name or a message.
     *
     * @return list<array<string,mixed>>
     */
    private function consolidation(): array
    {
        $rows = [];
        Classification::query()->with(['group', 'operators.user'])->orderBy('id')->each(function (Classification $classification) use (&$rows): void {
            $group = $this->routing->routableGroupFor($classification);
            $relays = array_column($this->routing->relayDestinationsFor($classification), 'chat_id');
            sort($relays, SORT_STRING);

            $rows[] = [
                'classification_id' => (int) $classification->id,
                'intake_group_chat_id' => $group === null ? null : (string) $group->telegram_chat_id,
                'operator_relay_chat_ids' => $relays,
                'outcome' => match (count($relays)) {
                    0 => self::NOWHERE,
                    1 => self::ONE_GROUP,
                    default => self::SEVERAL_GROUPS,
                },
            ];
        });

        return $rows;
    }

    /** @return array<string,mixed> */
    private function classify(IntakeRelayThread $thread): array
    {
        $userId = (string) $thread->telegram_user_id;
        $storedChatId = $thread->telegram_chat_id === null ? null : (string) $thread->telegram_chat_id;

        $describe = static fn (string $reason, ?int $senderId, ?int $classificationId, array $current): array => [
            'relay_thread_id' => (int) $thread->id,
            'telegram_user_id' => $userId,
            'stored_telegram_chat_id' => $storedChatId,
            'topic_id' => (int) $thread->topic_id,
            'sender_id' => $senderId,
            'classification_id' => $classificationId,
            'current_destination_chat_ids' => $current,
            'reason' => $reason,
        ];

        // A claim whose topic was never written. Reported because it says a
        // create failed, not because it can misroute anything.
        if ((int) $thread->topic_id <= 0) {
            return $describe(self::PLACEHOLDER_TOPIC, null, null, []);
        }

        $sender = IntakeSender::with('classification.operators.user')
            ->answeringTo($userId)
            ->first();
        if ($sender === null) {
            return $describe(self::SENDER_MISSING, null, null, []);
        }

        if ($sender->classification_id === null || $sender->classification === null) {
            return $describe(self::CLASSIFICATION_MISSING, (int) $sender->id, null, []);
        }

        // The destinations the relay uses: the Operators' relay groups.
        $current = array_column($this->routing->relayDestinationsFor($sender->classification), 'chat_id');

        if ($current === []) {
            return $describe(self::NO_CURRENT_DESTINATION, (int) $sender->id, (int) $sender->classification_id, []);
        }

        if ($storedChatId === null) {
            return $describe(self::DESTINATION_MISSING, (int) $sender->id, (int) $sender->classification_id, $current);
        }

        return $describe(
            in_array($storedChatId, $current, true) ? self::VALID : self::WRONG_DESTINATION,
            (int) $sender->id,
            (int) $sender->classification_id,
            $current,
        );
    }
}
