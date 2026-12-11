<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\ProviderReconciliationCase;
use App\Modules\Accounts\Models\ProviderSyncRun;
use App\Modules\Accounts\Services\ProviderSync\ProviderSnapshot;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncMode;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncOutcome;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncRejected;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncResult;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncRunStore;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncService;
use App\Modules\Accounts\ValueObjects\BillingAccountKey;
use App\Platform\Audit\AuditEvent;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Concerns\SyncsProviderSnapshots;
use Tests\TestCase;

/**
 * The operation around the decision: modes, retries, the work item, what is
 * recorded and what the person is told.
 */
final class ProviderSyncRunTest extends TestCase
{
    use RefreshDatabase;
    use SyncsProviderSnapshots;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2026-09-20 10:00:00');
        $this->actor = User::factory()->admin()->create();
        $this->bindFakeSyncAccess();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    // ---- modes ----------------------------------------------------------------

    public function test_off_refuses_before_anything_is_recorded(): void
    {
        $account = $this->account('1300', ['account_name' => 'OLD']);

        $this->assertRejected(ProviderSyncRejected::DISABLED, fn () => $this->sync($this->actor, $this->snapshot(), ProviderSyncMode::OFF));

        $this->assertSame(0, ProviderSyncRun::query()->count());
        $this->assertSame('OLD', $account->fresh()->account_name);
    }

    public function test_an_unrecognised_mode_is_off(): void
    {
        $this->account('1300');

        $this->assertRejected(ProviderSyncRejected::DISABLED, fn () => $this->sync($this->actor, $this->snapshot(), 'LIVE'));
    }

    public function test_the_configured_mode_fails_closed(): void
    {
        config(['starlink_helper.provider_sync.mode' => null]);
        $this->assertSame(ProviderSyncMode::OFF, ProviderSyncMode::current());

        config(['starlink_helper.provider_sync.mode' => 'shadow']);
        $this->assertSame(ProviderSyncMode::SHADOW, ProviderSyncMode::current());
    }

    public function test_a_person_who_may_not_operate_is_refused_before_anything_is_recorded(): void
    {
        $this->mayOperate = false;
        $this->account('1300');

        $this->assertRejected(ProviderSyncRejected::FORBIDDEN, fn () => $this->sync($this->actor, $this->snapshot()));

        $this->assertSame(0, ProviderSyncRun::query()->count());
    }

    public function test_shadow_reaches_the_live_decision_and_writes_nothing(): void
    {
        $account = $this->account('1300', ['account_name' => 'OLD', 'service_status' => ServiceStatus::Suspended->value]);
        $task = $this->pendingTask($account);
        $before = $account->fresh()->getAttributes();

        $shadow = $this->sync($this->actor, $this->snapshot(), ProviderSyncMode::SHADOW);

        $this->assertSame(ProviderSyncOutcome::SAFE_PROVIDER_UPDATE, $shadow->outcome);
        $this->assertFalse($shadow->applied);
        $this->assertSame(ProviderSyncResult::TASK_WOULD_COMPLETE, $shadow->task);
        $this->assertSame($before, $account->fresh()->getAttributes());
        $this->assertSame(ActivationDataEntryTask::STATUS_PENDING, $task->fresh()->status);
        $this->assertSame(1, AuditEvent::query()->where('action', 'provider_sync.shadow_evaluated')->count());
        $this->assertSame(0, AuditEvent::query()->where('action', 'provider_sync.synced')->count());
        $this->assertSame(0, AuditEvent::query()->where('action', 'like', 'account.service_status%')->count());

        $live = $this->sync($this->actor, $this->snapshot());

        $this->assertSame($shadow->outcome, $live->outcome);
        $this->assertSame(
            array_column($shadow->changes, 'field'),
            array_column($live->changes, 'field'),
        );
        $this->assertTrue($live->applied);
    }

    public function test_shadow_keeps_review_cases(): void
    {
        $this->account('1300');
        $this->account('1301', ['serial_number' => self::SERIAL]);

        $result = $this->sync($this->actor, $this->snapshot(), ProviderSyncMode::SHADOW);

        $this->assertSame(ProviderSyncOutcome::NUMBER_COLLISION, $result->outcome);
        $this->assertSame(1, ProviderReconciliationCase::query()->count());
    }

