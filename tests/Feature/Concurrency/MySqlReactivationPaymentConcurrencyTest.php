<?php

declare(strict_types=1);

namespace Tests\Feature\Concurrency;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\StarlinkOperationEvent as Event;
use App\Modules\Accounts\Services\OperationEvents\ClientOperationTime;
use App\Modules\Accounts\Services\OperationEvents\StarlinkOperationEventRecorder;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\ReactivationPaymentFollowUp as FollowUp;
use App\Modules\StarlinkIntake\Models\ReactivationPaymentFollowUpDelivery as Delivery;
use App\Modules\StarlinkIntake\Services\ReactivationPayment\ReactivationPaymentFollowUpService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\TestCase;

/**
 * Reactivation payment follow-ups under genuine concurrency, on MySQL.
 *
 * SQLite takes turns on one connection, so it cannot show that
 * `UNIQUE (starlink_operation_event_id)` and the account row lock — not the
 * order a test happened to run things in — are what keep a retried event, a
 * sync of the same operation and the Extension's own report from owing a
 * payment twice, and two «تم الدفع» presses from completing it twice. These
 * run as separate OS processes released together.
 *
 * The workers run on the real clock, so every date here is relative to it:
 * the due date is three days before the reactivation each test records.
 */
final class MySqlReactivationPaymentConcurrencyTest extends TestCase
{
    private const PROCESS_START_DELAY = 1.5;

    /** @var list<string> */
    private const PRESERVED_TABLES = ['migrations', 'platform_permissions', 'platform_role_permissions'];

    private static bool $migrated = false;

    private User $employee;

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
        $this->app->instance(IntakeTelegramClient::class, new FakeIntakeTelegramClient);

        (new IntakeBotSetting)->forceFill([
            'id' => IntakeBotSetting::SINGLETON_ID,
            'activation_group_chat_id' => '-1001', 'activation_group_topic_id' => 10,
            'billing_group_chat_id' => '-1002', 'billing_group_topic_id' => 20,
        ])->save();
        $company = Classification::create(['name' => 'شركة الشام']);
        $operatorUser = User::factory()->create(['telegram_chat_id' => '881300']);
        $operator = IntakeOperator::create(['user_id' => $operatorUser->id, 'telegram_id' => '881300', 'is_active' => true]);
        $operator->assignedClassifications()->sync([$company->id]);
        User::factory()->create()->forceFill(['role' => User::ROLE_BILLING, 'telegram_chat_id' => '881900'])->save();
        $this->employee = User::factory()->create();

