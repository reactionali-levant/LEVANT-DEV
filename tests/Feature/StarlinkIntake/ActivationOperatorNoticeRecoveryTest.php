<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Enums\ActivationDeliveryStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeActivationOperatorNotice as Notice;
use App\Modules\StarlinkIntake\Models\IntakeOperationalAlertDelivery;
use App\Modules\StarlinkIntake\Services\ActivationOperatorNoticeService;
use App\Modules\StarlinkIntake\Services\ActivationRecoveryService;
use App\Modules\StarlinkIntake\Services\ActivationWorkflowService;
use App\Platform\Audit\AuditEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Operators' «الايميل مستخدم» notices owed before the deploy are retired,
 * never sent (owner, 2026-10-17).
 *
 * Was: a durable obligation with a bounded retry — a failed notice was re-sent
 * by the activation recovery (`operator-notices`) within the retry limit and
 * backoff, re-sending the notice and nothing else. New Activation is not
 * Operator work now: nothing plans a notice, and a row still owed when the
 * code changes must not reach an Operator afterwards. The same recovery type
 * now RETIRES what the old one would still have sent — `superseded`,
 * `not_operator_work` — and re-sends nothing; a `sending` lease still times out
 * as `uncertain`. A retired hold notice was the only word anybody would have
 * had that the attempt needs a person, so if the attempt is still held the
 * hold's operational alert is raised instead.
 */
final class ActivationOperatorNoticeRecoveryTest extends TestCase
{
    use EmailUsedFixtures;
    use RefreshDatabase;

    public function test_a_notice_that_arrived_is_never_touched(): void
    {
        [$job] = $this->awaitingJob();
        $operator = $this->operator('701', [$this->company]);
        $notice = $this->noticeOwedBefore($job, $operator, Notice::KIND_ROLLOVER_REPLACED, ActivationDeliveryStatus::Sent, 1);

        $this->travel(10)->minutes();
        $this->recoverNotices();

        $this->assertSame(ActivationDeliveryStatus::Sent->value, $notice->fresh()->status);
        $this->assertSame([], $this->telegram->renderedTexts('701'));
    }

    /** Was: retried until it arrived. Now: retired, sent to nobody, and the rollover is not repeated. */
    public function test_an_owed_rollover_notice_is_retired_and_never_sent(): void
    {
        [$job, $old, $prompt] = $this->awaitingJob();
        $this->readyStock('771');
        $this->readyStock('772');
        $operator = $this->operator('701', [$this->company]);
        $this->alertRecipient('601');
        $this->tap('iatn:'.$prompt->id);
        $pending = $this->noticeOwedBefore($job, $operator, Notice::KIND_ROLLOVER_REPLACED);
        $failed = $this->noticeOwedBefore($job, $this->operator('702', [$this->company]), Notice::KIND_ROLLOVER_WAITING, ActivationDeliveryStatus::Failed, 1);

        $this->recoverNotices();

        foreach ([$pending, $failed] as $notice) {
            $notice->refresh();
            $this->assertSame(Notice::STATUS_SUPERSEDED, $notice->status);
            $this->assertSame(ActivationOperatorNoticeService::RETIRED, $notice->error_code);
        }
        $this->assertSame(1, $failed->attempt_count, 'retiring counted an attempt');
        $this->assertSame([], $this->telegram->renderedTexts('701'));
        $this->assertSame([], $this->telegram->renderedTexts('702'));
        // A rollover needs nobody: no operational alert either.
        $this->assertSame([], $this->telegram->renderedTexts('601'));
        $this->assertSame(2, AuditEvent::where('action', 'intake.activation.operator_notice_superseded')->count());

        // The business change committed once and is not repeated.
        $this->assertSame(2, IntakeActivationJob::count(), 'no second rollover');
        $this->assertSame(1, substr_count((string) $old->fresh()->notes, 'الايميل مستخدم'));
        $this->assertSame(1, AuditEvent::where('action', 'intake.activation.email_used')->count());
        $this->assertSame(ServiceStatus::ReadyForActivation->value, StarlinkAccount::where('account_number', '772')->value('service_status'));

        // A second pass finds nothing to do.
        $this->travel(30)->minutes();
        $this->recoverNotices();
        $this->assertSame(2, AuditEvent::where('action', 'intake.activation.operator_notice_superseded')->count());
    }