    // ---- the data-entry work item ---------------------------------------------

    public function test_a_clean_live_sync_completes_the_pending_item(): void
    {
        $account = $this->account('1300');
        $task = $this->pendingTask($account);

        $result = $this->sync($this->actor, $this->snapshot());

        $this->assertSame(ProviderSyncResult::TASK_COMPLETED, $result->task);
        $task->refresh();
        $this->assertSame(ActivationDataEntryTask::STATUS_COMPLETED, $task->status);
        $this->assertSame((int) $this->actor->id, (int) $task->completed_by_user_id);
    }

    public function test_the_newest_pending_item_is_the_one_completed(): void
    {
        $account = $this->account('1300');
        $older = $this->pendingTask($account);
        $newer = $this->pendingTask($account);

        $this->sync($this->actor, $this->snapshot());

        $this->assertSame(ActivationDataEntryTask::STATUS_PENDING, $older->fresh()->status);
        $this->assertSame(ActivationDataEntryTask::STATUS_COMPLETED, $newer->fresh()->status);
    }

    public function test_a_no_op_sync_still_completes_the_pending_item(): void
    {
        $account = $this->account('1300');
        $this->sync($this->actor, $this->snapshot());
        $task = $this->pendingTask($account);

        $result = $this->sync($this->actor, $this->snapshot());

        $this->assertSame(ProviderSyncOutcome::EXACT_MATCH, $result->outcome);
        $this->assertSame(ProviderSyncResult::TASK_COMPLETED, $result->task);
        $this->assertSame(ActivationDataEntryTask::STATUS_COMPLETED, $task->fresh()->status);
    }

    public function test_sync_runs_with_no_item_at_all(): void
    {
        $this->account('1300');

        $result = $this->sync($this->actor, $this->snapshot());

        $this->assertSame(ProviderSyncOutcome::SAFE_PROVIDER_UPDATE, $result->outcome);
        $this->assertSame(ProviderSyncResult::TASK_NONE, $result->task);
    }

    public function test_a_completed_item_is_never_reopened_or_restamped(): void
    {
        $account = $this->account('1300');
        $task = $this->pendingTask($account);
        $other = User::factory()->create();
        $task->forceFill([
            'status' => ActivationDataEntryTask::STATUS_COMPLETED,
            'completed_at' => '2026-09-01 08:00:00',
            'completed_by_user_id' => $other->id,
        ])->save();

        $result = $this->sync($this->actor, $this->snapshot());

        $this->assertSame(ProviderSyncResult::TASK_ALREADY_COMPLETED, $result->task);
        $task->refresh();
        $this->assertSame(ActivationDataEntryTask::STATUS_COMPLETED, $task->status);
        $this->assertSame((int) $other->id, (int) $task->completed_by_user_id);
        $this->assertSame('2026-09-01 08:00:00', $task->completed_at->format('Y-m-d H:i:s'));
    }

    public function test_a_conflict_leaves_the_item_pending(): void
    {
        $account = $this->account('1300');
        $this->account('1301', ['serial_number' => self::SERIAL]);
        $task = $this->pendingTask($account);

        $result = $this->sync($this->actor, $this->snapshot());

        $this->assertSame(ProviderSyncOutcome::NUMBER_COLLISION, $result->outcome);
        $this->assertSame(ProviderSyncResult::TASK_LEFT_PENDING, $result->task);
        $this->assertSame(ActivationDataEntryTask::STATUS_PENDING, $task->fresh()->status);
    }

    // ---- idempotency ------------------------------------------------------------