        $this->account = StarlinkAccount::createWithNumber(['account_number' => '1300', 'type' => 'legacy']);
        $this->account->forceFill([
            'device_type' => 'standard', 'service_status' => 'إيقاف مؤقت',
            'payment_due_date' => CarbonImmutable::now('Europe/Istanbul')->subDays(3)->format('Y-m-d'),
            'classification_id' => $company->id,
        ])->saveQuietly();
        IntakeSubmission::create([
            'reference' => 'RACER1', 'command' => 'stopped_device_reactivation',
            'identifier_type' => 'account_number', 'identifier_value' => '1300',
            'sender_telegram_id' => '881100', 'status' => 'pending', 'approval_status' => 'not_required',
            'priority' => 'normal', 'payload' => [], 'classification_id' => $company->id,
            'owner_operator_id' => $operator->id,
        ])->forceFill(['created_at' => now()->subHour()])->saveQuietly();
    }

    public function test_the_suite_is_actually_running_against_mysql(): void
    {
        $this->assertSame('mysql', DB::getDriverName());
    }

    /** A retried report, or two deliveries of one event: one payment owed. */
    public function test_two_workers_considering_the_same_reactivation_owe_one_payment(): void
    {
        foreach (range(1, 3) as $round) {
            if ($round > 1) {
                $this->truncateFollowUps();
            }
            $event = $this->readBack();

            $statuses = $this->race([['consider-event', ['event' => $event->id]], ['consider-event', ['event' => $event->id]]]);

            $this->assertSame(['created', 'none'], $statuses, "round {$round}");
            $this->assertSame(1, FollowUp::query()->count(), "round {$round}");
            $this->assertSame(1, Delivery::query()->count(), "round {$round}");
        }
    }

    /** The Extension's own report and the sync it triggers, landing together. */
    public function test_the_report_and_its_sync_at_once_owe_one_payment(): void
    {
        foreach (range(1, 3) as $round) {
            if ($round > 1) {
                $this->truncateFollowUps();
            }
            $correlation = (string) Str::uuid();
            $event = $this->readBack($correlation);

            $this->race([
                ['consider-event', ['event' => $event->id]],
                ['consider-sync', ['account' => $this->account->id, 'actor' => $this->employee->id, 'correlation' => $correlation, 'operation' => (string) Str::uuid()]],
            ]);

            $this->assertSame(1, FollowUp::query()->count(), "round {$round}");
            $this->assertSame($event->id, FollowUp::query()->sole()->starlink_operation_event_id);
        }
    }

    /**
     * The pairing of two pieces of evidence for one return runs under the
     * account's row lock — deterministically, not by timing. The test holds
     * the lock, as a live sync does while it creates the follow-up for what it
     * observed; the Extension's late report must WAIT for it, and then find
     * that follow-up and owe nothing. Without the lock it would have looked
     * before the sync's follow-up existed and owed a second payment.
     */
    public function test_a_late_report_waits_for_the_sync_holding_the_account_and_owes_nothing_twice(): void
    {
        $reactivation = $this->readBack(at: CarbonImmutable::now()->subHours(2));
        $observation = app(StarlinkOperationEventRecorder::class)->record(
            (string) Str::uuid(), Event::OP_EXTERNAL_SERVICE_STATE, Event::SOURCE_PROVIDER_SYNC, Event::RESULT_OBSERVED,
            account: $this->account, observedBy: $this->employee, previousValue: 'إيقاف مؤقت', newValue: 'فعال',
        );

        DB::beginTransaction();
        StarlinkAccount::query()->lockForUpdate()->findOrFail($this->account->id);
        $worker = $this->spawn('consider-event', ['event' => $reactivation->id], microtime(true));
        $this->awaitLockWait();
        // What the sync would have created for its observation, still under its lock.
        $followUp = new FollowUp;
        $followUp->forceFill([
            'starlink_account_id' => $this->account->id, 'account_number' => '1300',
            'starlink_operation_event_id' => $observation->id, 'evidence' => FollowUp::EVIDENCE_OBSERVED,
            'confirmation' => FollowUp::CONFIRMED_BY_OBSERVATION, 'observed_by_user_id' => $this->employee->id,
            'reactivated_at' => $observation->occurred_at, 'reactivated_on' => $observation->occurred_at->copy()->setTimezone('Europe/Istanbul')->format('Y-m-d'),
            'payment_due_date' => $this->account->payment_due_date, 'business_timezone' => 'Europe/Istanbul',
            'origin' => FollowUp::ORIGIN_NONE, 'status' => FollowUp::STATUS_OPEN,
            'action_token_hash' => hash('sha256', Str::random(40)),
        ])->save();
        DB::commit();

        $this->assertSame('none', $this->collect($worker), 'the late report found the sync\'s follow-up once the lock was free');
        $this->assertSame(1, FollowUp::query()->count());
    }

    public function test_two_supplier_presses_complete_once_and_owe_one_notice(): void
    {
        $telegram = new FakeIntakeTelegramClient;
        $this->app->instance(IntakeTelegramClient::class, $telegram);
        app(ReactivationPaymentFollowUpService::class)->considerRecordedReactivation($this->readBack());
        $token = substr((string) ($telegram->lastRenderedCallbacks('-1001')[0] ?? ''), 6);
        $this->assertNotSame('', $token);
        $press = ['complete', ['token' => $token, 'chat' => '881900']];

        $statuses = $this->race([$press, $press]);

        $this->assertSame(['completed', 'completed_already'], $statuses);
        $this->assertSame(FollowUp::STATUS_COMPLETED, FollowUp::query()->sole()->status);
        $this->assertSame(1, Delivery::query()->where('recipient', Delivery::TO_OPERATOR)->count());
    }

    // ---- helpers -------------------------------------------------------------

    /** A reactivation the Extension read back, recorded with a time LEVANT trusts. */
    private function readBack(?string $correlation = null, ?CarbonImmutable $at = null): Event
    {
        $iso = static fn (CarbonImmutable $t): string => $t->utc()->format('Y-m-d\TH:i:s.v\Z');
        $now = CarbonImmutable::now();

        return app(StarlinkOperationEventRecorder::class)->record(
            (string) Str::uuid(), Event::OP_SERVICE_REACTIVATE, Event::SOURCE_EXTENSION, Event::RESULT_SUCCESS,
            account: $this->account,
            performedBy: $this->employee,
            correlationId: $correlation,
            details: ['verification' => 'verified', 'reactivation_path' => 'ended_line'],
            clientTime: ClientOperationTime::assess($iso($at ?? $now), $iso($now), $now),
        );
    }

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
        DB::rollBack();
        $this->fail('the worker never waited on the account lock');
    }

    private function truncateFollowUps(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        DB::statement('TRUNCATE TABLE `intake_reactivation_payment_followup_deliveries`');
        DB::statement('TRUNCATE TABLE `intake_reactivation_payment_followups`');
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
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
        $resultFile = (string) tempnam(sys_get_temp_dir(), 'rpf-cc-');
        $command = implode(' ', array_map('escapeshellarg', [
            PHP_BINARY, base_path('tests/Support/run-reactivation-payment.php'),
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
