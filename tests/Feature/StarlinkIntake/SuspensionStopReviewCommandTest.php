<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderSyncRun;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\StarlinkOperationEvent as Event;
use App\Modules\Accounts\Services\OperationEvents\StarlinkOperationEventRecorder;
use App\Modules\StarlinkIntake\Console\Commands\ReviewSuspensionStopsCommand as Review;
use App\Modules\StarlinkIntake\Models\ReactivationPaymentFollowUp as FollowUp;
use App\Platform\Audit\AuditEvent;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\SyncsProviderSnapshots;
use Tests\TestCase;

/**
 * `intake:suspension-stop-review`: the read-only list a person works through
 * for the history the suspension fail-safe does not change (owner,
 * 2026-11-15) — an account LEVANT holds stopped on a stop nothing proves
 * somebody made, and a reactivation payment already resting on one.
 *
 * The history is built the way the server before 0.22.0 left it: stops with
 * no `stop_cause`, an outside observation or a stop reading, some behind a
 * pause LEVANT recorded and some behind nothing.
 */
final class SuspensionStopReviewCommandTest extends TestCase
{
    use RefreshDatabase;
    use SyncsProviderSnapshots;

    private User $syncer;

    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2026-11-01 09:00:00');
        $this->syncer = User::factory()->create();
        $this->employee = User::factory()->create();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_it_lists_what_rests_on_an_unproven_stop_and_nothing_proven(): void
    {
        // Held stopped on a stop nothing explains, synced only by an older extension.
        $atRisk = $this->accountHeld('1301', 'إيقاف مؤقت');
        $this->stop($atRisk, Event::OP_EXTERNAL_SERVICE_STATE, null, '0.21.6');
        $this->syncRun($atRisk, '0.21.6');

        // The same, as a stop reading (LEVANT already held it stopped).
        $readingAtRisk = $this->accountHeld('1302', 'إيقاف مؤقت');
        $this->stop($readingAtRisk, Event::OP_SERVICE_STOP_OBSERVED, null, '0.21.6');
        $this->syncRun($readingAtRisk, '0.21.6');
        $this->syncRun($readingAtRisk, '0.22.1');

        // Behind a pause LEVANT recorded: made.
        $paused = $this->accountHeld('1303', 'إيقاف مؤقت');
        $this->pause($paused);
        $this->travel(10)->minutes();
        $this->stop($paused, Event::OP_EXTERNAL_SERVICE_STATE, null, '0.21.6');

        // Read paused (0.22.0 and later): made.
        $readPaused = $this->accountHeld('1304', 'إيقاف مؤقت');
        $this->stop($readPaused, Event::OP_SERVICE_STOP_OBSERVED, Event::STOP_CAUSE_PAUSED, '0.22.1');

        // Unproven, but a suspension was read since: its return owes nothing.
        $covered = $this->accountHeld('1305', 'إيقاف مؤقت');
        $this->stop($covered, Event::OP_EXTERNAL_SERVICE_STATE, null, '0.21.6');
        $this->travel(1)->hours();
        $this->reading($covered, Event::OP_SERVICE_SUSPENSION_UNCONFIRMED_OBSERVED, 'not_reported');

        // Kept as a suspension by #146's server alone: unproven too.
        $keptSuspended = $this->accountHeld('1306', 'إيقاف مؤقت');
        $this->stop($keptSuspended, Event::OP_SERVICE_STOP_OBSERVED, Event::STOP_CAUSE_SUSPENDED, '0.22.0');

        // Back in service after an unproven stop, and a payment already made of it.
        $paid = $this->accountHeld('1307', 'فعال');
        $this->stop($paid, Event::OP_EXTERNAL_SERVICE_STATE, null, '0.21.6');
        $this->travel(1)->days();
        $this->payment($paid, $this->ret($paid));

        // The same, behind a LEVANT pause: a payment on a proven stop.
        $paidProven = $this->accountHeld('1308', 'فعال');
        $this->pause($paidProven);
        $this->travel(10)->minutes();
        $this->stop($paidProven, Event::OP_EXTERNAL_SERVICE_STATE, null, '0.21.6');
        $this->travel(1)->days();
        $this->payment($paidProven, $this->ret($paidProven));

        // Back in service, then stopped again on an unproven stop: the old
        // return is not the current stop, and the current one is at risk.
        $again = $this->accountHeld('1309', 'إيقاف مؤقت');
        $this->pause($again);
        $this->travel(10)->minutes();
        $this->stop($again, Event::OP_EXTERNAL_SERVICE_STATE, null, '0.21.6');
        $this->travel(1)->days();
        $this->ret($again);
        $this->travel(1)->days();
        $this->stop($again, Event::OP_EXTERNAL_SERVICE_STATE, null, '0.21.6');

        // A pause LEVANT recorded only AFTER the stop was read made no stop
        // anybody read: still unproven.
        $pausedLater = $this->accountHeld('1312', 'إيقاف مؤقت');
        $this->stop($pausedLater, Event::OP_EXTERNAL_SERVICE_STATE, null, '0.21.6');
        $this->travel(1)->hours();
        $this->pause($pausedLater);

        // Held stopped by LEVANT's own record, no stop ever read: not this list.
        $this->accountHeld('1310', 'إيقاف مؤقت');

        // An unproven stop on an account LEVANT now holds «فعال» (set by hand
        // since): no return can be observed, so nothing is at risk.
        $activeAgain = $this->accountHeld('1311', 'فعال');
        $this->stop($activeAgain, Event::OP_EXTERNAL_SERVICE_STATE, null, '0.21.6');

        $report = $this->review();

        $this->assertTrue($report['read_only']);
        $rows = collect($report['rows'])->keyBy('account_number');
        $this->assertSame(['1301', '1302', '1306', '1307', '1309', '1312'], collect($report['rows'])->pluck('account_number')->sort()->values()->all());
        $this->assertSame([Review::REVIEW_RETURN_AT_RISK], $rows['1301']['review']);
        $this->assertSame([Event::OP_EXTERNAL_SERVICE_STATE, null, '0.21.6'], [$rows['1301']['stop']['read_as'], $rows['1301']['stop']['stop_cause'], $rows['1301']['stop']['read_by']]);
        $this->assertFalse($rows['1301']['reads_categories'], 'synced only by an older extension');
        $this->assertSame('0.21.6', $rows['1301']['last_sync_version']);
        $this->assertSame([Review::REVIEW_RETURN_AT_RISK], $rows['1302']['review']);
        $this->assertTrue($rows['1302']['reads_categories']);
        $this->assertSame([Review::REVIEW_RETURN_AT_RISK], $rows['1306']['review']);
        $this->assertSame([Review::REVIEW_PAYMENT_ON_UNPROVEN_STOP], $rows['1307']['review']);
        $this->assertSame(Review::STOP_NOT_READ, $rows['1307']['stop']['state'], 'the line is back: no current stop');
        $this->assertSame([[FollowUp::STATUS_OPEN, Review::STOP_UNPROVEN]], array_map(fn (array $p): array => [$p['status'], $p['stop_state']], $rows['1307']['payments']));
        $this->assertSame([Review::REVIEW_RETURN_AT_RISK], $rows['1309']['review']);
        $this->assertSame([Review::REVIEW_RETURN_AT_RISK], $rows['1312']['review']);
        $this->assertSame(['return_at_risk' => 5, 'payment_on_unproven_stop' => 1], $report['by_review']);

        // --all says why the others are not listed.
        $all = collect($this->review(['--all' => true])['rows'])->keyBy('account_number');
        $this->assertSame(Review::STOP_MADE, $all['1303']['stop']['state']);
        $this->assertSame(Event::OP_SERVICE_PAUSE, $all['1303']['stop']['made_by']);
        $this->assertSame(Review::STOP_MADE, $all['1304']['stop']['state']);
        $this->assertSame('stop_cause:paused', $all['1304']['stop']['made_by']);
        $this->assertSame(Review::STOP_SUSPENSION_READ, $all['1305']['stop']['state']);
        $this->assertSame(Event::OP_SERVICE_SUSPENSION_UNCONFIRMED_OBSERVED.':not_reported', $all['1305']['stop']['suspension']);
        $this->assertSame([Review::STOP_MADE], array_column($all['1308']['payments'], 'stop_state'));
        $this->assertSame([], $all['1308']['review']);
        $this->assertFalse($all->has('1310'), 'no stop read: LEVANT\'s own record is not this question');
        $this->assertSame([Review::STOP_UNPROVEN, []], [$all['1311']['stop']['state'], $all['1311']['review']]);
    }

