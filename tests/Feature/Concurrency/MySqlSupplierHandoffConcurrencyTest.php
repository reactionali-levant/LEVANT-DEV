<?php

declare(strict_types=1);

namespace Tests\Feature\Concurrency;

use App\Models\User;
use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSupplierHandoff;
use App\Modules\StarlinkIntake\Models\IntakeSupplierHandoffDelivery;
use App\Modules\StarlinkIntake\Services\SupplierHandoff\SupplierHandoffService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Platform\Audit\AuditEvent;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\TestCase;

/**
 * «إحالة للمورد» under genuine concurrency, on MySQL.
 *
 * SQLite takes turns on one connection, so it cannot show that the request
 * row lock and `UNIQUE (submission_id, active_slot)` — not the order the test
 * happened to run things in — are what keep a double-click from opening two
 * handoffs, and two «✅» presses from answering one twice. These run as
 * separate OS processes released together.
 *
 * Since a «✅» FINISHES the request (owner, 2026-10-04), every race against it
 * is also a race for the request's one completion: exactly one terminal
 * winner, one `intake.request.completed`, one Data Entry item, one requester
 * message owed — whoever locks the request row first.
 */
final class MySqlSupplierHandoffConcurrencyTest extends TestCase
{
    private const PROCESS_START_DELAY = 1.5;

    /** @var list<string> */
    private const PRESERVED_TABLES = ['migrations', 'platform_permissions', 'platform_role_permissions'];

    private static bool $migrated = false;

    private User $operatorUser;

    private IntakeOperator $operator;

    private IntakeSubmission $request;