    public function test_the_same_operation_replays_its_answer_and_writes_once(): void
    {
        $account = $this->account('1300', ['account_name' => 'OLD']);
        $payload = $this->payload();

        $first = $this->sync($this->actor, $this->snapshotFrom($payload));
        $account->forceFill(['account_name' => 'EDITED SINCE'])->saveQuietly();
        $second = $this->sync($this->actor, $this->snapshotFrom($payload));

        $this->assertFalse($first->replayed);
        $this->assertTrue($second->replayed);
        $this->assertSame($first->outcome, $second->outcome);
        $this->assertSame(array_column($first->changes, 'field'), array_column($second->changes, 'field'));
        // A replay reads the stored answer; it never re-applies.
        $this->assertSame('EDITED SINCE', $account->fresh()->account_name);
        $this->assertSame(1, ProviderSyncRun::query()->count());
        $this->assertSame(1, AuditEvent::query()->where('action', 'provider_sync.synced')->count());
    }

    public function test_a_retry_that_reread_the_same_evidence_later_is_still_a_replay(): void
    {
        $this->account('1300');
        $payload = $this->payload();

        $this->sync($this->actor, $this->snapshotFrom($payload));
        $again = $this->sync($this->actor, $this->snapshotFrom(['observed_at' => '2026-09-20T09:03:00Z', 'extension_version' => '0.6.1'] + $payload));

        $this->assertTrue($again->replayed);
    }

    public function test_the_same_operation_with_different_evidence_is_refused(): void
    {
        $this->account('1300');
        $payload = $this->payload();
        $this->sync($this->actor, $this->snapshotFrom($payload));

        $changed = $payload;
        $changed['service_line']['subscription']['active'] = false;

        $this->assertRejected(ProviderSyncRejected::OPERATION_REUSED, fn () => $this->sync($this->actor, $this->snapshotFrom($changed)));
    }

    public function test_the_same_operation_from_another_person_is_refused(): void
    {
        $account = $this->account('1300');
        $payload = $this->payload();
        $this->sync($this->actor, $this->snapshotFrom($payload));
        $account->forceFill(['account_name' => 'EDITED SINCE'])->saveQuietly();

        $this->assertRejected(
            ProviderSyncRejected::OPERATION_REUSED,
            fn () => $this->sync(User::factory()->admin()->create(), $this->snapshotFrom($payload)),
        );
        $this->assertSame('EDITED SINCE', $account->fresh()->account_name);
    }

    public function test_an_operation_still_running_is_in_progress(): void
    {
        $this->account('1300');
        $snapshot = $this->snapshot();
        app(ProviderSyncRunStore::class)->claim($snapshot->clientOperationId, $this->actor, $snapshot->digest(), ProviderSyncMode::LIVE, '0.6.0');

        $this->assertRejected(ProviderSyncRejected::IN_PROGRESS, fn () => $this->sync($this->actor, $snapshot));
    }

    public function test_an_abandoned_operation_may_be_taken_over(): void
    {
        $account = $this->account('1300');
        $snapshot = $this->snapshot();
        $claim = app(ProviderSyncRunStore::class)->claim($snapshot->clientOperationId, $this->actor, $snapshot->digest(), ProviderSyncMode::LIVE, '0.6.0');
        $claim->run?->forceFill(['started_at' => now()->subSeconds(ProviderSyncRunStore::STALE_AFTER_SECONDS + 1)])->save();

        $result = $this->sync($this->actor, $snapshot);

        $this->assertSame(ProviderSyncOutcome::SAFE_PROVIDER_UPDATE, $result->outcome);
        $this->assertSame(self::SERIAL, $account->fresh()->serial_number);
        $this->assertSame(1, ProviderSyncRun::query()->count());
    }