    /**
     * Only an operation that STOPS the line, and stopped it then, makes a stop
     * proven (review of #147). An update Starlink's page made that LEVANT
     * could not classify — a plan change, a contact edit — a pause scheduled
     * for after the stop was read, or a pause cancelled before it, says
     * nothing about who stopped the line: the account is listed, with what
     * LEVANT saw, never left out as a confirmed deliberate stop.
     *
     * @return array<string,array{0:list<array<string,mixed>>,1:list<string>}>
     */
    public static function operationsThatProveNoStop(): array
    {
        return [
            'an unclassified subscription update' => [[['operation' => Event::OP_SUBSCRIPTION_UPDATE]], ['subscription_update']],
            'a pause scheduled for after the stop was read' => [[['operation' => Event::OP_SERVICE_PAUSE, 'details' => ['is_immediate' => false, 'effective_at' => '2026-12-01T00:00:00Z']]], ['service_pause:scheduled_later']],
            'a pause cancelled before the stop' => [[['operation' => Event::OP_SERVICE_PAUSE, 'details' => ['is_immediate' => true]], ['operation' => Event::OP_SERVICE_PAUSE_CANCELLED]], ['service_pause', 'service_pause_cancelled']],
            'a pause whose schedule LEVANT does not know' => [[['operation' => Event::OP_SERVICE_PAUSE]], ['service_pause:schedule_unknown']],
        ];
    }