    private StarlinkAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Requires MySQL. Run with `composer test:mysql`.');
        }
        if (! self::$migrated) {
            $this->artisan('migrate:fresh', ['--force' => true])->run();
            self::$migrated = true;
        }
        $this->truncateEverything();

        (new IntakeBotSetting)->forceFill([
            'id' => IntakeBotSetting::SINGLETON_ID,
            'activation_group_chat_id' => '-1001', 'activation_group_topic_id' => 10,
            'billing_group_chat_id' => '-1002', 'billing_group_topic_id' => 20,
        ])->save();
        $classification = Classification::create(['name' => 'شركة الشام']);
        $this->operatorUser = User::factory()->create(['telegram_chat_id' => '881300']);
        $this->operator = IntakeOperator::create(['user_id' => $this->operatorUser->id, 'telegram_id' => '881300', 'is_active' => true]);
        $this->operator->assignedClassifications()->sync([$classification->id]);
        User::factory()->create()->forceFill(['role' => User::ROLE_BILLING, 'telegram_chat_id' => '881900'])->save();
        User::factory()->create()->forceFill(['role' => User::ROLE_BILLING, 'telegram_chat_id' => '881901'])->save();
        $this->account = StarlinkAccount::createWithNumber(['account_number' => '271', 'service_status' => 'فعال']);
        $this->request = IntakeSubmission::create([
            'reference' => 'RACEH1', 'command' => 'device_stop',
            'identifier_type' => 'account_number', 'identifier_value' => '271',
            'sender_telegram_id' => '881100', 'status' => 'pending', 'approval_status' => 'not_required',
            'priority' => 'normal', 'payload' => [], 'classification_id' => $classification->id,
            'owner_operator_id' => $this->operator->id,
        ]);
    }

    public function test_the_suite_is_actually_running_against_mysql(): void
    {
        $this->assertSame('mysql', DB::getDriverName());
    }

    public function test_a_double_click_opens_one_handoff(): void
    {
        $create = ['create', ['user' => $this->operatorUser->id, 'operator' => $this->operator->id, 'submission' => $this->request->id]];
        $statuses = $this->race([$create, $create]);

        $this->assertSame(['created', 'state_conflict:already_with_supplier'], $statuses);
        $this->assertSame(1, IntakeSupplierHandoff::query()->where('active_slot', 1)->count());
        $this->assertSame(1, IntakeSupplierHandoffDelivery::query()->where('recipient', 'supplier')->count());
    }

    /**
     * Two suppliers' «✅» at once. This asserted one Operator notice and one
     * requester progress notice and a request still pending; a «✅» now
     * finishes the request, so the loser must not finish it a second time.
     */
    public function test_two_yes_presses_answer_once_and_finish_the_request_once(): void
    {
        foreach (range(1, 3) as $round) {
            if ($round > 1) {
                $this->truncateHandoffs();
            }
            $token = $this->handOff();

            $statuses = $this->race([
                ['resolve', ['token' => $token, 'chat' => '881900']],
                ['resolve', ['token' => $token, 'chat' => '881901']],
            ]);

            $this->assertSame(['decided', 'resolved'], $statuses, "round {$round}");
            $handoff = IntakeSupplierHandoff::query()->sole();
            $this->assertSame('resolved', $handoff->status);
            $this->assertSame('request_completed', $handoff->completion_outcome);
            $this->assertNull($handoff->active_slot);
            $this->assertSame('done', $this->request->fresh()->status);
            $this->assertSame((int) $handoff->decided_by_user_id, (int) $this->request->fresh()->status_updated_by_user_id, 'finished by the supplier who won');
            $this->assertOneCompletion("round {$round}");
            $this->assertSame(0, IntakeSupplierHandoffDelivery::query()->where('recipient', 'operator')->count(), 'nothing for the Operator');
            $this->assertSame(1, IntakeSupplierHandoffDelivery::query()->where('recipient', 'requester')->count(), 'one completion message owed');
        }
    }

    /**
     * The supplier's «✅» and the Operator's withdrawal, released together.
     * Both lock the request row and then the handoff row, so exactly one ends
     * the handoff: resolved (and the request finished) OR cancelled (and the
     * request untouched), never both.
     */
    public function test_a_yes_and_a_withdrawal_at_once_have_exactly_one_winner(): void
    {
        foreach (range(1, 3) as $round) {
            if ($round > 1) {
                $this->truncateHandoffs();
            }
            $token = $this->handOff();
            $handoff = IntakeSupplierHandoff::query()->sole();

            $statuses = $this->race([
                ['resolve', ['token' => $token, 'chat' => '881900']],
                ['withdraw', ['user' => $this->operatorUser->id, 'operator' => $this->operator->id, 'submission' => $this->request->id, 'handoff' => $handoff->id]],
            ]);

            $handoff->refresh();
            $fresh = $this->request->fresh();
            if ($handoff->status === 'resolved') {
                $this->assertSame(['resolved', 'state_conflict:handoff_not_active'], $statuses, "round {$round}");
                $this->assertSame('done', $fresh->status);
                $this->assertOneCompletion("round {$round}");
                $this->assertSame(1, IntakeSupplierHandoffDelivery::query()->where('recipient', 'requester')->count());
            } else {
                $this->assertSame('cancelled', $handoff->status, "round {$round}");
                $this->assertContains('withdrawn', $statuses);
                $this->assertContains(array_values(array_diff($statuses, ['withdrawn']))[0], ['invalid', 'decided'], 'the button lost');
                $this->assertSame('pending', $fresh->status);
                $this->assertTrue($fresh->isOperatorActionable());
                $this->assertSame('فعال', $this->account->fresh()->service_status, 'nothing was written to the account');
                $this->assertSame(0, AuditEvent::query()->where('action', 'intake.request.completed')->count());
            }
            $this->assertSame(0, IntakeSupplierHandoffDelivery::query()->where('recipient', 'operator')->count(), 'neither winner owes the Operator a notice');
            $this->assertNull($handoff->active_slot);
            $this->assertSame('device_stop', $fresh->command);
        }
    }

    /**
     * The supplier's «✅» against the Operator ending the handoff AND finishing
     * the request themselves. Whoever locks the request first completes it;
     * the other completes nothing — one status, one completion, one Data
     * Entry item at most, and never a «done» over a «not_done».
     */
    public function test_a_yes_and_an_operator_completion_at_once_finish_the_request_once(): void
    {
        foreach (range(1, 3) as $round) {
            if ($round > 1) {
                $this->truncateHandoffs();
            }
            $token = $this->handOff();
            $handoff = IntakeSupplierHandoff::query()->sole();

            $statuses = $this->race([
                ['resolve', ['token' => $token, 'chat' => '881900']],
                ['withdraw_then_complete', ['user' => $this->operatorUser->id, 'operator' => $this->operator->id, 'submission' => $this->request->id, 'handoff' => $handoff->id]],
            ]);

            $fresh = $this->request->fresh();
            $this->assertSame(1, AuditEvent::query()->where('action', 'intake.request.completed')->count(), "round {$round}: one completion");
            if ($fresh->status === 'done') {
                $this->assertContains('resolved', $statuses, "round {$round}");
                $this->assertContains('state_conflict:handoff_not_active', $statuses);
                $this->assertSame(1, ActivationDataEntryTask::query()->count());
            } else {
                $this->assertSame('not_done', $fresh->status, "round {$round}");
                $this->assertContains('withdrawn_and_completed', $statuses);
                $this->assertSame('cancelled', $handoff->fresh()->status);
                $this->assertSame((int) $this->operatorUser->id, (int) $fresh->status_updated_by_user_id);
                $this->assertSame(0, ActivationDataEntryTask::query()->count(), 'not_done moves no account');
                $this->assertSame(0, IntakeSupplierHandoffDelivery::query()->where('recipient', 'requester')->count());
            }
        }
    }

    /**
     * One supplier's «✅» against a colleague's «❌» note being saved at the
     * same moment. One answer wins: finished, or back with the Operator with
     * the note — never both, never a note on a finished request.
     */
    public function test_a_yes_and_a_no_note_at_once_have_exactly_one_answer(): void
    {
        foreach (range(1, 3) as $round) {
            if ($round > 1) {
                $this->truncateHandoffs();
            }
            $token = $this->handOff();
            $this->assertSame('note_requested', app(SupplierHandoffService::class)->requestNote($token, '881901'));

            $statuses = $this->race([
                ['resolve', ['token' => $token, 'chat' => '881900']],
                ['note', ['chat' => '881901', 'text' => 'لا يوجد رصيد']],
            ]);

            $handoff = IntakeSupplierHandoff::query()->sole();
            $fresh = $this->request->fresh();
            if ($handoff->status === 'resolved') {
                $this->assertSame(['note_refused', 'resolved'], $statuses, "round {$round}");
                $this->assertNull($handoff->outcome_note);
                $this->assertSame('done', $fresh->status);
                $this->assertOneCompletion("round {$round}");
            } else {
                $this->assertSame('unresolved', $handoff->status, "round {$round}");
                $this->assertSame(['decided', 'noted'], $statuses);
                $this->assertSame('لا يوجد رصيد', $handoff->outcome_note);
                $this->assertSame('pending', $fresh->status);
                $this->assertSame(1, IntakeSupplierHandoffDelivery::query()->where('recipient', 'operator')->count());
                $this->assertSame(0, IntakeSupplierHandoffDelivery::query()->where('recipient', 'requester')->count());
            }
        }
    }

    /**
     * «تحويل الطلب» is refused while the supplier holds the request, and a
     * finished request is not convertible either — so racing a «✅» it can
     * never win, and the request is never both converted and finished.
     */
    public function test_a_conversion_never_lands_beside_a_yes(): void
    {
        foreach (range(1, 3) as $round) {
            if ($round > 1) {
                $this->truncateHandoffs();
            }
            $token = $this->handOff();

            $statuses = $this->race([
                ['resolve', ['token' => $token, 'chat' => '881900']],
                ['convert', ['operator' => $this->operator->id, 'submission' => $this->request->id]],
            ]);

            $this->assertContains('resolved', $statuses, "round {$round}");
            $this->assertNotContains('converted', $statuses);
            $fresh = $this->request->fresh();
            $this->assertSame('done', $fresh->status);
            $this->assertSame('device_stop', $fresh->command);
            $this->assertSame(0, (int) $fresh->command_revision);
            $this->assertOneCompletion("round {$round}");
        }
    }

    /**
     * The Operator's withdrawal and the recovery's retry of the same failed
     * card, released together.
     *
     * The withdrawal locks the request, the handoff, then the card's delivery
     * row (superseding it); the claim used to lock the delivery row, then the
     * handoff — the reverse — and the two could deadlock. `DB::transaction()`
     * retries a deadlock victim, so the outcome alone cannot show one happened:
     * InnoDB's own `lock_deadlocks` counter must not move.
     *
     * Honest about its reach: this passed on the old order too — the window
     * is microseconds wide — so it proves the outcome (one consistent winner,
     * no deadlock observed), not the order. The next test proves the order,
     * and fails on the old code.
     */
    public function test_a_withdrawal_and_a_card_retry_at_once_never_deadlock(): void
    {
        $deadlocks = $this->deadlocks();

        foreach (range(1, 8) as $round) {
            if ($round > 1) {
                $this->truncateHandoffs();
            }
            $this->handOff();
            $handoff = IntakeSupplierHandoff::query()->sole();
            $card = IntakeSupplierHandoffDelivery::query()->where('recipient', 'supplier')->sole();
            // A card that failed, past its backoff: what the recovery retries.
            $card->forceFill(['status' => 'failed', 'attempt_count' => 1, 'last_attempt_at' => now()->subMinutes(10), 'telegram_message_id' => null])->save();

            $statuses = $this->race([
                ['retry', ['delivery' => $card->id]],
                ['withdraw', ['user' => $this->operatorUser->id, 'operator' => $this->operator->id, 'submission' => $this->request->id, 'handoff' => $handoff->id]],
            ]);

            $this->assertContains('withdrawn', $statuses, "round {$round}");
            $this->assertSame('cancelled', $handoff->fresh()->status);
            // Withdrawn first: the card was superseded and the retry found
            // nothing to claim. Claimed first: it was sent, with a token the
            // withdrawal then replaced.
            $card->refresh();
            $this->assertContains($card->status, ['superseded', 'sent'], "round {$round}");
            $this->assertSame(
                $card->status === 'sent' ? ['sent', 'withdrawn'] : ['not_eligible', 'withdrawn'],
                $statuses,
                "round {$round}",
            );
        }

        $this->assertSame($deadlocks, $this->deadlocks(), 'a deadlock was detected and retried');
    }

    /**
     * The claim's lock ORDER, shown deterministically: handoff row first, then
     * the delivery row — the order the withdrawal and every decision take.
     *
     * The race above cannot show it: the window in which the old order
     * (delivery, then handoff) deadlocks against a withdrawal is
     * microseconds wide, and it passed on the old code. So this holds the
     * HANDOFF row on the test's own connection, starts a retry in another
     * process, waits until that process is blocked, and asks whether it
     * already holds the DELIVERY row. Under the old order it did — the other
     * half of a deadlock — and `FOR UPDATE NOWAIT` refused.
     */
    public function test_a_card_claim_locks_the_handoff_before_its_delivery_row(): void
    {
        $this->handOff();
        $handoff = IntakeSupplierHandoff::query()->sole();
        $card = IntakeSupplierHandoffDelivery::query()->where('recipient', 'supplier')->sole();
        $card->forceFill(['status' => 'failed', 'attempt_count' => 1, 'last_attempt_at' => now()->subMinutes(10), 'telegram_message_id' => null])->save();

        DB::beginTransaction();
        try {
            DB::select('SELECT id FROM intake_supplier_handoffs WHERE id = ? FOR UPDATE', [$handoff->id]);
            $worker = $this->spawn('retry', ['delivery' => $card->id], microtime(true));
            $this->awaitLockWait();

            $deliveryFree = true;
            try {
                DB::select('SELECT id FROM intake_supplier_handoff_deliveries WHERE id = ? FOR UPDATE NOWAIT', [$card->id]);
            } catch (QueryException) {
                $deliveryFree = false;
            }
        } finally {
            DB::rollBack();
        }

        $this->assertTrue($deliveryFree, 'the blocked claim already held the delivery row: delivery-then-handoff is the deadlock order');
        $this->assertSame('sent', $this->collect($worker), 'the claim went on once the handoff was free');
    }

    /**
     * The slot CHECK as repaired by 2026_10_04_000005. MySQL lets a row through
     * a CHECK whose expression is NULL, so `active_slot = 1` alone admitted an
     * ACTIVE handoff holding no slot — one `hasActiveSupplierHandoff()` and the
     * unique index never see.
     */
    public function test_the_schema_refuses_an_active_handoff_without_its_slot(): void
    {
        $this->handOff();
        $id = IntakeSupplierHandoff::query()->sole()->id;

        foreach ([
            'an active handoff with no slot' => ['active_slot' => null],
            'an active handoff with another slot' => ['active_slot' => 2],
            'an ended handoff still holding the slot' => ['status' => 'cancelled'],
        ] as $what => $change) {
            try {
                DB::table('intake_supplier_handoffs')->where('id', $id)->update($change);
                $this->fail("{$what} was accepted");
            } catch (QueryException $e) {
                $this->assertStringContainsString('3819', $e->getMessage(), $what);
            }
        }

        // The control: ended, without its slot.
        DB::table('intake_supplier_handoffs')->where('id', $id)->update(['status' => 'cancelled', 'active_slot' => null]);
        $this->assertSame('cancelled', IntakeSupplierHandoff::query()->sole()->status);
    }

    /**
     * The repair refuses to run over a row the old CHECK let in, naming it,
     * rather than deciding what a real handoff should become.
     */
    public function test_the_repair_names_a_row_that_already_breaks_the_rule_and_changes_nothing(): void
    {
        $this->handOff();
        $id = IntakeSupplierHandoff::query()->sole()->id;
        $migration = require base_path('app/Modules/StarlinkIntake/Database/migrations/2026_10_04_000005_repair_intake_handoff_slot_check.php');

        try {
            // Back to the flawed CHECK, and the row it admitted.
            $migration->down();
            DB::table('intake_supplier_handoffs')->where('id', $id)->update(['active_slot' => null]);

            try {
                $migration->up();
                $this->fail('the repair ran over a row it should have named');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString("ids: {$id}", $e->getMessage());
            }
            $definition = (string) DB::selectOne("SELECT CHECK_CLAUSE AS c FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'intake_handoff_slot_chk'")->c;
            $this->assertStringNotContainsString('is not null', strtolower($definition), 'nothing changed');
        } finally {
            DB::table('intake_supplier_handoffs')->where('id', $id)->update(['active_slot' => 1]);
            $migration->up();
        }

        $this->assertStringContainsString('is not null', strtolower((string) DB::selectOne("SELECT CHECK_CLAUSE AS c FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'intake_handoff_slot_chk'")->c));
    }

    // ---- helpers -------------------------------------------------------------

    /** Until another session waits on a row lock, or ten seconds pass. */
    private function awaitLockWait(): void
    {
        $until = microtime(true) + 10;
        while (microtime(true) < $until) {
            if ((int) DB::selectOne('SELECT COUNT(*) AS n FROM performance_schema.data_lock_waits')->n > 0) {
                return;
            }
            usleep(50_000);
        }
        $this->fail('the worker never waited on the handoff lock');
    }

    private function deadlocks(): int
    {
        return (int) DB::selectOne("SELECT `COUNT` AS n FROM information_schema.INNODB_METRICS WHERE NAME = 'lock_deadlocks'")->n;
    }

    /** A handoff of the fixture request; answers the card's token. */
    private function handOff(): string
    {
        $telegram = new FakeIntakeTelegramClient;
        $this->app->instance(IntakeTelegramClient::class, $telegram);
        app(SupplierHandoffService::class)->create($this->operatorUser, $this->operator, $this->request->id, 'payment_due', null, 0);
        $token = substr((string) ($telegram->lastRenderedCallbacks('-1001')[0] ?? ''), 5);
        $this->assertNotSame('', $token);

        return $token;
    }

    /** Between rounds: no handoff, the request pending again, the account as it was. */
    private function truncateHandoffs(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        foreach (['intake_supplier_handoff_deliveries', 'intake_supplier_handoffs', 'activation_data_entry_tasks', 'intake_submission_conversions', 'intake_conversion_approval_deliveries', 'audit_events'] as $table) {
            DB::statement('TRUNCATE TABLE `'.$table.'`');
        }
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
        // A query, not the in-memory models: their attributes are stale, so a
        // forceFill() of the old values would be "clean" and save nothing.
        IntakeSubmission::query()->whereKey($this->request->id)->update(['status' => 'pending', 'status_updated_by_user_id' => null, 'status_updated_at' => null, 'command' => 'device_stop', 'command_revision' => 0, 'approval_status' => 'not_required']);
        StarlinkAccount::query()->whereKey($this->account->id)->update(['service_status' => 'فعال']);
    }

    /** Exactly one completion, and everything a completion owes, once. */
    private function assertOneCompletion(string $round): void
    {
        $this->assertSame(1, AuditEvent::query()->where('action', 'intake.request.completed')->count(), "{$round}: one completion");
        $this->assertSame(1, ActivationDataEntryTask::query()->count(), "{$round}: one Data Entry item");
        $this->assertSame('إيقاف مؤقت', $this->account->fresh()->service_status, "{$round}: the stop landed");
    }

    /**
     * @param  list<array{0:string,1:array<string,int|string>}>  $workers  mode and arguments, one per process
     * @return list<string> sorted statuses of the workers
     */
    private function race(array $workers): array
    {
        $startAt = microtime(true) + self::PROCESS_START_DELAY;
        $spawned = array_map(fn (array $worker): array => $this->spawn($worker[0], $worker[1], $startAt), $workers);
        $statuses = array_map(fn (array $worker): string => $this->collect($worker), $spawned);
        sort($statuses);

        return $statuses;
    }

    /**
     * @param  array<string,int|string>  $arguments
     * @return array{0:resource,1:array<int,resource>,2:string}
     */
    private function spawn(string $mode, array $arguments, float $startAt): array
    {
        $resultFile = (string) tempnam(sys_get_temp_dir(), 'handoff-cc-');
        $command = implode(' ', array_map('escapeshellarg', [
            PHP_BINARY, base_path('tests/Support/run-supplier-handoff.php'),
            $mode, json_encode($arguments, JSON_THROW_ON_ERROR), $resultFile, (string) $startAt,
        ]));
        $pipes = [];
        $process = proc_open(
            $command,
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            base_path(),
            // The child loads `.env`, which names the developer's own
            // database. These override it so it writes where the test reads.
            ['DB_CONNECTION' => 'mysql', 'DB_DATABASE' => config('database.connections.mysql.database')] + getenv(),
        );
        $this->assertIsResource($process);

        return [$process, $pipes, $resultFile];
    }

    /** @param array{0:resource,1:array<int,resource>,2:string} $worker */
    private function collect(array $worker): string
    {
        [$process, $pipes, $resultFile] = $worker;
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        $raw = (string) file_get_contents($resultFile);
        @unlink($resultFile);
        $this->assertNotSame('', $raw, "a worker wrote no result. stdout={$stdout} stderr={$stderr}");
        $result = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue((bool) ($result['ok'] ?? false), $raw);

        return (string) $result['status'];
    }

    private function truncateEverything(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        foreach (DB::select('SHOW TABLES') as $row) {
            $table = array_values((array) $row)[0];
            if (! in_array($table, self::PRESERVED_TABLES, true)) {
                DB::statement('TRUNCATE TABLE `'.$table.'`');
            }
        }
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
    }
}