    /** Was: a failed notice past the limit stopped being retried. It stays exactly that. */
    public function test_a_notice_already_given_up_stays_failed(): void
    {
        config()->set('starlink_intake.activation_workflow.recovery.automatic_retry_limit', 3);
        [$job] = $this->awaitingJob();
        $notice = $this->noticeOwedBefore($job, $this->operator('701', [$this->company]), Notice::KIND_ROLLOVER_WAITING, ActivationDeliveryStatus::Failed, 3);

        $this->recoverNotices();

        $this->assertSame(ActivationDeliveryStatus::Failed->value, $notice->fresh()->status);
        $this->assertSame(0, AuditEvent::where('action', 'intake.activation.operator_notice_superseded')->count());
    }

    /**
     * Was: a failed hold notice was retried to the Operator without touching
     * the held attempt. Now the Operator is never told, and the alert a hold
     * raises goes to the operational-alert recipients — once for the attempt,
     * however many Operators' rows were owed.
     */
    public function test_an_owed_hold_notice_becomes_the_holds_operational_alert(): void
    {
        [$job, $old] = $this->awaitingJob(ownSerial: true);
        $this->tap('iafr:email_used');
        // Recipients configured after the hold: only the retirement can reach them.
        $this->alertRecipient('601');
        $this->alertRecipient('602', receives: false);
        $first = $this->noticeOwedBefore($job, $this->operator('701', [$this->company]), Notice::KIND_KNOWN_SERIAL_HOLD);
        $second = $this->noticeOwedBefore($job, $this->operator('702', [$this->company]), Notice::KIND_KNOWN_SERIAL_HOLD, ActivationDeliveryStatus::Failed, 1);

        $this->recoverNotices();

        $this->assertSame([Notice::STATUS_SUPERSEDED, Notice::STATUS_SUPERSEDED], [$first->fresh()->status, $second->fresh()->status]);
        $this->assertSame([], $this->telegram->renderedTexts('701'));
        $this->assertSame([], $this->telegram->renderedTexts('702'));
        $alerts = $this->telegram->renderedTexts('601');
        $this->assertCount(1, $alerts, 'one alert for the attempt, not one per Operator row');
        $this->assertStringContainsString('يحتاج معالجة داخلية', $alerts[0]);
        $this->assertStringContainsString('السيريال: '.self::SERIAL, $alerts[0]);
        $this->assertStringContainsString('REQK0001', $alerts[0]);
        $this->assertSame([], $this->telegram->renderedTexts('602'));

        // The held attempt is untouched, and the requester hears nothing.
        $this->assertSame(IntakeActivationJob::HOLD_EMAIL_USED_KNOWN_SERIAL, $job->fresh()->hold_code);
        $this->assertSame(ServiceStatus::NotYetActivated->value, $old->fresh()->service_status);
        $this->assertSame(1, AuditEvent::where('action', 'intake.activation.email_used_known_serial_held')->count());
        $this->assertSenderHeardNothing();

        // Recovery again: nothing more.
        $this->travel(30)->minutes();
        $this->recoverNotices();
        $this->assertCount(1, $this->telegram->renderedTexts('601'));
    }

    /** Resolved since: an owed hold notice raises nothing for an attempt nobody needs to look at. */
    public function test_an_owed_hold_notice_for_a_resolved_attempt_alerts_nobody(): void
    {
        [$job] = $this->awaitingJob(ownSerial: true);
        $this->tap('iafr:email_used');
        app(ActivationWorkflowService::class)->activate('activate_token_1234567890abc', self::SUPPLIER);
        $this->alertRecipient('601');
        $notice = $this->noticeOwedBefore($job, $this->operator('701', [$this->company]), Notice::KIND_KNOWN_SERIAL_HOLD);

        $this->recoverNotices();

        $this->assertSame(Notice::STATUS_SUPERSEDED, $notice->fresh()->status);
        $this->assertSame([], $this->telegram->renderedTexts('601'));
        $this->assertSame([], $this->telegram->renderedTexts('701'));
    }

    /** Only a HOLD notice stands for a person being needed; a rollover notice raises nothing, live attempt or not. */
    public function test_an_owed_rollover_notice_raises_no_alert_even_on_a_live_attempt(): void
    {
        [$job] = $this->awaitingJob(ownSerial: true);
        $this->tap('iafr:email_used');
        $this->alertRecipient('601');
        $notice = $this->noticeOwedBefore($job, $this->operator('701', [$this->company]), Notice::KIND_ROLLOVER_WAITING);

        $this->recoverNotices();

        $this->assertSame(Notice::STATUS_SUPERSEDED, $notice->fresh()->status);
        $this->assertSame(1, $job->fresh()->active_slot, 'control: the attempt is live');
        $this->assertSame([], $this->telegram->renderedTexts('601'));
    }