    public function test_a_failed_operation_leaves_nothing_and_may_run_again(): void
    {
        $account = $this->account('1300', ['account_name' => 'OLD']);
        $task = $this->pendingTask($account);
        $snapshot = $this->snapshot();

        // Fails at the last step inside the transaction, after the writer
        // and the work item have both run.
        ProviderSyncRun::saving(static function (ProviderSyncRun $run): void {
            if ($run->status === ProviderSyncRun::STATUS_COMPLETED) {
                throw new RuntimeException('run store down');
            }
        });

        try {
            $this->sync($this->actor, $snapshot);
            $this->fail('the failure was swallowed');
        } catch (RuntimeException $e) {
            $this->assertSame('run store down', $e->getMessage());
        }

        $this->assertSame('OLD', $account->fresh()->account_name);
        $this->assertSame(ActivationDataEntryTask::STATUS_PENDING, $task->fresh()->status);
        $this->assertSame(0, AuditEvent::query()->where('action', 'like', 'provider_sync.%')->count());
        $this->assertSame(ProviderSyncRun::STATUS_FAILED, ProviderSyncRun::query()->sole()->status);

        ProviderSyncRun::flushEventListeners();
        $result = $this->sync($this->actor, $snapshot);

        $this->assertSame(ProviderSyncOutcome::SAFE_PROVIDER_UPDATE, $result->outcome);
        $this->assertSame('CUSTOMER NAME', $account->fresh()->account_name);
    }

    public function test_a_new_operation_over_current_data_is_a_no_op(): void
    {
        $account = $this->account('1300');
        $this->sync($this->actor, $this->snapshot());
        $updatedAt = $account->fresh()->updated_at;

        $again = $this->sync($this->actor, $this->snapshot());

        $this->assertSame(ProviderSyncOutcome::EXACT_MATCH, $again->outcome);
        $this->assertFalse($again->applied);
        $this->assertSame([], $again->changes);
        $this->assertEquals($updatedAt, $account->fresh()->updated_at);
    }

    // ---- what is recorded, and what is said ----------------------------------------

    public function test_the_run_and_the_audit_carry_names_never_values(): void
    {
        $this->account('1300', ['account_name' => 'OLD']);
        $snapshot = $this->snapshot();

        $this->sync($this->actor, $snapshot);

        $run = ProviderSyncRun::query()->sole();
        $this->assertSame(ProviderSyncRun::STATUS_COMPLETED, $run->status);
        $this->assertSame(ProviderSyncOutcome::SAFE_PROVIDER_UPDATE, $run->outcome);
        $this->assertSame('1300', $run->provider_account_number);
        $this->assertContains('serial_number', $run->changed_fields);
        $this->assertSame('2026-09-20 09:00:00', $run->observed_at?->utc()->format('Y-m-d H:i:s'));

        $audit = AuditEvent::query()->where('action', 'provider_sync.synced')->sole();
        $this->assertSame($snapshot->clientOperationId, $audit->metadata['operation_id']);

        $stored = json_encode([$run->getAttributes(), $audit->metadata], JSON_UNESCAPED_UNICODE);
        foreach ([self::SERIAL, self::KIT, self::UT, self::ACC, 'CUSTOMER NAME', 'ahmadsyria1300@shamstar.site', '130.00'] as $value) {
            $this->assertStringNotContainsString($value, (string) $stored, $value.' reached the run or the audit row');
        }
    }

    public function test_a_refusal_is_audited_as_denied_with_its_reason(): void
    {
        $this->account('1300');
        $other = $this->account('1301', ['serial_number' => self::SERIAL]);

        $this->sync($this->actor, $this->snapshot());

        $audit = AuditEvent::query()->where('action', 'provider_sync.refused')->sole();
        $this->assertSame('denied', $audit->result);
        $this->assertSame(ProviderSyncOutcome::NUMBER_COLLISION, $audit->metadata['reason']);
        $this->assertSame([(int) $other->id], $audit->metadata['related_account_ids']);
    }

    public function test_an_account_the_person_may_not_operate_reads_as_not_found(): void
    {
        $account = $this->account('1300', ['account_name' => 'OLD']);
        $task = $this->pendingTask($account);
        $this->operableAccountIds = [];

        $result = $this->sync($this->actor, $this->snapshot());

        $this->assertSame(ProviderSyncOutcome::ACCOUNT_NOT_FOUND, $result->outcome);
        $this->assertNull($result->account);
        $this->assertSame([], $result->warnings);
        $this->assertSame(ProviderSyncResult::TASK_NONE, $result->task);
        $this->assertSame('OLD', $account->fresh()->account_name);
        $this->assertSame(ActivationDataEntryTask::STATUS_PENDING, $task->fresh()->status);
        // The truth is kept for an administrator.
        $this->assertSame(ProviderSyncOutcome::ACCOUNT_OUTSIDE_ACCESS, ProviderSyncRun::query()->sole()->outcome);
        $this->assertSame(ProviderSyncOutcome::ACCOUNT_OUTSIDE_ACCESS, $result->recordedOutcome);
    }