    /**
     * @param  list<array<string,mixed>>  $operations
     * @param  list<string>  $seen
     */
    #[DataProvider('operationsThatProveNoStop')]
    public function test_an_operation_that_did_not_stop_the_line_leaves_the_stop_unproven(array $operations, array $seen): void
    {
        $account = $this->accountHeld('1301', 'إيقاف مؤقت');
        foreach ($operations as $operation) {
            $this->operation($account, $operation['operation'], $operation['details'] ?? []);
            $this->travel(10)->minutes();
        }
        $this->stop($account, Event::OP_EXTERNAL_SERVICE_STATE, null, '0.21.6');

        $row = collect($this->review()['rows'])->sole();

        $this->assertSame([Review::REVIEW_RETURN_AT_RISK], $row['review'], 'an account at risk was left out as a deliberate stop');
        $this->assertSame([Review::STOP_UNPROVEN, null], [$row['stop']['state'], $row['stop']['made_by']]);
        $this->assertSame($seen, $row['stop']['levant_operations']);
    }

    /**
     * Controls: a pause LEVANT recorded as immediate, or one scheduled for a
     * time the stop was read at or after, is the stop.
     *
     * @return array<string,array{0:array<string,mixed>}>
     */
    public static function pausesThatMadeTheStop(): array
    {
        return [
            'an immediate pause' => [['is_immediate' => true]],
            'a scheduled pause that had landed' => [['is_immediate' => false, 'effective_at' => '2026-11-01T09:05:00Z']],
        ];
    }

    /** @param array<string,mixed> $details */
    #[DataProvider('pausesThatMadeTheStop')]
    public function test_a_pause_that_stopped_the_line_proves_the_stop(array $details): void
    {
        $account = $this->accountHeld('1301', 'إيقاف مؤقت');
        $this->operation($account, Event::OP_SERVICE_PAUSE, $details);
        $this->travel(10)->minutes();
        $this->stop($account, Event::OP_EXTERNAL_SERVICE_STATE, null, '0.21.6');

        $row = collect($this->review(['--all' => true])['rows'])->sole();

        $this->assertSame([Review::STOP_MADE, Event::OP_SERVICE_PAUSE, []], [$row['stop']['state'], $row['stop']['made_by'], $row['review']]);
    }