    /** The guard under the row lock, asked directly: the candidate query pre-filters these. */
    public function test_retiring_refuses_anything_already_settled(): void
    {
        [$job] = $this->awaitingJob();
        $operator = $this->operator('701', [$this->company]);
        $service = app(ActivationOperatorNoticeService::class);

        foreach ([ActivationDeliveryStatus::Sent, ActivationDeliveryStatus::Uncertain] as $settled) {
            $notice = $this->noticeOwedBefore($job, $operator, Notice::KIND_ROLLOVER_REPLACED, $settled, 1);
            $this->assertSame('not_eligible', $service->retire($notice->id)->status, $settled->value);
            $this->assertSame($settled->value, $notice->fresh()->status);
            $notice->delete();
        }
        config()->set('starlink_intake.activation_workflow.recovery.automatic_retry_limit', 3);
        $givenUp = $this->noticeOwedBefore($job, $operator, Notice::KIND_ROLLOVER_REPLACED, ActivationDeliveryStatus::Failed, 3);
        $this->assertSame('not_eligible', $service->retire($givenUp->id)->status, 'a notice past the limit');
        $this->assertSame(ActivationDeliveryStatus::Failed->value, $givenUp->fresh()->status);
        $givenUp->delete();
        $notice = $this->noticeOwedBefore($job, $operator, Notice::KIND_ROLLOVER_REPLACED);
        $this->assertSame('notice_retired', $service->retire($notice->id)->status, 'control: an owed one is retired');
        $this->assertSame('not_eligible', $service->retire($notice->id)->status, 'retired twice');
        $this->assertSame(1, AuditEvent::where('action', 'intake.activation.operator_notice_superseded')->count());
    }

    public function test_a_dry_run_changes_nothing(): void
    {
        [$job] = $this->awaitingJob();
        $notice = $this->noticeOwedBefore($job, $this->operator('701', [$this->company]), Notice::KIND_ROLLOVER_REPLACED);

        $result = app(ActivationOperatorNoticeService::class)->retire($notice->id, dryRun: true);
        app(ActivationRecoveryService::class)->recover('operator-notices', 100, null, true);

        $this->assertSame('would_retire_notice', $result->status);
        $this->assertSame(ActivationDeliveryStatus::Pending->value, $notice->fresh()->status);
    }

    // A lease another worker held at the deploy: it may have reached Telegram.

    public function test_a_live_lease_is_left_alone(): void
    {
        [$job] = $this->awaitingJob();
        $notice = $this->noticeOwedBefore($job, $this->operator('701', [$this->company]), Notice::KIND_ROLLOVER_REPLACED, ActivationDeliveryStatus::Sending, 1);
        Notice::query()->whereKey($notice->id)->update(['last_attempt_at' => now()]);

        $this->recoverNotices();

        $this->assertSame(ActivationDeliveryStatus::Sending->value, $notice->fresh()->status);
        $this->assertSame([], $this->telegram->renderedTexts('701'));
    }

    public function test_an_abandoned_lease_becomes_uncertain_and_is_never_sent(): void
    {
        [$job] = $this->awaitingJob();
        $notice = $this->noticeOwedBefore($job, $this->operator('701', [$this->company]), Notice::KIND_ROLLOVER_REPLACED, ActivationDeliveryStatus::Sending, 1);
        Notice::query()->whereKey($notice->id)->update(['last_attempt_at' => now()]);

        $this->travel(20)->minutes();
        $this->recoverNotices();
        $this->assertSame(ActivationDeliveryStatus::Uncertain->value, $notice->fresh()->status);

        // Telegram may have delivered it: not retired as though it had not been.
        $this->travel(20)->minutes();
        $this->recoverNotices();
        $this->assertSame(ActivationDeliveryStatus::Uncertain->value, $notice->fresh()->status);
        $this->assertSame([], $this->telegram->renderedTexts('701'));
    }

    /** Was: an Operator never owed the notice had no row. Now no Operator is owed one at all. */
    public function test_no_notice_is_planned_for_any_operator(): void
    {
        [, , $prompt] = $this->awaitingJob();
        $this->readyStock('771');
        $this->operator('701', [$this->company]);
        [$held] = $this->awaitingJob('REQK0002', '780', '4PBA05918911', ownSerial: true, billing: $this->otherBilling('901'));
        $this->operator('703', [$this->company]);

        $this->tap('iatn:'.$prompt->id);
        $this->tap('iafr:email_used', '901');

        $this->assertSame(IntakeActivationJob::HOLD_EMAIL_USED_KNOWN_SERIAL, $held->fresh()->hold_code, 'control: the hold happened');
        $this->assertSame(0, Notice::query()->count());
        $this->assertSame(0, IntakeOperationalAlertDelivery::query()->count(), 'nobody configured, so nobody reached');
    }

    private function recoverNotices(): void
    {
        app(ActivationRecoveryService::class)->recover('operator-notices', 100);
    }
}