    public function test_the_other_account_in_a_conflict_is_named_only_when_the_person_may_know_it(): void
    {
        $this->account('1300');
        $other = $this->account('1301', ['serial_number' => self::SERIAL]);

        $this->identifiableAccountIds = [];
        $hidden = $this->sync($this->actor, $this->snapshot());

        $this->identifiableAccountIds = [(int) $other->id];
        $shown = $this->sync($this->actor, $this->snapshot());

        $this->assertSame([['account_number' => null]], $hidden->conflict['accounts']);
        $this->assertSame([['account_number' => '1301']], $shown->conflict['accounts']);
        $this->assertStringNotContainsString('1301', (string) json_encode($hidden->toArray()));
    }

    public function test_the_plan_value_is_named_but_not_shown_without_the_financial_permission(): void
    {
        $this->account('1300', ['financial_value_amount' => '65.00']);
        $employee = User::factory()->create();

        $result = $this->sync($employee, $this->snapshot());

        $plan = collect($result->changes)->firstWhere('field', 'financial_value_amount');
        $this->assertSame(['field' => 'financial_value_amount'], $plan);
        $name = collect($result->changes)->firstWhere('field', 'account_name');
        $this->assertSame('CUSTOMER NAME', $name['to']);
    }

    public function test_the_plan_value_is_shown_to_a_financial_reader(): void
    {
        $this->account('1300', ['financial_value_amount' => '65.00']);

        $result = $this->sync($this->actor, $this->snapshot());

        $this->assertSame(
            ['field' => 'financial_value_amount', 'from' => '65.00', 'to' => '130.00'],
            collect($result->changes)->firstWhere('field', 'financial_value_amount'),
        );
    }

    public function test_a_replay_never_carries_values(): void
    {
        $this->account('1300', ['account_name' => 'OLD']);
        $payload = $this->payload();
        $this->sync($this->actor, $this->snapshotFrom($payload));

        $replay = $this->sync($this->actor, $this->snapshotFrom($payload));

        $this->assertSame(['field' => 'account_name'], collect($replay->changes)->firstWhere('field', 'account_name'));
    }

    // ---- review cases ---------------------------------------------------------

    public function test_the_same_finding_twice_is_one_case_seen_twice(): void
    {
        $this->account('1300');
        $this->account('1301', ['serial_number' => self::SERIAL]);

        $first = $this->sync($this->actor, $this->snapshot());
        $second = $this->sync($this->actor, $this->snapshot());

        $case = ProviderReconciliationCase::query()->sole();
        $this->assertSame(2, $case->occurrences);
        $this->assertSame(ProviderReconciliationCase::STATUS_OPEN, $case->status);
        $this->assertTrue($first->reviewCaseOpened);
        $this->assertFalse($second->reviewCaseOpened);
    }

    public function test_a_different_finding_is_a_different_case(): void
    {
        $this->account('1300');
        $this->account('1301', ['serial_number' => self::SERIAL]);
        $this->sync($this->actor, $this->snapshot());

        $this->sync($this->actor, $this->snapshot([
            'service_line' => $this->terminal(['dish_serial_number' => self::SERIAL, 'kit_number' => 'KIT000000000ZZ']),
        ]));

        $this->assertSame(2, ProviderReconciliationCase::query()->count());
    }