    /**
     * A stop read paused or ended after a suspension clears it, as the payment
     * rule does — read fresh, clearly after it. A read delivered long after it
     * was made does not (review of #147).
     */
    public function test_a_stop_somebody_made_after_the_suspension_is_made_again(): void
    {
        $account = $this->accountHeld('1301', 'إيقاف مؤقت');
        $this->stop($account, Event::OP_EXTERNAL_SERVICE_STATE, null, '0.21.6');
        $this->travel(1)->hours();
        $this->reading($account, Event::OP_SERVICE_BILLING_SUSPENSION_OBSERVED, 'billing_category');
        $this->travel(1)->hours();
        $this->stop($account, Event::OP_SERVICE_STOP_OBSERVED, Event::STOP_CAUSE_INACTIVE, '0.22.1', CarbonImmutable::now()->subMinutes(59));

        $stale = collect($this->review(['--all' => true])['rows'])->sole();
        $this->assertSame(Review::STOP_SUSPENSION_READ, $stale['stop']['state'], 'a read made long before LEVANT received it ordered the stop');

        $this->travel(1)->hours();
        $this->stop($account, Event::OP_SERVICE_STOP_OBSERVED, Event::STOP_CAUSE_INACTIVE, '0.22.1');

        $row = collect($this->review(['--all' => true])['rows'])->sole();

        $this->assertSame(Review::STOP_MADE, $row['stop']['state']);
        $this->assertSame([], $row['review']);
    }

    /**
     * It reads, and only reads: every statement is a SELECT, and nothing it
     * could touch changed — no status, event, payment or audit row.
     */
    public function test_it_writes_nothing(): void
    {
        $account = $this->accountHeld('1301', 'إيقاف مؤقت');
        $this->stop($account, Event::OP_EXTERNAL_SERVICE_STATE, null, '0.21.6');
        $paid = $this->accountHeld('1307', 'فعال');
        $this->stop($paid, Event::OP_EXTERNAL_SERVICE_STATE, null, '0.21.6');
        $this->travel(1)->days();
        $this->payment($paid, $this->ret($paid));
        $before = $this->counts();

        $statements = [];
        DB::listen(function (QueryExecuted $query) use (&$statements): void {
            $statements[] = $query->sql;
        });
        $this->assertSame(0, Artisan::call('intake:suspension-stop-review'));
        $this->assertSame(0, Artisan::call('intake:suspension-stop-review', ['--json' => true, '--all' => true]));

        $this->assertNotEmpty($statements, 'the listener saw nothing: the check would pass on anything');
        foreach ($statements as $sql) {
            $this->assertMatchesRegularExpression('/^\s*select\b/i', $sql, "a statement that is not a read: {$sql}");
        }
        $this->assertSame($before, $this->counts());
        $this->assertSame('إيقاف مؤقت', $account->fresh()->service_status);
    }

    public function test_the_table_names_the_review_and_says_it_is_read_only(): void
    {
        $account = $this->accountHeld('1301', 'إيقاف مؤقت');
        $this->stop($account, Event::OP_EXTERNAL_SERVICE_STATE, null, '0.21.6');

        Artisan::call('intake:suspension-stop-review');
        $output = Artisan::output();

        $this->assertStringContainsString('Read-only', $output);
        $this->assertStringContainsString('return_at_risk: 1', $output);
        $this->assertStringContainsString('1301', $output);
        $this->assertStringNotContainsString('CUSTOMER', $output, 'the review needs no customer name');
    }

    /** @return array<string,int> */
    private function counts(): array
    {
        return [
            'events' => Event::query()->count(),
            'payments' => FollowUp::query()->count(),
            'audit' => AuditEvent::query()->count(),
            'runs' => ProviderSyncRun::query()->count(),
            'stopped' => StarlinkAccount::query()->where('service_status', 'إيقاف مؤقت')->count(),
        ];
    }