    public function test_a_case_holds_no_browser_data(): void
    {
        $this->account('1301', ['serial_number' => self::SERIAL]);

        $this->sync($this->actor, $this->snapshot());

        $stored = (string) json_encode(ProviderReconciliationCase::query()->sole()->getAttributes(), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('@shamstar.site', $stored);
        $this->assertStringNotContainsString('CUSTOMER NAME', $stored);
    }

    // ---- billing mailbox evidence ----------------------------------------------
    //
    // The snapshot bills on the 13th, so every mailbox below is of the 13th's
    // family: these cases are about NAMES. Before 2026-11-16 they used `bg-14`,
    // which the billing-day rule now reports as a contact from another day —
    // see the wrong-day cases after them.

    public function test_a_starlink_mailbox_that_differs_from_levents_is_a_warning_and_never_a_write(): void
    {
        $account = $this->account('1300', ['billing_account' => 'bg.13']);

        $result = $this->sync($this->actor, $this->snapshot([
            'billing_contacts' => ['mailboxes' => ['bg-13-02@shamstar.site']],
        ]));

        $this->assertContains(ProviderSyncService::WARN_BILLING_MAILBOX_MISMATCH, $result->warnings);
        $this->assertTrue($result->toArray()['success']);
        $this->assertSame('bg.13', $account->fresh()->billing_account);
    }

    public function test_a_starlink_mailbox_levent_has_not_allocated_is_a_warning(): void
    {
        $account = $this->account('1300');

        $result = $this->sync($this->actor, $this->snapshot([
            'billing_contacts' => ['mailboxes' => ['bg-13-02@shamstar.site']],
        ]));

        $this->assertContains(ProviderSyncService::WARN_BILLING_MAILBOX_NOT_IN_LEVENT, $result->warnings);
        $this->assertNull($account->fresh()->billing_account);
    }

    public function test_a_kept_mismatch_is_a_durable_case_and_the_sync_still_succeeds(): void
    {
        /*
         * The employee pressed KEEP: Starlink keeps bg-14, LEVANT holds bg.13.
         * The sync goes on — clean, applied, the work item closed — and the
         * difference is kept for review rather than living only in a toast.
         */
        $account = $this->account('1300', ['billing_account' => 'bg.13']);
        $task = $this->pendingTask($account);
        $payload = ['billing_contacts' => ['mailboxes' => ['bg-13-02@shamstar.site']]];

        $first = $this->sync($this->actor, $this->snapshot($payload));
        $second = $this->sync($this->actor, $this->snapshot($payload));

        $this->assertSame(ProviderSyncOutcome::SAFE_PROVIDER_UPDATE, $first->outcome);
        $this->assertTrue($first->applied);
        $this->assertSame(ProviderSyncResult::TASK_COMPLETED, $first->task);
        $this->assertSame(ActivationDataEntryTask::STATUS_COMPLETED, $task->fresh()->status);
        $this->assertContains(ProviderSyncService::WARN_BILLING_MAILBOX_MISMATCH, $second->warnings);
        $this->assertSame('bg.13', $account->fresh()->billing_account);

        $case = ProviderReconciliationCase::query()->sole();
        $this->assertSame(ProviderReconciliationCase::BILLING_MAILBOX_MISMATCH, $case->outcome);
        $this->assertSame((int) $account->id, (int) $case->target_account_id);
        $this->assertSame(['kind' => 'mismatch', 'levent_mailbox' => 'bg.13', 'starlink_mailboxes' => ['bg.13.02']], $case->evidence);
        $this->assertSame(2, (int) $case->occurrences, 'the same mismatch opened a second case');
    }

    public function test_a_starlink_mailbox_levent_never_allocated_is_a_case_too(): void
    {
        $account = $this->account('1300');

        $this->sync($this->actor, $this->snapshot(['billing_contacts' => ['mailboxes' => ['bg-13-01@shamstar.site']]]));

        $case = ProviderReconciliationCase::query()->sole();
        $this->assertSame(ProviderReconciliationCase::BILLING_MAILBOX_MISMATCH, $case->outcome);
        $this->assertSame(['kind' => 'not_in_levent', 'levent_mailbox' => null, 'starlink_mailboxes' => ['bg.13.01']], $case->evidence);
        $this->assertNull($account->fresh()->billing_account);
    }

    public function test_a_different_mismatch_on_the_same_account_is_a_different_case(): void
    {
        $this->account('1300', ['billing_account' => 'bg.13']);

        $this->sync($this->actor, $this->snapshot(['billing_contacts' => ['mailboxes' => ['bg-13-02@shamstar.site']]]));
        $this->sync($this->actor, $this->snapshot(['billing_contacts' => ['mailboxes' => ['bg-13-03@shamstar.site']]]));

        $this->assertSame(2, ProviderReconciliationCase::query()->where('outcome', ProviderReconciliationCase::BILLING_MAILBOX_MISMATCH)->count());
    }

    public function test_shadow_keeps_the_billing_case_and_writes_nothing(): void
    {
        $account = $this->account('1300', ['billing_account' => 'bg.13', 'account_name' => 'OLD']);

        $this->sync($this->actor, $this->snapshot(['billing_contacts' => ['mailboxes' => ['bg-13-02@shamstar.site']]]), ProviderSyncMode::SHADOW);

        $this->assertSame(1, ProviderReconciliationCase::query()->count());
        $this->assertSame('OLD', $account->fresh()->account_name);
        $this->assertSame('bg.13', $account->fresh()->billing_account);
    }

    public function test_agreeing_mailboxes_say_nothing(): void
    {
        $this->account('1300', ['billing_account' => 'bg.13.02']);

        $result = $this->sync($this->actor, $this->snapshot([
            'billing_contacts' => ['mailboxes' => ['BG-13-02@shamstar.site', 'someone@gmail.com']],
        ]));

        $this->assertNotContains(ProviderSyncService::WARN_BILLING_MAILBOX_MISMATCH, $result->warnings);
        $this->assertNotContains(ProviderSyncService::WARN_BILLING_MAILBOX_NOT_IN_LEVENT, $result->warnings);
        // The control: agreement opens nothing, so the cases above are the rule
        // working rather than every sync opening one.
        $this->assertSame(0, ProviderReconciliationCase::query()->count());
    }

    // ---- the billing day (owner, 2026-11-16) ---------------------------------

    public function test_a_contact_from_another_billing_day_is_reported_even_when_levant_names_the_same_one(): void
    {
        /*
         * LEVANT and Starlink both hold bg-10 and the line bills on the 13th.
         * The names agree; the mailbox is still wrong, and the sync says so —
         * as a warning and a case, never a write: replacing the contact is the
         * billing flow's job, through the allocator.
         */
        $account = $this->account('1300', ['billing_account' => 'bg.10']);

        $result = $this->sync($this->actor, $this->snapshot(['billing_contacts' => ['mailboxes' => ['bg-10@shamstar.site']]]));

        $this->assertContains(ProviderSyncService::WARN_BILLING_MAILBOX_WRONG_DAY, $result->warnings);
        $this->assertTrue($result->toArray()['success']);
        $this->assertSame('bg.10', $account->fresh()->billing_account);
        $case = ProviderReconciliationCase::query()->sole();
        $this->assertSame(['kind' => 'wrong_day', 'levent_mailbox' => 'bg.10', 'starlink_mailboxes' => ['bg.10'], 'billing_day' => 13], $case->evidence);
    }

    public function test_the_wrong_day_is_reported_ahead_of_a_name_difference(): void
    {
        // LEVANT already holds the 13th's mailbox; Starlink's is the 10th's.
        $this->account('1300', ['billing_account' => 'bg.13.01']);

        $result = $this->sync($this->actor, $this->snapshot(['billing_contacts' => ['mailboxes' => ['bg-10-02@shamstar.site']]]));

        $billing = array_values(array_filter($result->warnings, static fn (string $w): bool => str_starts_with($w, 'billing_mailbox_')));
        $this->assertSame([ProviderSyncService::WARN_BILLING_MAILBOX_WRONG_DAY], $billing);
    }

    public function test_one_contact_on_the_right_day_is_enough(): void
    {
        // A stale extra contact beside the right one is not a wrong-day line:
        // the names decide, exactly as before the rule.
        $this->account('1300', ['billing_account' => 'bg.13']);

        $result = $this->sync($this->actor, $this->snapshot(['billing_contacts' => ['mailboxes' => ['bg-10@shamstar.site', 'bg-13@shamstar.site']]]));

        $this->assertSame([], array_values(array_filter($result->warnings, static fn (string $w): bool => str_starts_with($w, 'billing_mailbox_'))));
    }

    /** @return array<string,array{0:int,1:string,2:bool}> the provider day, Starlink's mailbox, whether it is the wrong day */
    public static function lateMonthDays(): array
    {
        return [
            'day 28, bg-28' => [28, 'bg-28', false],
            'day 29, bg-28-02' => [29, 'bg-28-02', false],
            'day 30, bg-28-03' => [30, 'bg-28-03', false],
            'day 31, bg-28' => [31, 'bg-28', false],
            // The allocator never issues a 30th's family: day 30 is the 28th's.
            'day 30, bg-30' => [30, 'bg-30', true],
            'day 27, bg-28' => [27, 'bg-28', true],
        ];
    }

    #[DataProvider('lateMonthDays')]
    public function test_days_29_to_31_are_served_by_the_28th_mailbox(int $day, string $mailbox, bool $wrongDay): void
    {
        $this->account('1300', ['billing_account' => BillingAccountKey::parse($mailbox)->value]);

        $result = $this->sync($this->actor, $this->snapshot([
            'billing' => ['billing_day_of_month' => $day],
            'billing_contacts' => ['mailboxes' => [$mailbox.'@shamstar.site']],
        ]));

        $billing = array_values(array_filter($result->warnings, static fn (string $w): bool => str_starts_with($w, 'billing_mailbox_')));
        $this->assertSame($wrongDay ? [ProviderSyncService::WARN_BILLING_MAILBOX_WRONG_DAY] : [], $billing);
    }

    public function test_an_unreadable_billing_day_is_never_a_day_verdict(): void
    {
        /*
         * The billing read failed, so the day is unknown: no wrong-day claim,
         * and not a proven match either — the names alone decide, as they did
         * before the rule. Same mailbox on both sides: nothing to say.
         */
        $this->account('1300', ['billing_account' => 'bg.10']);

        foreach ([null, ['billing_day_of_month' => 13]] as $billing) {
            // Also with a day beside the failure: a failed read is not evidence
            // whatever else the snapshot carries.
            $result = $this->sync($this->actor, $this->snapshot([
                'billing' => $billing,
                'read_errors' => [['source' => 'billing', 'reason' => 'http_500']],
                'billing_contacts' => ['mailboxes' => ['bg-10@shamstar.site']],
            ]));
            $this->assertNotContains(ProviderSyncService::WARN_BILLING_MAILBOX_WRONG_DAY, $result->warnings);
        }

        $this->assertSame(0, ProviderReconciliationCase::query()->where('outcome', ProviderReconciliationCase::BILLING_MAILBOX_MISMATCH)->count());
    }

    public function test_another_accounts_billing_document_is_never_a_day_verdict(): void
    {
        // A login holding several accounts: the billing document read is not
        // this line's, so its day says nothing about this line's mailbox.
        $this->account('1300', ['billing_account' => 'bg.10']);
        $other = ['billing' => ['account_reference' => 'ACC-DF-99999999-99999-99', 'billing_day_of_month' => 13]];

        $result = $this->sync($this->actor, $this->snapshot([...$other, 'billing_contacts' => ['mailboxes' => ['bg-10@shamstar.site']]]));
        $this->assertNotContains(ProviderSyncService::WARN_BILLING_MAILBOX_WRONG_DAY, $result->warnings);

        // Control: the same day on THIS account's document is a verdict.
        $own = $this->sync($this->actor, $this->snapshot(['billing' => ['billing_day_of_month' => 13], 'billing_contacts' => ['mailboxes' => ['bg-10@shamstar.site']]]));
        $this->assertContains(ProviderSyncService::WARN_BILLING_MAILBOX_WRONG_DAY, $own->warnings);
    }

    /** @param array<string,mixed> $payload */
    private function snapshotFrom(array $payload): ProviderSnapshot
    {
        return ProviderSnapshot::fromValidated($payload);
    }

    private function assertRejected(string $code, callable $call): void
    {
        try {
            $call();
            $this->fail('expected '.$code);
        } catch (ProviderSyncRejected $e) {
            $this->assertSame($code, $e->code());
        }
    }
}