    /**
     * @param  array<string,mixed>  $options
     * @return array<string,mixed>
     */
    private function review(array $options = []): array
    {
        $this->assertSame(0, Artisan::call('intake:suspension-stop-review', ['--json' => true] + $options));

        return json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function accountHeld(string $number, string $status): StarlinkAccount
    {
        return $this->account($number, ['service_status' => $status, 'account_name' => 'CUSTOMER '.$number]);
    }

    /**
     * A stop as a sync kept it — before 0.22.0 with no cause; since, with the
     * cause and when the browser read it (now, unless `$readAt` says).
     */
    private function stop(StarlinkAccount $account, string $operation, ?string $cause, string $version, ?CarbonImmutable $readAt = null): Event
    {
        $outside = $operation === Event::OP_EXTERNAL_SERVICE_STATE;

        return app(StarlinkOperationEventRecorder::class)->record(
            eventUuid: (string) Str::uuid(),
            operation: $operation,
            source: Event::SOURCE_PROVIDER_SYNC,
            result: Event::RESULT_OBSERVED,
            account: $account,
            observedBy: $this->syncer,
            previousValue: $outside ? 'فعال' : null,
            newValue: 'إيقاف مؤقت',
            extensionVersion: $version,
            details: [
                'sync_operation_id' => (string) Str::uuid(),
                'stop_cause' => $cause,
                'read_at' => $cause === null ? null : ($readAt ?? CarbonImmutable::now())->utc()->toIso8601ZuluString(),
            ],
        );
    }

    /** The line observed back in service. */
    private function ret(StarlinkAccount $account): Event
    {
        return app(StarlinkOperationEventRecorder::class)->record(
            eventUuid: (string) Str::uuid(),
            operation: Event::OP_EXTERNAL_SERVICE_STATE,
            source: Event::SOURCE_PROVIDER_SYNC,
            result: Event::RESULT_OBSERVED,
            account: $account,
            observedBy: $this->syncer,
            previousValue: 'إيقاف مؤقت',
            newValue: 'فعال',
            extensionVersion: '0.21.6',
            details: ['sync_operation_id' => (string) Str::uuid()],
        );
    }

    private function reading(StarlinkAccount $account, string $operation, string $evidence): void
    {
        app(StarlinkOperationEventRecorder::class)->record(
            eventUuid: (string) Str::uuid(),
            operation: $operation,
            source: Event::SOURCE_PROVIDER_SYNC,
            result: Event::RESULT_OBSERVED,
            account: $account,
            observedBy: $this->syncer,
            extensionVersion: '0.22.1',
            details: ['sync_operation_id' => (string) Str::uuid(), 'suspension_evidence' => $evidence],
        );
    }

    private function pause(StarlinkAccount $account): void
    {
        $this->operation($account, Event::OP_SERVICE_PAUSE, ['is_immediate' => true]);
    }

    /**
     * An operation an employee made, as the Extension reported it.
     *
     * @param  array<string,mixed>  $details
     */
    private function operation(StarlinkAccount $account, string $operation, array $details = []): void
    {
        app(StarlinkOperationEventRecorder::class)->record(
            eventUuid: (string) Str::uuid(),
            operation: $operation,
            source: Event::SOURCE_STARLINK_UI,
            result: Event::RESULT_SUCCESS,
            account: $account,
            performedBy: $this->employee,
            extensionVersion: '0.21.6',
            details: $details,
        );
    }

    private function payment(StarlinkAccount $account, Event $return): void
    {
        (new FollowUp)->forceFill([
            'starlink_account_id' => $account->id,
            'account_number' => $account->account_number,
            'starlink_operation_event_id' => $return->id,
            'evidence' => FollowUp::EVIDENCE_OBSERVED,
            'confirmation' => FollowUp::CONFIRMED_BY_OBSERVATION,
            'observed_by_user_id' => $this->syncer->id,
            'reactivated_at' => now(),
            'reactivated_on' => now()->toDateString(),
            'payment_due_date' => now()->subDays(5)->toDateString(),
            'business_timezone' => 'Asia/Damascus',
            'origin' => FollowUp::ORIGIN_NONE,
            'status' => FollowUp::STATUS_OPEN,
            'action_token_hash' => hash('sha256', (string) Str::uuid()),
        ])->save();
    }

    private function syncRun(StarlinkAccount $account, string $version): void
    {
        (new ProviderSyncRun)->forceFill([
            'client_operation_id' => (string) Str::uuid(),
            'actor_user_id' => $this->syncer->id,
            'snapshot_digest' => hash('sha256', (string) Str::uuid()),
            'mode' => 'live',
            'status' => ProviderSyncRun::STATUS_COMPLETED,
            'outcome' => 'exact_match',
            'starlink_account_id' => $account->id,
            'extension_version' => $version,
            'started_at' => now(),
            'completed_at' => now(),
        ])->save();
        $this->travel(1)->minutes();
    }
}
