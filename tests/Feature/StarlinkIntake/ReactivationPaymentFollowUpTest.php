<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\ProviderServiceSchedule;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\StarlinkOperationEvent as Event;
use App\Modules\Accounts\Services\OperationEvents\ClientOperationTime;
use App\Modules\Accounts\Services\OperationEvents\ExternalChangeObserver;
use App\Modules\Accounts\Services\OperationEvents\ProviderStopReading;
use App\Modules\Accounts\Services\OperationEvents\StarlinkOperationEventRecorder;
use App\Modules\Accounts\Services\ProviderServiceScheduleService;
use App\Modules\Accounts\Services\ProviderSync\ProviderSnapshot;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncMode;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSupplierHandoff;
use App\Modules\StarlinkIntake\Models\ReactivationPaymentFollowUp as FollowUp;
use App\Modules\StarlinkIntake\Models\ReactivationPaymentFollowUpDelivery as Delivery;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\ReactivationPayment\ReactivationPaymentDeliveryService;
use App\Modules\StarlinkIntake\Services\ReactivationPayment\ReactivationPaymentFollowUpService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Platform\Audit\AuditEvent;
use App\Platform\Tokens\Services\PairingService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\SyncsProviderSnapshots;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\TestCase;

/**
 * «مطلوب دفع بعد إعادة تفعيل», end to end: from proof that Starlink brought a
 * line back after its payment date, to a durable follow-up, the supplier's
 * card, the supplier's «تم الدفع», and the owning Operator's notice.
 *
 * The rules every test here is a case of: only PROOF of a reactivation counts
 * — never a request, never an uncertain write; the same proof is one
 * follow-up whatever retries; who did it is never confused with who saw it;
 * the supplier's card carries no hierarchy and no customer; only the request's
 * own Operator hears that it was paid; the requester hears nothing; a
 * customer request is never touched; and a supplier handoff is never made.
 *
 * Clock: frozen at 12:00 Istanbul on 23 September 2026 (09:00 UTC). The
 * account's `payment_due_date` is the 20th unless a test says otherwise, so a
 * reactivation now is three days late. A live sync rewrites it from the
 * snapshot's billing day (the 13th): still late.
 *
 * Fixture: account 1300 (login ahmadsyria1300, stopped), the employee who
 * operates Starlink, the supplier on chat 900, the request's Operator on 701,
 * a colleague in the same Classification on 702, the requester on 500, the
 * supplier group -1001 / topic 10.
 */
final class ReactivationPaymentFollowUpTest extends TestCase
{
    use RefreshDatabase;
    use SyncsProviderSnapshots {
        payload as private snapshotPayload;
    }

    private const NOW = '2026-09-23 09:00:00';

    private const EVENTS = '/api/starlink/operations/events';

    private const SUPPLIER = '900';

    private const OPERATOR = '701';

    private const COLLEAGUE = '702';

    private const SENDER = '500';

    private FakeIntakeTelegramClient $telegram;

    private Classification $company;

    private StarlinkAccount $device;

    private User $employee;

    private User $syncer;

    private IntakeOperator $operator;

    private IntakeSubmission $request;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse(self::NOW, 'UTC'));
        RateLimiter::clear('starlink-ops:1');

        (new IntakeBotSetting)->forceFill([
            'id' => IntakeBotSetting::SINGLETON_ID,
            'activation_group_chat_id' => '-1001', 'activation_group_topic_id' => 10,
            'billing_group_chat_id' => '-1002', 'billing_group_topic_id' => 20,
        ])->save();
        $this->telegram = new FakeIntakeTelegramClient;
        $this->app->instance(IntakeTelegramClient::class, $this->telegram);
        $this->bindFakeSyncAccess();

        User::factory()->create()->forceFill(['role' => User::ROLE_BILLING, 'telegram_chat_id' => self::SUPPLIER])->save();
        $this->employee = User::factory()->create(['name' => 'موظف التفعيل']);
        $this->employee->forceFill(['role' => User::ROLE_EMPLOYEE])->save();
        $this->syncer = User::factory()->create(['name' => 'موظف المزامنة']);
        $this->syncer->forceFill(['role' => User::ROLE_EMPLOYEE])->save();

        $this->company = Classification::create(['name' => 'شركة الشام السرية']);
        $entity = $this->company->entities()->create(['name' => 'فرع سري']);
        $this->device = $this->account('1300', [
            'serial_number' => self::SERIAL, 'kit_number' => self::KIT, 'ut_number' => self::UT,
            'acc_number' => self::ACC, 'account_name' => 'CUSTOMER NAME',
            'service_status' => 'إيقاف مؤقت', 'financial_value_amount' => '130.00',
            'payment_due_date' => '2026-09-20',
            'classification_id' => $this->company->id, 'entity_id' => $entity->id,
        ]);

        $this->operator = $this->operatorOn(self::OPERATOR);
        $this->operatorOn(self::COLLEAGUE);
        $this->request = $this->reactivationRequest('REQR0001', $this->operator);
    }

    // ---- proof of a reactivation, and only proof ------------------------------------

    public function test_a_reactivation_read_back_after_the_due_date_owes_a_payment(): void
    {
        $this->reactivate($this->employee)->assertCreated();

        $followUp = FollowUp::query()->sole();
        $event = Event::query()->sole();
        $this->assertSame($event->id, $followUp->starlink_operation_event_id);
        $this->assertSame(FollowUp::EVIDENCE_PERFORMED, $followUp->evidence);
        $this->assertSame(FollowUp::CONFIRMED_BY_READ_BACK, $followUp->confirmation);
        $this->assertSame($this->employee->id, $followUp->performed_by_user_id);
        $this->assertNull($followUp->observed_by_user_id);
        $this->assertSame($this->device->id, $followUp->starlink_account_id);
        $this->assertSame('1300', $followUp->account_number);
        $this->assertSame('2026-09-20', $followUp->payment_due_date->format('Y-m-d'));
        $this->assertSame('2026-09-23', $followUp->reactivated_on->format('Y-m-d'));
        $this->assertSame('Europe/Istanbul', $followUp->business_timezone);
        $this->assertSame(FollowUp::ORIGIN_LINKED, $followUp->origin);
        $this->assertSame($this->request->id, $followUp->submission_id);
        $this->assertSame(FollowUp::STATUS_OPEN, $followUp->status);

        $created = AuditEvent::where('action', 'intake.reactivation_payment.created')->sole();
        $this->assertSame('2026-09-20', $created->metadata['payment_due_date']);
        $this->assertSame('2026-09-23', $created->metadata['reactivated_on']);
        $this->assertSame($event->id, $created->metadata['evidence_event_id']);
    }

    public function test_the_supplier_card_is_sent_to_the_supplier_group_with_no_hierarchy_and_no_customer(): void
    {
        $this->reactivate($this->employee);

        $card = $this->telegram->lastRendered('-1001');
        $this->assertNotNull($card);
        $this->assertSame(10, $card->threadId);
        $this->assertStringContainsString('💳 مطلوب دفع بعد إعادة تفعيل', $card->text);
        $this->assertStringContainsString('ahmadsyria1300@shamstar.site', $card->text);
        $this->assertStringContainsString('الرقم: 1300', $card->text);
        $this->assertStringContainsString('تاريخ الاستحقاق: 2026-09-20', $card->text);
        $this->assertStringContainsString('تاريخ إعادة التفعيل: 2026-09-23', $card->text);
        foreach (['شركة الشام السرية', 'فرع سري', 'REQR0001', 'CUSTOMER NAME', '130.00', self::ACC] as $private) {
            $this->assertStringNotContainsString($private, $card->text, "{$private} reached the supplier");
        }
        $this->assertSame(['✅ تم الدفع'], array_column($card->keyboard[0], 'text'));
        $this->assertStringStartsWith('rpf:p:', $card->callbackData()[0]);

        $delivery = Delivery::query()->sole();
        $this->assertSame([Delivery::TO_SUPPLIER, 'sent', '-1001'], [$delivery->recipient, $delivery->status, $delivery->telegram_chat_id]);
        $this->assertSame([], $this->telegram->renderedTexts(self::SENDER), 'the requester hears nothing');
    }

    /** B: reactivated ON the due date is inside the supplier's own run. */
    public function test_a_same_day_reactivation_owes_nothing(): void
    {
        $this->device->forceFill(['payment_due_date' => '2026-09-23'])->saveQuietly();

        $this->reactivate($this->employee)->assertCreated();

        $this->assertSame(0, FollowUp::query()->count());
        $this->assertSame('not_overdue', AuditEvent::where('action', 'intake.reactivation_payment.not_created')->sole()->metadata['reason']);
        $this->assertSame([], $this->telegram->renderHistoryFor('-1001'));
    }

    /** C: reactivated before the due date is paid in the supplier's normal run. */
    public function test_a_reactivation_before_the_due_date_owes_nothing(): void
    {
        $this->device->forceFill(['payment_due_date' => '2026-09-24'])->saveQuietly();

        $this->reactivate($this->employee)->assertCreated();

        $this->assertSame(0, FollowUp::query()->count());
        $this->assertSame('not_overdue', AuditEvent::where('action', 'intake.reactivation_payment.not_created')->sole()->metadata['reason']);
    }

    /**
     * D: the due date the account holds is used as it is — here last month's
     * billing day, on an account nobody has synced since. No freshness check,
     * no extra provider read: the card this may produce for a payment that
     * turns out not to be needed is the accepted trade-off.
     */
    public function test_the_stored_due_date_is_used_as_it_is_without_a_freshness_check(): void
    {
        $this->device->forceFill(['payment_due_date' => '2026-08-20'])->saveQuietly();

        $this->reactivate($this->employee)->assertCreated();

        $followUp = FollowUp::query()->sole();
        $this->assertSame('2026-08-20', $followUp->payment_due_date->format('Y-m-d'));
        $this->assertSame(0, Event::query()->where('source', Event::SOURCE_PROVIDER_SYNC)->count(), 'nothing was synced to decide it');
    }

    /**
     * Delayed proof of a reactivation LEVANT recorded is judged on the day of
     * the reactivation, never on the day the proof arrived: made ON its due
     * date, confirmed after midnight, still owes nothing.
     */
    public function test_delayed_proof_is_judged_on_the_reactivation_s_own_day(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-09-20 18:00:00', 'UTC'));
        $correlation = (string) Str::uuid();
        $this->reactivate($this->employee, ['result' => Event::RESULT_VERIFICATION_UNKNOWN, 'correlation_id' => $correlation,
            'details' => ['schedule' => false, 'reactivation_path' => 'ended_line', 'verification' => 'not_read']]);
        // 21:30 UTC on the 20th: already the 21st in Istanbul.
        $this->travelTo(CarbonImmutable::parse('2026-09-20 21:30:00', 'UTC'));

        $this->sync($this->employee, $this->snapshot(['correlation_id' => $correlation, 'billing' => ['billing_day_of_month' => 20]]));

        $this->assertSame('2026-09-20', $this->device->fresh()->payment_due_date->format('Y-m-d'));
        $this->assertSame(0, FollowUp::query()->count());
        $this->assertSame('not_overdue', AuditEvent::where('action', 'intake.reactivation_payment.not_created')->sole()->metadata['reason']);
    }

    /** H, unreadable: a stored value that is not a date fails closed, and is said so. */
    public function test_a_due_date_that_does_not_read_as_a_date_is_never_guessed(): void
    {
        DB::table('starlink_accounts')->where('id', $this->device->id)->update(['payment_due_date' => 'not-a-date']);

        $this->reactivate($this->employee)->assertCreated();

        $this->assertSame(0, FollowUp::query()->count());
        $this->assertSame('payment_due_date_unreadable', AuditEvent::where('action', 'intake.reactivation_payment.not_created')->sole()->metadata['reason']);
    }

    /** Even one that claims a read-back: a failure is a failure. */
    public function test_a_failed_reactivation_owes_nothing(): void
    {
        $this->reactivate($this->employee, ['result' => Event::RESULT_FAILURE, 'error_code' => 'provider_refused',
            'details' => ['schedule' => false, 'reactivation_path' => 'ended_line', 'http_status' => 400, 'verification' => 'verified']])->assertCreated();

        $this->assertSame(0, FollowUp::query()->count());
    }

    /**
     * The read-back is what proves it, so its absence proves nothing — and the
     * Extension's own button is the only source that reads back. A client that
     * says otherwise is not believed.
     */
    public function test_success_is_proof_only_with_the_extension_s_own_read_back(): void
    {
        $this->reactivate($this->employee, ['details' => ['schedule' => false, 'reactivation_path' => 'ended_line', 'verification' => 'not_read']])->assertCreated();
        $this->reactivate($this->employee, ['details' => ['schedule' => false, 'reactivation_path' => 'ended_line']])->assertCreated();
        $this->reactivate($this->employee, ['source' => Event::SOURCE_STARLINK_UI,
            'details' => ['schedule' => false, 'reactivation_path' => 'ended_line', 'verification' => 'verified']])->assertCreated();

        $this->assertSame(0, FollowUp::query()->count());
    }

    public function test_an_unverified_reactivation_owes_nothing_until_a_sync_of_it_reads_the_line_active(): void
    {
        $correlation = (string) Str::uuid();
        $this->reactivate($this->employee, ['result' => Event::RESULT_VERIFICATION_UNKNOWN, 'correlation_id' => $correlation,
            'details' => ['schedule' => false, 'reactivation_path' => 'ended_line', 'verification' => 'not_read']])->assertCreated();
        $this->assertSame(0, FollowUp::query()->count(), 'an uncertain write is never an obligation');

        // A sync that still reads the line stopped proves nothing.
        $this->sync($this->employee, $this->snapshot(['correlation_id' => $correlation, 'service_line' => $this->line(active: false)]));
        $this->assertSame(0, FollowUp::query()->count());

        // The read-back that proves it landed.
        $this->sync($this->employee, $this->snapshot(['correlation_id' => $correlation]));

        $followUp = FollowUp::query()->sole();
        $this->assertSame(FollowUp::CONFIRMED_BY_SYNC, $followUp->confirmation);
        $this->assertSame(Event::query()->where('operation', Event::OP_SERVICE_REACTIVATE)->value('id'), $followUp->starlink_operation_event_id);
        $this->assertSame($this->employee->id, $followUp->performed_by_user_id);
        // The sync rewrote the due date from the billing day: the 13th.
        $this->assertSame('2026-09-13', $followUp->payment_due_date->format('Y-m-d'));
        $this->assertNotNull($followUp->confirming_sync_operation_id);

        // Proof read again is the same proof.
        $this->sync($this->employee, $this->snapshot(['correlation_id' => $correlation]));
        $this->assertSame(1, FollowUp::query()->count());
    }

    public function test_a_reactivation_seen_on_starlink_s_page_needs_a_sync_to_prove_it(): void
    {
        $correlation = (string) Str::uuid();
        $this->reactivate($this->employee, ['source' => Event::SOURCE_STARLINK_UI, 'correlation_id' => $correlation,
            'details' => ['schedule' => false, 'reactivation_path' => 'ended_line', 'http_status' => 200]])->assertCreated();
        $this->assertSame(0, FollowUp::query()->count(), 'accepted by Starlink is not read back');

        $this->sync($this->employee, $this->snapshot(['correlation_id' => $correlation]));

        $this->assertSame(FollowUp::CONFIRMED_BY_SYNC, FollowUp::query()->sole()->confirmation);
    }

    public function test_somebody_else_s_correlation_confirms_nothing(): void
    {
        $correlation = (string) Str::uuid();
        $this->reactivate($this->employee, ['result' => Event::RESULT_VERIFICATION_UNKNOWN, 'correlation_id' => $correlation,
            'details' => ['schedule' => false, 'reactivation_path' => 'ended_line', 'verification' => 'not_read']]);
        $this->device->forceFill(['service_status' => 'فعال'])->saveQuietly();

        $this->sync($this->syncer, $this->snapshot(['correlation_id' => $correlation]));

        $this->assertSame(0, FollowUp::query()->count());
    }

    public function test_a_sync_confirms_only_the_latest_reactivation(): void
    {
        $older = (string) Str::uuid();
        $this->reactivate($this->employee, ['result' => Event::RESULT_VERIFICATION_UNKNOWN, 'correlation_id' => $older,
            'details' => ['schedule' => false, 'reactivation_path' => 'ended_line', 'verification' => 'not_read']]);
        $this->travel(5)->minutes();
        $this->reactivate($this->employee, ['result' => Event::RESULT_VERIFICATION_UNKNOWN,
            'details' => ['schedule' => false, 'reactivation_path' => 'ended_line', 'verification' => 'not_read']]);

        $this->sync($this->employee, $this->snapshot(['correlation_id' => $older]));

        $this->assertSame(0, FollowUp::query()->count(), 'an earlier attempt is not proved by whatever made the line active');
    }

    public function test_a_line_still_in_standby_proves_nothing(): void
    {
        $correlation = (string) Str::uuid();
        $this->reactivate($this->employee, ['result' => Event::RESULT_VERIFICATION_UNKNOWN, 'correlation_id' => $correlation,
            'details' => ['schedule' => false, 'reactivation_path' => 'standby', 'verification' => 'not_read']]);

        $this->sync($this->employee, $this->snapshot(['correlation_id' => $correlation, 'service_line' => ['subscription' => [
            'product_id' => 'cy-standby-mode', 'product_description' => 'Standby', 'active' => true,
            'is_suspended' => false, 'is_paused' => false, 'is_standby' => true, 'is_standby_pending' => false,
        ]]]));
        $this->assertSame(0, FollowUp::query()->count());

        // The control: the same operation, read out of Standby.
        $this->sync($this->employee, $this->snapshot(['correlation_id' => $correlation]));
        $this->assertSame(1, FollowUp::query()->count());
    }

    public function test_shadow_proves_nothing(): void
    {
        $correlation = (string) Str::uuid();
        $this->reactivate($this->employee, ['result' => Event::RESULT_VERIFICATION_UNKNOWN, 'correlation_id' => $correlation,
            'details' => ['schedule' => false, 'reactivation_path' => 'ended_line', 'verification' => 'not_read']]);

        $this->sync($this->employee, $this->snapshot(['correlation_id' => $correlation]), ProviderSyncMode::SHADOW);

        $this->assertSame(0, FollowUp::query()->count());
    }

    public function test_another_operation_owes_nothing(): void
    {
        $this->reactivate($this->employee, ['operation' => Event::OP_SERVICE_PAUSE, 'details' => ['is_immediate' => true]])->assertCreated();
        $this->reactivate($this->employee, ['operation' => Event::OP_SERVICE_PLAN_CHANGE, 'details' => ['schedule' => false]])->assertCreated();

        $this->assertSame(0, FollowUp::query()->count());
    }

    public function test_an_account_nobody_can_name_owes_nothing(): void
    {
        $this->reactivate($this->employee, [
            'alias_evidence' => [['source' => 'auth_user', 'email' => 'ahmadsyria9999@shamstar.site']],
            'device' => ['dish_serial_number' => '4PBA99999999'],
        ])->assertCreated();

        $this->assertNull(Event::query()->sole()->starlink_account_id);
        $this->assertSame(0, FollowUp::query()->count());
        $this->assertSame('account_unresolved', AuditEvent::where('action', 'intake.reactivation_payment.not_created')->sole()->metadata['reason']);
    }

    public function test_no_due_date_is_never_guessed(): void
    {
        $this->device->forceFill(['payment_due_date' => null])->saveQuietly();

        $this->reactivate($this->employee)->assertCreated();

        $this->assertSame(0, FollowUp::query()->count());
        $this->assertSame('payment_due_date_missing', AuditEvent::where('action', 'intake.reactivation_payment.not_created')->sole()->metadata['reason']);
    }

    public function test_a_reactivation_time_levant_cannot_trust_decides_nothing(): void
    {
        $skewed = CarbonImmutable::now()->subHour()->utc()->format('Y-m-d\TH:i:s.v\Z');

        $this->reactivate($this->employee, ['client_sent_at' => $skewed, 'client_occurred_at' => $skewed])->assertCreated();

        $this->assertSame(Event::TIME_RECEIVED, Event::query()->sole()->occurred_at_source);
        $this->assertSame(0, FollowUp::query()->count());
        $this->assertSame('reactivation_time_untrusted', AuditEvent::where('action', 'intake.reactivation_payment.not_created')->sole()->metadata['reason']);
    }

    /**
     * Asked again after the account moved on — a later sync wrote a later due
     * date — the standing follow-up is left alone, and nothing records the
     * same evidence as "not owed" beside it.
     */
    public function test_evidence_already_followed_up_is_not_decided_again(): void
    {
        $this->reactivate($this->employee);
        $this->device->forceFill(['payment_due_date' => '2026-09-30'])->saveQuietly();

        app(ReactivationPaymentFollowUpService::class)->considerRecordedReactivation(Event::query()->sole());

        $this->assertSame(1, FollowUp::query()->count());
        $this->assertSame(0, AuditEvent::where('action', 'intake.reactivation_payment.not_created')->count());
    }

    public function test_the_same_event_reported_again_is_one_follow_up(): void
    {
        $body = $this->event();

        $this->report($this->employee, $body)->assertCreated();
        $this->report($this->employee, $body)->assertOk();
        app(ReactivationPaymentFollowUpService::class)->considerRecordedReactivation(Event::query()->sole());

        $this->assertSame(1, FollowUp::query()->count());
        $this->assertSame(1, Delivery::query()->count());
        $this->assertCount(1, $this->telegram->renderHistoryFor('-1001'));
    }

    // ---- a reactivation made outside LEVANT --------------------------------------------

    public function test_a_return_a_sync_observed_owes_with_no_performer_and_the_syncing_person_as_observer(): void
    {
        $this->sync($this->syncer, $this->snapshot());

        $observation = Event::query()->where('operation', Event::OP_EXTERNAL_SERVICE_STATE)->sole();
        $followUp = FollowUp::query()->sole();
        $this->assertSame($observation->id, $followUp->starlink_operation_event_id);
        $this->assertSame(FollowUp::EVIDENCE_OBSERVED, $followUp->evidence);
        $this->assertSame(FollowUp::CONFIRMED_BY_OBSERVATION, $followUp->confirmation);
        $this->assertNull($followUp->performed_by_user_id, 'the syncing person did not reactivate anything');
        $this->assertSame($this->syncer->id, $followUp->observed_by_user_id);
        $this->assertSame('2026-09-13', $followUp->payment_due_date->format('Y-m-d'));

        // Synced again: nothing changed, nothing observed, nothing owed twice.
        $this->sync($this->syncer, $this->snapshot());
        $this->assertSame(1, FollowUp::query()->count());
        $this->assertSame(1, Event::query()->where('operation', Event::OP_EXTERNAL_SERVICE_STATE)->count());
    }

    /**
     * E: Starlink does not say when somebody reactivated the line outside
     * LEVANT. The rule takes the business day the sync OBSERVED it back, and
     * the follow-up records that observation as its reactivation.
     */
    public function test_an_external_return_is_judged_on_the_day_the_sync_observed_it(): void
    {
        $this->sync($this->syncer, $this->snapshot(['billing' => ['billing_day_of_month' => 22]]));

        $observation = Event::query()->where('operation', Event::OP_EXTERNAL_SERVICE_STATE)->sole();
        $followUp = FollowUp::query()->sole();
        $this->assertSame($observation->occurred_at->toIso8601String(), $followUp->reactivated_at->toIso8601String());
        $this->assertSame('2026-09-23', $followUp->reactivated_on->format('Y-m-d'));
        $this->assertSame('2026-09-22', $followUp->payment_due_date->format('Y-m-d'));
    }

    /** F: observed the day after the due date, owed; observed on it, not. */
    public function test_an_external_return_observed_after_the_due_date_is_owed_and_on_it_is_not(): void
    {
        $this->sync($this->syncer, $this->snapshot(['billing' => ['billing_day_of_month' => 23]]));
        $this->assertSame(0, FollowUp::query()->count(), 'observed on its due date');
        $this->assertSame('not_overdue', AuditEvent::where('action', 'intake.reactivation_payment.not_created')->sole()->metadata['reason']);

        $other = $this->account('1302', [
            'serial_number' => '4PBA068083779CT', 'service_status' => 'إيقاف مؤقت', 'classification_id' => $this->company->id,
        ]);
        $this->sync($this->syncer, $this->snapshot([
            'alias_evidence' => $this->aliases('ahmadsyria1302@shamstar.site'),
            'account' => ['provider_account_reference' => 'ACC-DF-15668511-24635-50'],
            'service_line' => ['account_reference_id' => 'ACC-DF-15668511-24635-50', 'terminal' => ['dish_serial_number' => '4PBA068083779CT', 'kit_number' => null, 'user_terminal_id' => null]],
            'billing' => ['account_reference' => 'ACC-DF-15668511-24635-50', 'billing_day_of_month' => 22],
        ]));

        $this->assertSame($other->id, FollowUp::query()->sole()->starlink_account_id, 'observed the day after');
    }

    /**
     * G: the hour is never reconstructed and never matters — only the
     * Istanbul calendar date of the observation. 22:30 UTC on the 22nd is the
     * 23rd in Istanbul, so a due date of the 22nd is already past.
     */
    public function test_only_the_istanbul_date_of_the_observation_counts_not_the_hour(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-09-22 22:30:00', 'UTC'));

        $this->sync($this->syncer, $this->snapshot(['billing' => ['billing_day_of_month' => 22]]));

        $followUp = FollowUp::query()->sole();
        $this->assertSame('2026-09-22', $followUp->payment_due_date->format('Y-m-d'));
        $this->assertSame('2026-09-23', $followUp->reactivated_on->format('Y-m-d'));
    }

    /** An unreadable stored due date refuses the follow-up and never breaks the sync that found the return. */
    public function test_an_unreadable_due_date_never_breaks_the_sync(): void
    {
        DB::table('starlink_accounts')->where('id', $this->device->id)->update(['payment_due_date' => 'not-a-date']);

        $result = $this->sync($this->syncer, $this->snapshot([
            'billing' => null,
            'read_errors' => [['source' => 'billing', 'reason' => 'http_500']],
        ]));

        $this->assertTrue($result->applied, 'the sync committed its write');
        $this->assertSame('فعال', StarlinkAccount::query()->whereKey($this->device->id)->value('service_status'));
        $this->assertSame(0, FollowUp::query()->count());
        $this->assertSame('payment_due_date_unreadable', AuditEvent::where('action', 'intake.reactivation_payment.not_created')->sole()->metadata['reason']);
    }

    public function test_a_stop_observed_owes_nothing(): void
    {
        $this->device->forceFill(['service_status' => 'فعال'])->saveQuietly();

        $this->sync($this->syncer, $this->snapshot(['service_line' => $this->line(active: false)]));

        $this->assertSame(1, Event::query()->where('operation', Event::OP_EXTERNAL_SERVICE_STATE)->count());
        $this->assertSame(0, FollowUp::query()->count());
    }

    /**
     * ACC-01. LEVANT already holds the line as «إيقاف مؤقت» (setUp: the stop
     * request was done, the workbook says so) while Starlink's pause waits for
     * its date. A sync reads the line «فعال» — it never stopped — and the
     * supplier used to be sent «مطلوب دفع بعد إعادة تفعيل» for a reactivation
     * nobody made.
     *
     * The observation stays: Starlink and LEVANT disagreed, and the operations
     * log shows it. Only the payment is withheld — the pending pause says the
     * stop LEVANT recorded had not happened, and nothing proves it did
     * (`ReactivationStopEvidence`). The first version of this fix hid the
     * observation instead; that left the money decision to a rule that could
     * not order a pause and its cancellation (Tech Lead, review of #47).
     */
    public function test_a_scheduled_pause_not_yet_effective_is_not_a_reactivation(): void
    {
        $this->schedulePause(CarbonImmutable::now()->addDays(20));
        $pause = Event::query()->where('operation', Event::OP_SERVICE_PAUSE)->sole();
        $this->travel(1)->hours();

        $this->sync($this->syncer, $this->snapshot());

        $this->assertSame(0, FollowUp::query()->count(), 'the supplier was asked to pay for nothing');
        $this->assertSame(1, Event::query()->where('operation', Event::OP_EXTERNAL_SERVICE_STATE)->count(), 'the disagreement stays on the log');
        $this->assertSame('فعال', StarlinkAccount::query()->whereKey($this->device->id)->value('service_status'), 'Starlink\'s reading still stands');
        $this->assertNotOwedBecauseOf($pause);
    }

    /** The same line, the pause cancelled with Starlink's own Resume before its date: it never stopped either. */
    public function test_a_scheduled_pause_cancelled_before_its_date_is_not_a_reactivation(): void
    {
        $this->schedulePause(CarbonImmutable::now()->addDays(20));
        $this->travel(1)->hours();
        $this->cancelPause();
        $this->travel(1)->hours();

        $this->sync($this->syncer, $this->snapshot());

        $this->assertSame(0, FollowUp::query()->count());
        $this->assertSame(1, Event::query()->where('operation', Event::OP_EXTERNAL_SERVICE_STATE)->count());
        $this->assertNotOwedBecauseOf(Event::query()->where('operation', Event::OP_SERVICE_PAUSE_CANCELLED)->sole());
    }

    /**
     * The same cancellation two minutes after the pause: both times trusted,
     * but closer than two clocks' allowed skew, so LEVANT cannot say which came
     * first. Either order means the line never stopped — a pending stop, or
     * one cancelled in time — and an order nobody can prove is no evidence
     * that it did (Tech Lead, review of #47).
     */
    public function test_a_pause_and_a_cancellation_too_close_to_order_owe_nothing(): void
    {
        $this->schedulePause(CarbonImmutable::now()->addDays(20));
        $this->travel(2)->minutes();
        $this->cancelPause();
        $this->travel(1)->hours();

        $this->sync($this->syncer, $this->snapshot());

        $this->assertSame(0, FollowUp::query()->count(), 'a payment owed on an order nobody could prove');
        $this->assertNotOwedBecauseOf(Event::query()->where('operation', Event::OP_SERVICE_PAUSE_CANCELLED)->sole());
    }

    /**
     * The same two events once the pause's date has passed. Had the pause come
     * second, its stop landed; had the cancellation, it never did. Nobody can
     * say which, so the scheduled stop proves nothing.
     */
    public function test_a_scheduled_stop_whose_cancellation_cannot_be_ordered_never_lands(): void
    {
        $this->schedulePause(CarbonImmutable::now()->addHours(2));
        $this->travel(2)->minutes();
        $this->cancelPause();
        $this->travel(1)->days();

        $this->sync($this->syncer, $this->snapshot());

        $this->assertSame(0, FollowUp::query()->count());
    }

    /**
     * The control for the two above: a cancellation that provably came BEFORE
     * the pause called off an earlier stop; the later pause landed and a sync
     * READ the line stopped — LEVANT already held it so, so nothing changed,
     * and the reading is kept all the same. The return after it is owed.
     */
    public function test_a_cancellation_well_before_the_pause_does_not_undo_its_stop(): void
    {
        $this->cancelPause();
        $this->travel(1)->hours();
        $this->schedulePause(CarbonImmutable::now()->addHours(2));
        $this->travel(3)->hours();
        $this->sync($this->syncer, $this->snapshot(['service_line' => $this->line(active: false)]));
        $this->travel(1)->days();

        $this->sync($this->syncer, $this->snapshot());

        $this->assertSame(FollowUp::EVIDENCE_OBSERVED, FollowUp::query()->sole()->evidence);
    }

    /**
     * A and B. The scheduled pause's date has come and gone, nothing cancelled
     * it as far as LEVANT knows, and no sync ever read the line stopped. A
     * later sync reads it active. That the stop was SCHEDULED to happen is
     * not that it did — a Resume by phone or support never reaches LEVANT —
     * so the disagreement is logged and nothing is owed.
     */
    public function test_a_scheduled_stop_whose_date_passed_but_nobody_saw_owes_nothing(): void
    {
        $this->schedulePause(CarbonImmutable::now()->addHours(2));
        $pause = Event::query()->where('operation', Event::OP_SERVICE_PAUSE)->sole();
        $this->travel(5)->days();

        $this->sync($this->syncer, $this->snapshot());

        $this->assertSame(0, Event::query()->where('operation', Event::OP_SERVICE_PAUSE_CANCELLED)->count(), 'no cancellation known at all');
        $this->assertSame(0, Event::query()->where('operation', Event::OP_SERVICE_STOP_OBSERVED)->count(), 'nobody read it stopped');
        $this->assertSame(1, Event::query()->where('operation', Event::OP_EXTERNAL_SERVICE_STATE)->count(), 'the disagreement is logged');
        $this->assertSame(0, FollowUp::query()->count());
        $this->assertNotOwedBecauseOf($pause);
    }

    /**
     * E. The stop was cancelled outside LEVANT, so no cancellation exists: the
     * line ran on past the date (a sync read it active and LEVANT agreed), the
     * workbook then marked it stopped from the request, and the next sync
     * reads it active again. Nothing proves a stop; nothing is owed.
     */
    public function test_a_stop_cancelled_outside_levant_and_never_seen_owes_nothing(): void
    {
        $this->device->forceFill(['service_status' => 'فعال'])->saveQuietly();
        $this->schedulePause(CarbonImmutable::now()->addHours(2));
        $this->travel(1)->days();
        $this->sync($this->syncer, $this->snapshot());
        StarlinkAccount::query()->whereKey($this->device->id)->update(['service_status' => 'إيقاف مؤقت']);
        $this->travel(1)->hours();

        $this->sync($this->syncer, $this->snapshot());

        $this->assertSame(1, Event::query()->where('operation', Event::OP_EXTERNAL_SERVICE_STATE)->count());
        $this->assertSame(0, FollowUp::query()->count());
    }

    /**
     * J. The outbox delivered the scheduled pause late — trusted, its own time
     * days ago and its date already past when it arrived. Late delivery orders
     * it correctly and proves nothing more: no sync read the line stopped.
     */
    public function test_a_late_delivered_scheduled_pause_whose_date_passed_owes_nothing(): void
    {
        $madeAt = CarbonImmutable::now()->subDays(5)->utc()->format('Y-m-d\TH:i:s.v\Z');
        $this->report($this->employee, $this->event([
            'operation' => Event::OP_SERVICE_PAUSE, 'product_id' => null,
            'details' => ['is_immediate' => false, 'effective_at' => CarbonImmutable::now()->subDays(4)->utc()->format('Y-m-d\TH:i:s\Z')],
            'client_occurred_at' => $madeAt,
        ]))->assertCreated();
        $this->assertSame(Event::TIME_CLIENT, Event::query()->where('operation', Event::OP_SERVICE_PAUSE)->value('occurred_at_source'));
        $this->travel(1)->hours();

        $this->sync($this->syncer, $this->snapshot());

        $this->assertSame(0, FollowUp::query()->count());
    }

    /**
     * A cancellation whose time LEVANT does not trust — the browser's clock an
     * hour out — is recorded at its arrival, which says only that it happened
     * no later. It may have cancelled the pending stop, so nothing proves the
     * line stopped.
     */
    public function test_a_cancellation_at_a_time_levant_cannot_trust_leaves_the_stop_unproven(): void
    {
        $this->schedulePause(CarbonImmutable::now()->addDays(20));
        $this->travel(1)->hours();
        $this->cancelPause(untrusted: true);
        $this->assertSame(Event::TIME_RECEIVED, Event::query()->where('operation', Event::OP_SERVICE_PAUSE_CANCELLED)->value('occurred_at_source'));
        $this->travel(1)->hours();

        $this->sync($this->syncer, $this->snapshot());

        $this->assertSame(0, FollowUp::query()->count());
    }

    /**
     * J, untrusted: a scheduled pause reported at a time LEVANT does not trust,
     * its date long past. A passed date is no proof whoever reported it, and
     * this one cannot even be ordered. LEVANT's own reactivation would still
     * be owed; a sync that saw the line stop would still prove it.
     */
    public function test_an_untrusted_scheduled_pause_proves_no_stop_even_after_its_date(): void
    {
        $skewed = CarbonImmutable::now()->subHour()->utc()->format('Y-m-d\TH:i:s.v\Z');
        $this->report($this->employee, $this->event([
            'operation' => Event::OP_SERVICE_PAUSE, 'product_id' => null,
            'details' => ['is_immediate' => false, 'effective_at' => CarbonImmutable::now()->addHours(2)->utc()->format('Y-m-d\TH:i:s\Z')],
            'client_occurred_at' => $skewed, 'client_sent_at' => $skewed,
        ]))->assertCreated();
        $this->travel(1)->days();

        $this->sync($this->syncer, $this->snapshot());

        $this->assertSame(0, FollowUp::query()->count());
    }

    /**
     * A sync SAW the line stop after the pause was scheduled — not the pause
     * landing, weeks early — and later sees it back: a real stop and a real
     * return, owed whatever is still scheduled.
     */
    public function test_a_stop_a_sync_saw_after_the_pause_makes_the_return_owed(): void
    {
        $this->device->forceFill(['service_status' => 'فعال'])->saveQuietly();
        $this->schedulePause(CarbonImmutable::now()->addDays(20));
        $this->travel(1)->days();
        $this->sync($this->syncer, $this->snapshot(['service_line' => $this->line(active: false)]));
        $this->assertSame('إيقاف مؤقت', Event::query()->where('operation', Event::OP_EXTERNAL_SERVICE_STATE)->sole()->new_value, 'the stop was seen');
        $this->travel(1)->days();

        $this->sync($this->syncer, $this->snapshot());

        $followUp = FollowUp::query()->sole();
        $this->assertSame(FollowUp::EVIDENCE_OBSERVED, $followUp->evidence);
        $this->assertNull($followUp->performed_by_user_id);
    }

    /**
     * F. `is_immediate` is what Starlink's page ASKED for, read from the
     * request; no immediate pause has ever been captured. After a scheduled
     * pause doubts LEVANT's stop, a pause sent as immediate proves nothing
     * by itself.
     */
    public function test_a_pause_sent_as_immediate_is_no_proof_by_itself(): void
    {
        $this->schedulePause(CarbonImmutable::now()->addDays(20));
        $this->travel(1)->days();
        $this->immediatePause();
        $this->travel(1)->days();

        $this->sync($this->syncer, $this->snapshot());

        $this->assertSame(0, FollowUp::query()->count());
    }

    /**
     * F, the other half: when it took effect, the sync after it read the line
     * stopped, and THAT reading is the proof. The return is owed.
     */
    public function test_the_sync_after_an_immediate_pause_that_read_it_stopped_proves_the_stop(): void
    {
        $this->schedulePause(CarbonImmutable::now()->addDays(20));
        $this->travel(1)->days();
        $this->immediatePause();
        $this->travel(10)->minutes();
        $this->sync($this->syncer, $this->snapshot(['service_line' => $this->line(active: false)]));
        $this->travel(1)->days();

        $this->sync($this->syncer, $this->snapshot());

        $this->assertSame(FollowUp::EVIDENCE_OBSERVED, FollowUp::query()->sole()->evidence);
    }

    /**
     * F, with no scheduled pause anywhere: nothing doubts LEVANT's own record
     * of the stop, so an immediate pause and the return after it are owed as
     * they always were.
     */
    public function test_an_immediate_pause_with_nothing_doubting_the_stop_is_owed_as_before(): void
    {
        $this->immediatePause();
        $this->travel(1)->days();

        $this->sync($this->syncer, $this->snapshot());

        $this->assertSame(FollowUp::EVIDENCE_OBSERVED, FollowUp::query()->sole()->evidence);
    }

    /**
     * A pause still pending keeps doubting every return before its date: the
     * line came back once (nothing owed), the workbook marked it stopped again,
     * and it is read active again — still never stopped.
     */
    public function test_a_pending_pause_keeps_every_return_before_its_date_unproven(): void
    {
        $this->schedulePause(CarbonImmutable::now()->addDays(20));
        $this->travel(1)->days();
        $this->sync($this->syncer, $this->snapshot());
        $this->travel(1)->days();
        StarlinkAccount::query()->whereKey($this->device->id)->update(['service_status' => 'إيقاف مؤقت']);

        $this->sync($this->syncer, $this->snapshot());

        $this->assertSame(2, Event::query()->where('operation', Event::OP_EXTERNAL_SERVICE_STATE)->count());
        $this->assertSame(0, FollowUp::query()->count());
    }

    /**
     * A stop the line already came back from is spent: it proved the first
     * return and proves nothing about the next one.
     */
    public function test_a_stop_already_followed_by_a_return_proves_nothing_for_the_next(): void
    {
        $this->device->forceFill(['service_status' => 'فعال'])->saveQuietly();
        $this->schedulePause(CarbonImmutable::now()->addDays(20));
        $this->travel(1)->days();
        $this->sync($this->syncer, $this->snapshot(['service_line' => $this->line(active: false)]));
        $this->travel(1)->days();
        $this->sync($this->syncer, $this->snapshot());
        $this->assertSame(1, FollowUp::query()->count(), 'the first return is owed');
        $this->travel(1)->days();
        StarlinkAccount::query()->whereKey($this->device->id)->update(['service_status' => 'إيقاف مؤقت']);

        $this->sync($this->syncer, $this->snapshot());

        $this->assertSame(1, FollowUp::query()->count());
    }

    /**
     * A stop seen a minute after the cancellation cannot be put after it: the
     * browser's clock may be two minutes out. Not proof, so nothing is owed.
     */
    public function test_a_stop_too_close_to_the_doubt_to_order_proves_nothing(): void
    {
        $this->device->forceFill(['service_status' => 'فعال'])->saveQuietly();
        $this->cancelPause();
        $this->travel(1)->minutes();
        $this->sync($this->syncer, $this->snapshot(['service_line' => $this->line(active: false)]));
        $this->assertSame('إيقاف مؤقت', Event::query()->where('operation', Event::OP_EXTERNAL_SERVICE_STATE)->sole()->new_value);
        $this->travel(1)->days();

        $this->sync($this->syncer, $this->snapshot());

        $this->assertSame(0, FollowUp::query()->count());
    }

    /**
     * A scheduled stop the line already came back from doubts nothing after
     * that return. The next stop is LEVANT's record again, as before any
     * pause was scheduled, and the return from it is owed.
     */
    public function test_a_spent_scheduled_stop_does_not_doubt_the_next_one(): void
    {
        $this->device->forceFill(['service_status' => 'فعال'])->saveQuietly();
        $this->schedulePause(CarbonImmutable::now()->addHours(2));
        $this->travel(3)->hours();
        $this->sync($this->syncer, $this->snapshot(['service_line' => $this->line(active: false)]));
        $this->travel(1)->days();
        $this->sync($this->syncer, $this->snapshot());
        $this->assertSame(1, FollowUp::query()->count(), 'the return from the landed stop');
        $this->travel(1)->days();
        StarlinkAccount::query()->whereKey($this->device->id)->update(['service_status' => 'إيقاف مؤقت']);

        $this->sync($this->syncer, $this->snapshot());

        $this->assertSame(2, FollowUp::query()->count());
    }

    // ---- a billing hold is not a stop the supplier pays to lift (team lead, 2026-11-14) ----

    /**
     * Starlink held the line over an unpaid bill; LEVANT kept its status and
     * kept the hold as a reading. When the line comes back, the bill was most
     * likely paid — whether that owes the supplier anything is not decided,
     * so nothing is created, and the audit says why.
     */
    public function test_a_return_after_a_billing_hold_owes_nothing(): void
    {
        $this->sync($this->syncer, $this->held());
        $this->assertSame('إيقاف مؤقت', $this->device->fresh()->service_status);
        $hold = Event::query()->where('operation', Event::OP_SERVICE_BILLING_SUSPENSION_OBSERVED)->sole();
        $this->travel(1)->hours();

        $this->sync($this->syncer, $this->snapshot(['suspensions' => ['categories' => [], 'read_error' => null]]));

        $this->assertSame('فعال', $this->device->fresh()->service_status, 'the return was not read');
        $this->assertSame(1, Event::query()->where('operation', Event::OP_EXTERNAL_SERVICE_STATE)->count(), 'the return was not observed');
        $this->assertSame(0, FollowUp::query()->count(), 'a billing hold lifted became a supplier payment');
        $audit = AuditEvent::where('action', 'intake.reactivation_payment.not_created')->sole();
        $this->assertSame('billing_suspension', $audit->metadata['reason']);
        $this->assertSame($hold->id, $audit->metadata['doubt_event_id']);
    }

    /**
     * Was the control: the same suspended line with no billing category was a
     * stop, and its return was owed. A suspension LEVANT cannot confirm is no
     * stop anybody made either (owner, 2026-11-15): no stop is kept, and the
     * return owes nothing — for its own reason, not the billing one. The
     * controls are now the stops somebody made, below.
     */
    public function test_a_return_after_a_suspension_without_billing_evidence_owes_nothing_either(): void
    {
        $this->sync($this->syncer, $this->snapshot(['service_line' => $this->heldLine(), 'suspensions' => ['categories' => [], 'read_error' => null]]));
        $this->assertSame(0, Event::query()->where('operation', Event::OP_SERVICE_STOP_OBSERVED)->count());
        $reading = Event::query()->where('operation', Event::OP_SERVICE_SUSPENSION_UNCONFIRMED_OBSERVED)->sole();
        $this->travel(1)->hours();

        $this->sync($this->syncer, $this->snapshot());

        $this->assertSame(0, FollowUp::query()->count());
        $audit = AuditEvent::where('action', 'intake.reactivation_payment.not_created')->sole();
        $this->assertSame(['suspension_unconfirmed', $reading->id], [$audit->metadata['reason'], $audit->metadata['doubt_event_id']]);
    }

    /**
     * Starlink may lift the billing category before it restores the line. A
     * suspension read in that gap is not a stop anybody made: it cannot turn
     * the return after it into a payment.
     */
    public function test_a_hold_whose_category_lifted_before_the_line_returned_still_owes_nothing(): void
    {
        $this->sync($this->syncer, $this->held());
        $this->travel(1)->hours();
        $this->sync($this->syncer, $this->snapshot(['service_line' => $this->heldLine(), 'suspensions' => ['categories' => [], 'read_error' => null]]));
        $this->travel(1)->hours();

        $this->sync($this->syncer, $this->snapshot(['suspensions' => ['categories' => [], 'read_error' => null]]));

        $this->assertSame(0, FollowUp::query()->count());
        $this->assertSame('billing_suspension', AuditEvent::where('action', 'intake.reactivation_payment.not_created')->sole()->metadata['reason']);
    }

    /** @return array<string,array{0:bool,1:string}> */
    public static function stopsSomebodyMade(): array
    {
        return [
            // A company «إيقاف» is a DELETE: the line reads ended.
            'the line ended' => [false, Event::STOP_CAUSE_INACTIVE],
            'the line paused' => [true, Event::STOP_CAUSE_PAUSED],
        ];
    }

    /** A stop somebody made, read after the hold, is a stop again, and the return after it is owed. */
    #[DataProvider('stopsSomebodyMade')]
    public function test_a_stop_somebody_made_after_a_billing_hold_proves_the_stop_again(bool $paused, string $cause): void
    {
        $this->sync($this->syncer, $this->held());
        $this->travel(1)->hours();
        $this->immediatePause();
        $this->travel(10)->minutes();
        $this->sync($this->syncer, $this->snapshot([
            'service_line' => ['subscription' => ['product_id' => self::UNLIMITED, 'product_description' => 'Roam - Unlimited', 'active' => false, 'is_suspended' => false, 'is_paused' => $paused]],
            'suspensions' => ['categories' => [], 'read_error' => null],
        ]));
        $this->assertSame($cause, Event::query()->where('operation', Event::OP_SERVICE_STOP_OBSERVED)->sole()->details['stop_cause'] ?? null);
        $this->travel(1)->days();

        $this->sync($this->syncer, $this->snapshot(['suspensions' => ['categories' => [], 'read_error' => null]]));

        $this->assertSame(FollowUp::EVIDENCE_OBSERVED, FollowUp::query()->sole()->evidence);
    }

    /**
     * The same stop made OUTSIDE LEVANT, with nothing recorded to explain it,
     * on a line LEVANT held «فعال» through the hold. The sync writes the stop
     * as an outside observation, not a stop reading — and that observation
     * must say what it saw, or the hold doubts the return forever (review of
     * #146: only a cause-bearing `service_stop_observed` cleared it, and the
     * stop reading is skipped when the observation is already a seen stop).
     */
    #[DataProvider('stopsSomebodyMade')]
    public function test_a_stop_made_outside_levant_after_a_billing_hold_proves_the_stop_again(bool $paused, string $cause): void
    {
        $this->device->forceFill(['service_status' => 'فعال'])->saveQuietly();
        $this->sync($this->syncer, $this->held());
        $this->assertSame('فعال', $this->device->fresh()->service_status);
        $this->travel(1)->hours();

        $this->sync($this->syncer, $this->snapshot([
            'service_line' => $this->stoppedLine($paused),
            'suspensions' => ['categories' => [], 'read_error' => null],
        ]));
        $stop = Event::query()->where('operation', Event::OP_EXTERNAL_SERVICE_STATE)->sole();
        $this->assertSame('إيقاف مؤقت', $stop->new_value);
        $this->assertSame($cause, $stop->details['stop_cause'] ?? null, 'the outside stop does not say what was read');
        $this->assertSame(0, Event::query()->where('operation', Event::OP_SERVICE_STOP_OBSERVED)->count(), 'one stop, one event');
        $this->travel(1)->days();

        $this->sync($this->syncer, $this->snapshot(['suspensions' => ['categories' => [], 'read_error' => null]]));

        $this->assertSame(FollowUp::EVIDENCE_OBSERVED, FollowUp::query()->sole()->evidence, 'a real stop after a billing hold was never owed');
    }

    /**
     * @return array<string,array{0:string,1:bool,2:string}>
     */
    public static function stopsAfterASuspensionGap(): array
    {
        $cases = [];
        foreach (['فعال', 'إيقاف مؤقت'] as $held) {
            foreach (self::stopsSomebodyMade() as $name => [$paused, $cause]) {
                $cases["LEVANT held {$held}, {$name}"] = [$held, $paused, $cause];
            }
        }

        return $cases;
    }

    /**
     * The category lifts, the line is still suspended (the gap), and THEN
     * somebody stops it. The gap writes no status and no stop — it is the
     * same hold, unconfirmed now — and a stop read as a pause or an ended
     * line after it is the news the hold waits for, kept on whichever event
     * the status LEVANT held calls for. Was: the gap itself was a stop, read
     * as a suspension (#146).
     */
    #[DataProvider('stopsAfterASuspensionGap')]
    public function test_a_stop_somebody_made_after_a_suspension_gap_proves_the_stop_again(string $held, bool $paused, string $cause): void
    {
        $this->device->forceFill(['service_status' => $held])->saveQuietly();
        $this->sync($this->syncer, $this->held());
        $this->travel(1)->hours();
        $this->sync($this->syncer, $this->snapshot(['service_line' => $this->heldLine(), 'suspensions' => ['categories' => [], 'read_error' => null]]));
        $this->assertSame($held, $this->device->fresh()->service_status, 'the gap wrote a status');
        $this->assertSame(0, Event::query()->whereIn('operation', [Event::OP_SERVICE_STOP_OBSERVED, Event::OP_EXTERNAL_SERVICE_STATE])->count(), 'the gap was kept as a stop');
        $this->travel(1)->hours();

        $this->sync($this->syncer, $this->snapshot([
            'service_line' => $this->stoppedLine($paused),
            'suspensions' => ['categories' => [], 'read_error' => null],
        ]));
        $stop = Event::query()->whereIn('operation', [Event::OP_SERVICE_STOP_OBSERVED, Event::OP_EXTERNAL_SERVICE_STATE])->sole();
        $this->assertSame($held === 'فعال' ? Event::OP_EXTERNAL_SERVICE_STATE : Event::OP_SERVICE_STOP_OBSERVED, $stop->operation);
        $this->assertSame($cause, $stop->details['stop_cause'] ?? null, 'the stop after the gap was not kept');
        $this->travel(1)->days();

        $this->sync($this->syncer, $this->snapshot(['suspensions' => ['categories' => [], 'read_error' => null]]));

        $this->assertSame(FollowUp::EVIDENCE_OBSERVED, FollowUp::query()->sole()->evidence);
    }

    /** @return array<string,array{0:string}> */
    public static function statusesLevantHeld(): array
    {
        return ['LEVANT held فعال' => ['فعال'], 'LEVANT held إيقاف مؤقت' => ['إيقاف مؤقت']];
    }

    /**
     * Control for the two above: a hold, its gap and the return, with no stop
     * anybody made, owes nothing whichever status LEVANT held. Was: the gap
     * wrote «إيقاف مؤقت» on a line held «فعال», so its return was observed and
     * refused; the gap now keeps «فعال», and the return is no return at all.
     */
    #[DataProvider('statusesLevantHeld')]
    public function test_a_hold_its_gap_and_the_return_owe_nothing_whatever_levant_held(string $held): void
    {
        $this->device->forceFill(['service_status' => $held])->saveQuietly();
        $this->sync($this->syncer, $this->held());
        $this->travel(1)->hours();
        $this->sync($this->syncer, $this->snapshot(['service_line' => $this->heldLine(), 'suspensions' => ['categories' => [], 'read_error' => null]]));
        $this->assertSame($held, $this->device->fresh()->service_status);
        $this->assertSame(1, Event::query()->whereIn('operation', Event::SUSPENSION_READINGS)->count(), 'the gap is the same hold, not a second suspension');
        $this->travel(1)->days();

        $this->sync($this->syncer, $this->snapshot(['suspensions' => ['categories' => [], 'read_error' => null]]));

        $this->assertSame('فعال', $this->device->fresh()->service_status);
        $this->assertSame(0, FollowUp::query()->count(), 'a lifted billing hold became a supplier payment');
        $refusals = AuditEvent::where('action', 'intake.reactivation_payment.not_created')->get();
        $this->assertSame($held === 'فعال' ? [] : ['billing_suspension'], $refusals->map(fn (AuditEvent $a): string => $a->metadata['reason'])->all());
    }

    /** A line LEVANT held «فعال» through the hold and read back in service: nothing changed, nothing to pay. */
    public function test_a_hold_lifted_on_a_line_levant_held_active_is_no_return_at_all(): void
    {
        $this->device->forceFill(['service_status' => 'فعال'])->saveQuietly();
        $this->sync($this->syncer, $this->held());
        $this->travel(1)->days();

        $this->sync($this->syncer, $this->snapshot(['suspensions' => ['categories' => [], 'read_error' => null]]));

        $this->assertSame(0, Event::query()->where('operation', Event::OP_EXTERNAL_SERVICE_STATE)->count());
        $this->assertSame(0, FollowUp::query()->count());
    }

    // ---- a suspension LEVANT could not confirm is neither a pause nor service (owner, 2026-11-15) ----

    /**
     * The client a line is read by: the override every snapshot it sends
     * carries — an extension before 0.22.0 sends no categories at all.
     *
     * @return array<string,array<string,mixed>>
     */
    private static function clients(): array
    {
        return [
            'an older extension' => ['extension_version' => '0.21.6'],
            'the current extension' => ['extension_version' => '0.22.1', 'suspensions' => ['categories' => [], 'read_error' => null]],
        ];
    }

    /**
     * Each way a suspended line arrives without the billing category, read by
     * the client that would send it, and the return read by the same client.
     *
     * @return array<string,array{0:string,1:array<string,mixed>,2:array<string,mixed>,3:string}>
     */
    public static function unconfirmedSuspensions(): array
    {
        $suspended = ['subscription' => ['active' => false, 'is_suspended' => true, 'is_paused' => false]];
        $flagUnread = ['subscription' => ['active' => false, 'is_suspended' => null, 'is_paused' => false]];
        $current = static fn (?array $categories, ?string $error = null): array => ['extension_version' => '0.22.1', 'suspensions' => ['categories' => $categories, 'read_error' => $error]];
        $reads = [
            'an older extension' => [['extension_version' => '0.21.6', 'service_line' => $suspended], ['extension_version' => '0.21.6'], 'not_reported'],
            'a failed category read' => [$current(null, 'http_503') + ['service_line' => $suspended], $current(null, 'http_503'), 'read_failed'],
            'no category' => [$current([]) + ['service_line' => $suspended], $current([]), 'no_category'],
            'identity checks (2)' => [$current([2]) + ['service_line' => $suspended], $current([]), 'other_category'],
            'a manual hold (3)' => [$current([3]) + ['service_line' => $suspended], $current([]), 'other_category'],
            'an unsigned letter (4)' => [$current([4]) + ['service_line' => $suspended], $current([]), 'other_category'],
            'a number nobody named (7)' => [$current([7]) + ['service_line' => $suspended], $current([]), 'other_category'],
            'the suspension flag unreadable' => [$current([1]) + ['service_line' => $flagUnread], $current([]), 'flag_unreadable'],
        ];
        $cases = [];
        foreach (self::statusesLevantHeld() as $heldName => [$held]) {
            foreach ($reads as $name => [$stop, $return, $evidence]) {
                $cases["{$heldName}, {$name}"] = [$held, $stop, $return, $evidence];
            }
        }

        return $cases;
    }

    /**
     * Read suspended without the billing category, and read back in service:
     * no status was written for the suspension, nothing was kept as a stop,
     * and the return owes nothing — refused for its own reason where LEVANT
     * held «إيقاف مؤقت», and no return at all where it held «فعال».
     *
     * @param  array<string,mixed>  $stop
     * @param  array<string,mixed>  $return
     */
    #[DataProvider('unconfirmedSuspensions')]
    public function test_an_unconfirmed_suspension_keeps_the_status_and_its_return_owes_nothing(string $held, array $stop, array $return, string $evidence): void
    {
        $this->device->forceFill(['service_status' => $held])->saveQuietly();

        $this->sync($this->syncer, $this->snapshot($stop));
        $this->assertSame($held, $this->device->fresh()->service_status, 'an unconfirmed suspension wrote a status');
        $this->assertSame(0, Event::query()->whereIn('operation', [Event::OP_SERVICE_STOP_OBSERVED, Event::OP_EXTERNAL_SERVICE_STATE])->count());
        $reading = Event::query()->where('operation', Event::OP_SERVICE_SUSPENSION_UNCONFIRMED_OBSERVED)->sole();
        $this->assertSame($evidence, $reading->details['suspension_evidence'] ?? null);
        $this->travel(1)->days();

        $this->sync($this->syncer, $this->snapshot($return));

        $this->assertSame('فعال', $this->device->fresh()->service_status, 'recovery is a fresh read of the line in service');
        $this->assertSame(0, FollowUp::query()->count(), 'a suspension LEVANT could not confirm became a supplier payment');
        $refusals = AuditEvent::where('action', 'intake.reactivation_payment.not_created')->get();
        if ($held === 'فعال') {
            $this->assertSame(0, Event::query()->where('operation', Event::OP_EXTERNAL_SERVICE_STATE)->count(), 'no status moved, so nothing came back');
            $this->assertCount(0, $refusals);
        } else {
            $this->assertSame(1, Event::query()->where('operation', Event::OP_EXTERNAL_SERVICE_STATE)->count(), 'the return was not observed');
            $this->assertSame([['suspension_unconfirmed', $reading->id]], $refusals->map(fn (AuditEvent $a): array => [$a->metadata['reason'], $a->metadata['doubt_event_id']])->all());
        }
    }

    /**
     * @return array<string,array{0:string,1:array<string,mixed>,2:bool,3:string}>
     */
    public static function stopsAfterAnUnconfirmedSuspension(): array
    {
        $cases = [];
        foreach (self::statusesLevantHeld() as $heldName => [$held]) {
            foreach (self::clients() as $clientName => $client) {
                foreach (self::stopsSomebodyMade() as $stopName => [$paused, $cause]) {
                    $cases["{$heldName}, {$clientName}, {$stopName}"] = [$held, $client, $paused, $cause];
                }
            }
        }

        return $cases;
    }

    /**
     * The suspension, then a stop somebody made — paused, or ended — then the
     * return, all read by the same client and with nothing recorded to
     * explain them: the stop clears the suspension, and the return after it is
     * owed as it always was. The stop is kept on whichever event the status
     * LEVANT held calls for.
     *
     * @param  array<string,mixed>  $client
     */
    #[DataProvider('stopsAfterAnUnconfirmedSuspension')]
    public function test_a_stop_somebody_made_after_an_unconfirmed_suspension_is_owed_as_ever(string $held, array $client, bool $paused, string $cause): void
    {
        $this->device->forceFill(['service_status' => $held])->saveQuietly();
        $this->sync($this->syncer, $this->snapshot($client + ['service_line' => $this->heldLine()]));
        $this->travel(1)->hours();

        $this->sync($this->syncer, $this->snapshot($client + ['service_line' => $this->stoppedLine($paused)]));
        $this->assertSame('إيقاف مؤقت', $this->device->fresh()->service_status);
        $stop = Event::query()->whereIn('operation', [Event::OP_SERVICE_STOP_OBSERVED, Event::OP_EXTERNAL_SERVICE_STATE])->sole();
        $this->assertSame($held === 'فعال' ? Event::OP_EXTERNAL_SERVICE_STATE : Event::OP_SERVICE_STOP_OBSERVED, $stop->operation);
        $this->assertSame($cause, $stop->details['stop_cause'] ?? null);
        $this->travel(1)->days();

        $this->sync($this->syncer, $this->snapshot($client));

        $this->assertSame(FollowUp::EVIDENCE_OBSERVED, FollowUp::query()->sole()->evidence, 'a real stop after a suspension was never owed');
    }

    /**
     * Order is evidence. The stop read BEFORE the suspension proves nothing
     * about the return after the suspension; and a stop read too close to
     * the suspension to be ordered (within ORDERING_TOLERANCE) proves nothing
     * either, while the same stop read clearly after it does.
     *
     * @return array<string,array{0:string,1:array<string,mixed>}>
     */
    public static function statusesAndClients(): array
    {
        $cases = [];
        foreach (self::statusesLevantHeld() as $heldName => [$held]) {
            foreach (self::clients() as $clientName => $client) {
                $cases["{$heldName}, {$clientName}"] = [$held, $client];
            }
        }

        return $cases;
    }

    /** @param array<string,mixed> $client */
    #[DataProvider('statusesAndClients')]
    public function test_a_stop_read_before_the_suspension_does_not_make_the_return_after_it_owed(string $held, array $client): void
    {
        $this->device->forceFill(['service_status' => $held])->saveQuietly();
        $this->sync($this->syncer, $this->snapshot($client + ['service_line' => $this->stoppedLine(true)]));
        $this->travel(1)->hours();
        $this->sync($this->syncer, $this->snapshot($client + ['service_line' => $this->heldLine()]));
        $this->assertSame('إيقاف مؤقت', $this->device->fresh()->service_status, 'the suspension moved the stop LEVANT held');
        $reading = Event::query()->where('operation', Event::OP_SERVICE_SUSPENSION_UNCONFIRMED_OBSERVED)->sole();
        $this->travel(1)->days();

        $this->sync($this->syncer, $this->snapshot($client));

        $this->assertSame(0, FollowUp::query()->count());
        $audit = AuditEvent::where('action', 'intake.reactivation_payment.not_created')->sole();
        $this->assertSame(['suspension_unconfirmed', $reading->id], [$audit->metadata['reason'], $audit->metadata['doubt_event_id']]);
    }

    /** @param array<string,mixed> $client */
    #[DataProvider('statusesAndClients')]
    public function test_a_stop_too_close_to_the_suspension_to_order_proves_nothing_and_a_later_one_does(string $held, array $client): void
    {
        $this->device->forceFill(['service_status' => $held])->saveQuietly();
        $this->sync($this->syncer, $this->snapshot($client + ['service_line' => $this->heldLine()]));
        $this->travel(ExternalChangeObserver::ORDERING_TOLERANCE_SECONDS - 10)->seconds();
        $this->sync($this->syncer, $this->snapshot($client + ['service_line' => $this->stoppedLine(true)]));
        $this->travel(1)->days();

        $this->sync($this->syncer, $this->snapshot($client));
        $this->assertSame(0, FollowUp::query()->count(), 'a stop that cannot be ordered after the suspension was taken for one');
        $this->assertSame('suspension_unconfirmed', AuditEvent::where('action', 'intake.reactivation_payment.not_created')->sole()->metadata['reason']);

        // Control: the same, with the stop read clearly after the suspension.
        $this->travel(1)->days();
        $this->sync($this->syncer, $this->snapshot($client + ['service_line' => $this->heldLine()]));
        $this->travel(ExternalChangeObserver::ORDERING_TOLERANCE_SECONDS + 60)->seconds();
        $this->sync($this->syncer, $this->snapshot($client + ['service_line' => $this->stoppedLine(true)]));
        $this->travel(1)->days();

        $this->sync($this->syncer, $this->snapshot($client));
        $this->assertSame(FollowUp::EVIDENCE_OBSERVED, FollowUp::query()->sole()->evidence);
    }

    /**
     * A stop that does not say what was read — every stop before 0.22.0 — is
     * no stop somebody made: after a suspension it clears nothing, or a stop
     * kept as Starlink's own suspension would turn its return into money.
     */
    public function test_a_stop_with_no_cause_after_a_suspension_proves_nothing(): void
    {
        $this->sync($this->syncer, $this->snapshot(['service_line' => $this->heldLine()]));
        $reading = Event::query()->where('operation', Event::OP_SERVICE_SUSPENSION_UNCONFIRMED_OBSERVED)->sole();
        $this->travel(1)->hours();
        app(StarlinkOperationEventRecorder::class)->record(
            eventUuid: (string) Str::uuid(),
            operation: Event::OP_SERVICE_STOP_OBSERVED,
            source: Event::SOURCE_PROVIDER_SYNC,
            result: Event::RESULT_OBSERVED,
            account: $this->device,
            observedBy: $this->syncer,
            newValue: 'إيقاف مؤقت',
            details: ['sync_operation_id' => (string) Str::uuid()],
        );
        $this->travel(1)->days();

        $this->sync($this->syncer, $this->snapshot());

        $this->assertSame(0, FollowUp::query()->count());
        $audit = AuditEvent::where('action', 'intake.reactivation_payment.not_created')->sole();
        $this->assertSame(['suspension_unconfirmed', $reading->id], [$audit->metadata['reason'], $audit->metadata['doubt_event_id']]);
    }

    // ---- a stop read soon after a suspension (review of #147) ----

    /**
     * @return array<string,array{0:string,1:array<string,mixed>,2:bool}>
     */
    public static function statusesClientsAndStops(): array
    {
        $cases = [];
        foreach (self::statusesLevantHeld() as $heldName => [$held]) {
            foreach (self::clients() as $clientName => $client) {
                foreach (self::stopsSomebodyMade() as $stopName => [$paused]) {
                    $cases["{$heldName}, {$clientName}, {$stopName}"] = [$held, $client, $paused];
                }
            }
        }

        return $cases;
    }

    /**
     * The suspension at T0, a stop somebody made read at T+1 minute — too
     * close to order after it — and the same stop read afresh at T+10
     * minutes, clearly after. The first read proves nothing; the second must
     * not be dropped as "the same stop seen again", or the genuine stop is
     * lost for good and the return after it never owes.
     *
     * @param  array<string,mixed>  $client
     */
    #[DataProvider('statusesClientsAndStops')]
    public function test_a_stop_read_again_well_after_the_suspension_proves_it_although_the_first_read_was_too_close(string $held, array $client, bool $paused): void
    {
        $this->device->forceFill(['service_status' => $held])->saveQuietly();
        $this->sync($this->syncer, $this->snapshot($client + ['service_line' => $this->heldLine()]));
        $this->travel(1)->minutes();
        $this->sync($this->syncer, $this->snapshot($client + ['service_line' => $this->stoppedLine($paused)]));
        $this->travel(9)->minutes();
        $this->sync($this->syncer, $this->snapshot($client + ['service_line' => $this->stoppedLine($paused)]));
        $this->travel(1)->days();

        $this->sync($this->syncer, $this->snapshot($client));

        $this->assertSame(FollowUp::EVIDENCE_OBSERVED, FollowUp::query()->sole()->evidence, 'a genuine stop read soon after a suspension was lost');
    }

    /**
     * The controls. Only a stop READ after the suspension, by a read made
     * then, orders it:
     *
     *   too close      the one read, at T+1 minute, and nothing after it
     *   same event     that read's own retry at T+10 (one operation, a replay)
     *   stale          a read made at T+1 whose answer was lost, delivered as
     *                  new at T+10 — LEVANT's receipt is late, the read is not
     *   reordered      a read made BEFORE the suspension, delivered after it
     *   suspended      a fresh read at T+10 that is the suspension again
     *
     * @return array<string,array{0:string}>
     */
    public static function readsThatDoNotOrderTheStop(): array
    {
        return [
            'too close' => ['too close'],
            'same event' => ['same event'],
            'stale' => ['stale'],
            'reordered' => ['reordered'],
            'suspended again' => ['suspended again'],
        ];
    }

    #[DataProvider('readsThatDoNotOrderTheStop')]
    public function test_a_stop_not_read_clearly_after_the_suspension_proves_nothing(string $case): void
    {
        $this->device->forceFill(['service_status' => 'فعال'])->saveQuietly();
        $before = $case === 'reordered' ? $this->snapshot(['service_line' => $this->stoppedLine(true)]) : null;
        $this->travel(1)->minutes();
        $this->sync($this->syncer, $this->snapshot(['service_line' => $this->heldLine()]));
        $this->travel(1)->minutes();
        $soon = $this->snapshot(['service_line' => $this->stoppedLine(true)]);
        if ($case !== 'stale' && $case !== 'reordered') {
            $this->sync($this->syncer, $soon);
        }
        $this->travel(9)->minutes();
        match ($case) {
            'too close' => null,
            'same event' => $this->sync($this->syncer, $soon),
            'stale' => $this->sync($this->syncer, $soon),
            'reordered' => $this->sync($this->syncer, $before),
            'suspended again' => $this->sync($this->syncer, $this->snapshot(['service_line' => $this->heldLine()])),
        };
        $this->travel(1)->days();

        $this->sync($this->syncer, $this->snapshot());

        $this->assertSame(0, FollowUp::query()->count(), "{$case}: a stop LEVANT cannot order after the suspension was taken for one");
        $this->assertSame('suspension_unconfirmed', AuditEvent::where('action', 'intake.reactivation_payment.not_created')->sole()->metadata['reason']);
    }

    /**
     * A stale read recorded first does not block the fresh one after it: the
     * stop read afresh, clearly after the suspension, is still the proof.
     */
    public function test_a_fresh_stop_after_a_stale_one_still_proves_the_stop(): void
    {
        $this->device->forceFill(['service_status' => 'فعال'])->saveQuietly();
        $this->sync($this->syncer, $this->snapshot(['service_line' => $this->heldLine()]));
        $this->travel(1)->minutes();
        $stale = $this->snapshot(['service_line' => $this->stoppedLine(true)]);
        $this->travel(9)->minutes();
        $this->sync($this->syncer, $stale);
        $this->travel(10)->minutes();
        $this->sync($this->syncer, $this->snapshot(['service_line' => $this->stoppedLine(true)]));
        $this->travel(1)->days();

        $this->sync($this->syncer, $this->snapshot());

        $this->assertSame(FollowUp::EVIDENCE_OBSERVED, FollowUp::query()->sole()->evidence);
    }

    /**
     * One ordered stop, one reading. The stop read too close to the
     * suspension is kept; another read still that close, or a stale read
     * after it, adds nothing (neither could clear anything); the first fresh
     * read clearly after the suspension is news; the next one is the same
     * stop again.
     */
    public function test_one_stop_ordered_after_a_suspension_is_one_new_reading(): void
    {
        $readings = fn (): int => Event::query()->where('operation', Event::OP_SERVICE_STOP_OBSERVED)->count();
        $this->sync($this->syncer, $this->snapshot(['service_line' => $this->heldLine()]));
        $this->travel(1)->minutes();
        $this->sync($this->syncer, $this->snapshot(['service_line' => $this->stoppedLine(true)]));
        $this->assertSame(1, $readings());
        $this->travel(30)->seconds();
        $this->sync($this->syncer, $this->snapshot(['service_line' => $this->stoppedLine(true)]));
        $this->assertSame(1, $readings(), 'a fresh read still too close to the suspension was kept as news');
        $stale = $this->snapshot(['service_line' => $this->stoppedLine(true)]);
        $this->travel(9)->minutes();
        $this->sync($this->syncer, $stale);
        $this->assertSame(1, $readings(), 'a stale read was kept as news');
        $this->travel(1)->minutes();
        $this->sync($this->syncer, $this->snapshot(['service_line' => $this->stoppedLine(true)]));
        $this->assertSame(2, $readings(), 'the first ordered read was dropped');
        $this->travel(10)->minutes();
        $this->sync($this->syncer, $this->snapshot(['service_line' => $this->stoppedLine(true)]));
        $this->assertSame(2, $readings(), 'the same ordered stop was kept twice');
        $this->travel(1)->days();

        $this->sync($this->syncer, $this->snapshot());

        $this->assertSame(FollowUp::EVIDENCE_OBSERVED, FollowUp::query()->sole()->evidence);
    }

    /**
     * Once the line came back after a suspension, the suspension no longer
     * stands: a stop after that return, read late, is the same stop again for
     * a later fresh read — no suspension waits for it.
     */
    public function test_a_suspension_the_line_came_back_from_waits_for_no_stop(): void
    {
        $this->sync($this->syncer, $this->snapshot(['service_line' => $this->heldLine()]));
        $this->travel(1)->hours();
        $this->sync($this->syncer, $this->snapshot());
        $this->assertSame('فعال', $this->device->fresh()->service_status);
        $this->travel(1)->hours();
        $stale = $this->snapshot(['service_line' => $this->stoppedLine(true)]);
        $this->travel(10)->minutes();
        $this->sync($this->syncer, $stale);
        $this->travel(5)->minutes();

        $this->sync($this->syncer, $this->snapshot(['service_line' => $this->stoppedLine(true)]));

        $this->assertSame(0, Event::query()->where('operation', Event::OP_SERVICE_STOP_OBSERVED)->count());
    }

    /**
     * Fresh is the «تغيير الباقة» proof's window: read at most 120 seconds
     * before LEVANT received it, and at most 30 after.
     *
     * @return array<string,array{0:int,1:bool}>
     */
    public static function readTimes(): array
    {
        return [
            '120 s before receipt' => [-120, true],
            '121 s before receipt' => [-121, false],
            '30 s after receipt' => [30, true],
            '31 s after receipt' => [31, false],
            'at receipt' => [0, true],
        ];
    }

    #[DataProvider('readTimes')]
    public function test_a_stop_is_fresh_only_inside_the_read_window(int $offset, bool $fresh): void
    {
        $stop = new Event;
        $stop->forceFill([
            'operation' => Event::OP_SERVICE_STOP_OBSERVED,
            'occurred_at' => CarbonImmutable::parse('2026-11-15 12:00:00'),
            'details' => ['stop_cause' => Event::STOP_CAUSE_PAUSED, 'read_at' => CarbonImmutable::parse('2026-11-15 12:00:00')->addSeconds($offset)->toIso8601ZuluString()],
        ]);

        $this->assertSame($fresh, ProviderStopReading::isFreshlyRead($stop));
        $this->assertSame($fresh, ProviderStopReading::clearsSuspension($stop));

        $stop->forceFill(['details' => ['stop_cause' => Event::STOP_CAUSE_PAUSED]]);
        $this->assertFalse(ProviderStopReading::clearsSuspension($stop), 'a stop with no read time cleared a suspension');
    }

    /** What a sync keeps of when it read a stop: on the stop, never on the return. */
    public function test_a_stop_keeps_when_it_was_read_and_a_return_does_not(): void
    {
        $this->device->forceFill(['service_status' => 'فعال'])->saveQuietly();
        $read = CarbonImmutable::now()->subSeconds(20);
        $this->sync($this->syncer, $this->snapshot(['observed_at' => $read->toIso8601ZuluString(), 'service_line' => $this->stoppedLine(true)]));
        $stop = Event::query()->where('operation', Event::OP_EXTERNAL_SERVICE_STATE)->sole();
        $this->assertSame($read->utc()->toIso8601ZuluString(), $stop->details['read_at'] ?? null);
        $this->travel(1)->hours();
        $this->sync($this->syncer, $this->snapshot());
        $return = Event::query()->where('operation', Event::OP_EXTERNAL_SERVICE_STATE)->latest('id')->first();
        $this->assertSame('فعال', $return->new_value);
        $this->assertArrayNotHasKey('read_at', $return->details ?? []);

        // A stop LEVANT already held is a stop reading, and keeps it too.
        $this->device->forceFill(['service_status' => 'إيقاف مؤقت'])->saveQuietly();
        $this->travel(1)->hours();
        $this->sync($this->syncer, $this->snapshot(['service_line' => $this->stoppedLine(false)]));
        $reading = Event::query()->where('operation', Event::OP_SERVICE_STOP_OBSERVED)->sole();
        $this->assertSame(CarbonImmutable::now()->utc()->toIso8601ZuluString(), $reading->details['read_at'] ?? null);
    }

    /**
     * An older extension during a billing hold another read confirmed: the
     * same hold, not a second suspension — and the return it reads owes
     * nothing for the billing reason. A replayed sync adds nothing.
     */
    public function test_an_older_extension_reading_a_confirmed_billing_hold_keeps_it_one_hold(): void
    {
        $older = ['extension_version' => '0.21.6'];
        $this->sync($this->syncer, $this->snapshot($older + ['service_line' => $this->heldLine()]));
        $this->travel(10)->minutes();
        $this->sync($this->syncer, $this->held());
        $hold = Event::query()->where('operation', Event::OP_SERVICE_BILLING_SUSPENSION_OBSERVED)->sole();
        $this->travel(10)->minutes();
        $again = $this->snapshot($older + ['service_line' => $this->heldLine()]);
        $this->sync($this->syncer, $again);
        $this->sync($this->syncer, $again);
        $this->assertSame(2, Event::query()->whereIn('operation', Event::SUSPENSION_READINGS)->count(), 'an older extension during the hold read a second suspension');
        $this->travel(1)->days();

        $this->sync($this->syncer, $this->snapshot($older));

        $this->assertSame(0, FollowUp::query()->count());
        $audit = AuditEvent::where('action', 'intake.reactivation_payment.not_created')->sole();
        $this->assertSame(['billing_suspension', $hold->id], [$audit->metadata['reason'], $audit->metadata['doubt_event_id']]);
    }

    /**
     * LEVANT's own stop, then the sync that follows it (its correlation)
     * reading the line only as suspended. The owner's ruling is that this does
     * not happen — an employee's stop reads paused or ended — so the read
     * writes no status and owes nothing on its own; the pause read afterwards
     * is the stop, and the return after THAT is owed as ever. The pause read
     * by the correlated sync itself is explained by the operation, and kept
     * as a stop reading.
     */
    public function test_a_stop_levant_recorded_but_read_only_as_a_suspension_waits_for_the_stop_to_be_read(): void
    {
        $this->device->forceFill(['service_status' => 'فعال'])->saveQuietly();
        $this->immediatePause();
        $pause = Event::query()->where('operation', Event::OP_SERVICE_PAUSE)->sole();
        $this->travel(5)->minutes();
        $this->sync($this->employee, $this->snapshot(['correlation_id' => $pause->correlation_id, 'service_line' => $this->heldLine()]));
        $this->assertSame('فعال', $this->device->fresh()->service_status, 'a suspension was taken for the pause it followed');
        $this->assertSame(1, Event::query()->where('operation', Event::OP_SERVICE_SUSPENSION_UNCONFIRMED_OBSERVED)->count());
        $this->travel(1)->hours();

        $this->sync($this->employee, $this->snapshot(['correlation_id' => $pause->correlation_id, 'service_line' => $this->stoppedLine(true)]));
        $this->assertSame('إيقاف مؤقت', $this->device->fresh()->service_status);
        $this->assertSame(0, Event::query()->where('operation', Event::OP_EXTERNAL_SERVICE_STATE)->count(), 'the recorded pause explains the stop');
        $this->assertSame(Event::STOP_CAUSE_PAUSED, Event::query()->where('operation', Event::OP_SERVICE_STOP_OBSERVED)->sole()->details['stop_cause'] ?? null);
        $this->travel(1)->days();

        $this->sync($this->syncer, $this->snapshot());

        $this->assertSame(FollowUp::EVIDENCE_OBSERVED, FollowUp::query()->sole()->evidence);
    }

    /**
     * Starlink's Resume between a stop a sync saw and the return: the line may
     * have come back through it, which is never a reactivation, so the return
     * is not proven to be one. Uncertain, so nothing is owed.
     */
    public function test_a_resume_after_a_seen_stop_leaves_the_return_unproven(): void
    {
        $this->device->forceFill(['service_status' => 'فعال'])->saveQuietly();
        $this->sync($this->syncer, $this->snapshot(['service_line' => $this->line(active: false)]));
        $this->travel(1)->days();
        $this->cancelPause();
        $this->travel(1)->hours();

        $this->sync($this->syncer, $this->snapshot());

        $this->assertSame(0, FollowUp::query()->count());
    }

    /**
     * A return reported at a time LEVANT does not trust spends nothing: it
     * happened no later than its arrival, perhaps before the cancellation
     * recorded ahead of it, so that cancellation still doubts the stop.
     */
    public function test_a_return_at_a_time_levant_cannot_trust_spends_no_doubt(): void
    {
        $this->cancelPause();
        $this->travel(1)->days();
        $skewed = CarbonImmutable::now()->subHour()->utc()->format('Y-m-d\TH:i:s.v\Z');
        $this->reactivate($this->employee, ['client_occurred_at' => $skewed, 'client_sent_at' => $skewed])->assertCreated();
        $this->travel(ReactivationPaymentFollowUpService::SAME_REACTIVATION_DAYS + 1)->days();

        $this->sync($this->syncer, $this->snapshot(['billing' => ['billing_day_of_month' => 1]]));

        $this->assertSame(1, Event::query()->where('operation', Event::OP_EXTERNAL_SERVICE_STATE)->count());
        $this->assertSame(0, FollowUp::query()->count());
    }

    /**
     * D, delivered late: the outbox brings a Resume timed a minute before the
     * stop a sync saw. Whether it came before the stop or after it — a
     * proven Resume cancels a stop that has not happened — cannot be told,
     * and Resume is never guessed to be a reactivation. Nothing is owed.
     */
    public function test_a_resume_timed_beside_a_seen_stop_leaves_the_return_unproven(): void
    {
        $this->device->forceFill(['service_status' => 'فعال'])->saveQuietly();
        $this->sync($this->syncer, $this->snapshot(['service_line' => $this->line(active: false)]));
        $seenAt = CarbonImmutable::now();
        $this->travel(1)->days();
        $at = $seenAt->subMinute()->utc()->format('Y-m-d\TH:i:s.v\Z');
        $this->report($this->employee, $this->event([
            'operation' => Event::OP_SERVICE_PAUSE_CANCELLED, 'source' => Event::SOURCE_STARLINK_UI,
            'product_id' => null, 'details' => [], 'client_occurred_at' => $at,
        ]))->assertCreated();
        $this->assertSame(Event::TIME_CLIENT, Event::query()->where('operation', Event::OP_SERVICE_PAUSE_CANCELLED)->value('occurred_at_source'));
        $this->travel(1)->hours();

        $this->sync($this->syncer, $this->snapshot());

        $this->assertSame(0, FollowUp::query()->count());
    }

    /** LEVANT's own read-back reactivation is proof on its own, whatever the pause history says. */
    public function test_a_verified_reactivation_is_owed_whatever_the_pause_history(): void
    {
        $this->schedulePause(CarbonImmutable::now()->addDays(20));
        $this->travel(2)->minutes();
        $this->cancelPause();
        $this->travel(1)->hours();

        $this->reactivate($this->employee)->assertCreated();

        $followUp = FollowUp::query()->sole();
        $this->assertSame(FollowUp::EVIDENCE_PERFORMED, $followUp->evidence);
        $this->assertSame($this->employee->id, $followUp->performed_by_user_id);
    }

    /**
     * C — the control: the scheduled stop took effect AND a sync read the line
     * stopped. The stop is explained, so it is no outside change, and the
     * reading the sync kept (`service_stop_observed`) is the proof. A line
     * seen back that nobody in LEVANT reactivated is a real outside return and
     * is owed — once, however often it is synced again.
     */
    public function test_a_return_after_the_scheduled_stop_took_effect_is_still_owed_once(): void
    {
        $this->device->forceFill(['service_status' => 'فعال'])->saveQuietly();
        $this->schedulePause(CarbonImmutable::now()->addHours(2));
        $this->travel(3)->hours();
        $this->sync($this->syncer, $this->snapshot(['service_line' => $this->line(active: false)]));
        $this->assertSame(0, Event::query()->where('operation', Event::OP_EXTERNAL_SERVICE_STATE)->count(), 'the stop is the pause landing');
        $this->assertSame(1, Event::query()->where('operation', Event::OP_SERVICE_STOP_OBSERVED)->count(), 'and Starlink was READ stopped');
        $this->assertSame('إيقاف مؤقت', StarlinkAccount::query()->whereKey($this->device->id)->value('service_status'));
        $this->travel(1)->days();

        $this->sync($this->syncer, $this->snapshot());
        $this->sync($this->syncer, $this->snapshot());

        $followUp = FollowUp::query()->sole();
        $this->assertSame(FollowUp::EVIDENCE_OBSERVED, $followUp->evidence);
        $this->assertNull($followUp->performed_by_user_id);
        $this->assertSame($this->syncer->id, $followUp->observed_by_user_id);
    }

    /**
     * Owner, 2026-11-20: at a provider service-end date LEVANT writes
     * «إيقاف مؤقت» itself. A date is not a stop anybody saw — the line may have
     * been resumed where no extension was watching — so the «فعال» a later
     * sync reads is no return the supplier is paid for, until a read has
     * seen the line stopped.
     */
    private function stopScheduledBySyncOnly(): void
    {
        $this->device->forceFill(['service_status' => 'فعال'])->saveQuietly();
        $end = CarbonImmutable::now()->addDays(2)->utc()->format('Y-m-d\TH:i:s\Z');
        $this->sync($this->syncer, $this->snapshot(['service_line' => ['subscription' => [
            'product_id' => self::UNLIMITED, 'product_description' => 'Roam - Unlimited',
            'active' => true, 'is_suspended' => false, 'is_paused' => false, 'end_date' => $end,
        ]]]));
        $this->assertSame('scheduled', ProviderServiceSchedule::query()->sole()->state);
        $this->travel(2)->days();
        $this->travel(1)->minutes();
        app(ProviderServiceScheduleService::class)->markDue();
        $this->assertSame('إيقاف مؤقت', StarlinkAccount::query()->whereKey($this->device->id)->value('service_status'));
        $this->assertSame(0, Event::query()->where('operation', Event::OP_SERVICE_PAUSE)->count(), 'the case needs a stop known from a read alone');
    }

    public function test_a_stop_levant_applied_by_date_and_nobody_read_owes_nothing_on_return(): void
    {
        $this->stopScheduledBySyncOnly();
        $this->travel(1)->days();

        $this->sync($this->syncer, $this->snapshot());

        $this->assertSame('فعال', StarlinkAccount::query()->whereKey($this->device->id)->value('service_status'));
        $this->assertSame(1, Event::query()->where('operation', Event::OP_EXTERNAL_SERVICE_STATE)->count(), 'the disagreement is logged');
        $this->assertSame(0, FollowUp::query()->count());
        $audit = AuditEvent::query()->where('action', 'intake.reactivation_payment.not_created')->sole();
        $this->assertSame('stop_applied_by_date_unread', $audit->metadata['reason']);
    }

    public function test_a_return_after_a_read_confirmed_the_date_applied_stop_is_owed_once(): void
    {
        $this->stopScheduledBySyncOnly();
        $this->travel(1)->hours();
        $this->sync($this->syncer, $this->snapshot(['service_line' => $this->line(active: false)]));
        $this->assertSame(1, Event::query()->where('operation', Event::OP_SERVICE_STOP_OBSERVED)->count(), 'Starlink was READ stopped');
        $this->travel(1)->days();

        $this->sync($this->syncer, $this->snapshot());
        $this->sync($this->syncer, $this->snapshot());

        $followUp = FollowUp::query()->sole();
        $this->assertSame(FollowUp::EVIDENCE_OBSERVED, $followUp->evidence);
    }

    /** And LEVANT's own reactivation of that stopped line is followed up exactly as before. */
    public function test_a_verified_reactivation_after_the_scheduled_stop_is_unchanged(): void
    {
        $this->schedulePause(CarbonImmutable::now()->addHours(2));
        $this->travel(3)->hours();

        $this->reactivate($this->employee)->assertCreated();

        $followUp = FollowUp::query()->sole();
        $this->assertSame(FollowUp::EVIDENCE_PERFORMED, $followUp->evidence);
        $this->assertSame(FollowUp::CONFIRMED_BY_READ_BACK, $followUp->confirmation);
        $this->assertSame($this->employee->id, $followUp->performed_by_user_id);
    }

    /**
     * The Extension's own sync never arrived, and somebody else's sync then saw
     * the line back. It is the SAME reactivation: confirmed through the
     * observation, owed once, and still the employee's.
     */
    public function test_an_observed_return_after_a_levant_reactivation_confirms_that_reactivation(): void
    {
        $this->reactivate($this->employee, ['result' => Event::RESULT_VERIFICATION_UNKNOWN,
            'details' => ['schedule' => false, 'reactivation_path' => 'ended_line', 'verification' => 'not_read']]);
        $this->travel(2)->hours();

        $this->sync($this->syncer, $this->snapshot());

        $followUp = FollowUp::query()->sole();
        $reactivation = Event::query()->where('operation', Event::OP_SERVICE_REACTIVATE)->sole();
        $this->assertSame($reactivation->id, $followUp->starlink_operation_event_id);
        $this->assertSame(FollowUp::EVIDENCE_PERFORMED, $followUp->evidence);
        $this->assertSame(FollowUp::CONFIRMED_BY_OBSERVATION, $followUp->confirmation);
        $this->assertSame($this->employee->id, $followUp->performed_by_user_id);
        $this->assertSame($this->syncer->id, $followUp->observed_by_user_id);
        $this->assertSame(Event::query()->where('operation', Event::OP_EXTERNAL_SERVICE_STATE)->value('id'), $followUp->confirming_event_id);
    }

    /** A refused pause between them changed nothing: the return is still the employee's reactivation landing. */
    public function test_a_refused_pause_does_not_take_the_reactivation_from_its_performer(): void
    {
        $this->reactivate($this->employee, ['result' => Event::RESULT_VERIFICATION_UNKNOWN,
            'details' => ['schedule' => false, 'reactivation_path' => 'ended_line', 'verification' => 'not_read']]);
        $this->travel(1)->hours();
        $this->reactivate($this->employee, ['operation' => Event::OP_SERVICE_PAUSE, 'result' => Event::RESULT_FAILURE,
            'error_code' => 'provider_refused', 'details' => ['is_immediate' => true]]);
        $this->travel(1)->hours();

        $this->sync($this->syncer, $this->snapshot());

        $followUp = FollowUp::query()->sole();
        $this->assertSame(FollowUp::EVIDENCE_PERFORMED, $followUp->evidence);
        $this->assertSame($this->employee->id, $followUp->performed_by_user_id);
    }

    public function test_a_read_back_reactivation_observed_again_is_still_one_follow_up(): void
    {
        $this->reactivate($this->employee);
        $this->travel(1)->hours();

        $this->sync($this->syncer, $this->snapshot());

        $this->assertSame(1, FollowUp::query()->count());
        $this->assertSame(Event::query()->where('operation', Event::OP_SERVICE_REACTIVATE)->value('id'), FollowUp::query()->sole()->starlink_operation_event_id);
    }

    /** The outbox delivered the Extension's event AFTER another sync had observed the return. */
    public function test_a_late_event_for_a_return_already_observed_is_not_owed_twice(): void
    {
        $reactivatedAt = CarbonImmutable::now();
        $this->travel(3)->hours();
        $this->sync($this->syncer, $this->snapshot());
        $this->assertSame(FollowUp::EVIDENCE_OBSERVED, FollowUp::query()->sole()->evidence);

        $this->recordReactivation($this->employee, $reactivatedAt);

        $this->assertSame(1, FollowUp::query()->count());
        $this->assertSame('same_reactivation_followed_up', AuditEvent::where('action', 'intake.reactivation_payment.not_created')->sole()->metadata['reason']);
    }

    /**
     * A recorded stop between them makes an observed return a NEW
     * reactivation — the control for the test above, where the same
     * observation with no stop between is the employee's reactivation again.
     */
    public function test_a_return_observed_after_a_recorded_stop_owes_again(): void
    {
        $this->reactivate($this->employee);
        $this->travel(1)->days();
        $this->reactivate($this->employee, ['operation' => Event::OP_SERVICE_PAUSE, 'details' => ['is_immediate' => true]]);
        $this->travel(1)->days();

        $this->sync($this->syncer, $this->snapshot());

        $this->assertSame(2, FollowUp::query()->count(), 'the account is not the key');
        $this->assertSame(FollowUp::EVIDENCE_OBSERVED, FollowUp::query()->latest('id')->first()->evidence);
    }

    /**
     * The same, when the pause could not be read back: it may well have
     * landed, so the return after it is owed again — never folded into the
     * earlier follow-up and missed. A REFUSED pause changed nothing, and the
     * return after it is the first reactivation landing.
     */
    public function test_an_unverified_pause_still_separates_two_returns_and_a_refused_one_does_not(): void
    {
        $this->reactivate($this->employee);
        $this->travel(1)->days();
        $this->reactivate($this->employee, ['operation' => Event::OP_SERVICE_PAUSE, 'result' => Event::RESULT_FAILURE,
            'error_code' => 'provider_refused', 'details' => ['is_immediate' => true]]);
        $this->travel(1)->hours();
        $this->sync($this->syncer, $this->snapshot());
        $this->assertSame(1, FollowUp::query()->count(), 'a refused pause stopped nothing');

        // The line stopped again (as LEVANT's own record says).
        StarlinkAccount::query()->whereKey($this->device->id)->update(['service_status' => 'إيقاف مؤقت']);
        $this->reactivate($this->employee, ['operation' => Event::OP_SERVICE_PAUSE, 'result' => Event::RESULT_VERIFICATION_UNKNOWN,
            'details' => ['is_immediate' => true, 'verification' => 'not_read']]);
        $this->travel(1)->hours();
        $this->sync($this->syncer, $this->snapshot());

        $this->assertSame(2, FollowUp::query()->count());
    }

    /**
     * The same separation by a stop a sync only READ: LEVANT held the line
     * stopped again (the workbook), so the sync changed nothing and recorded
     * `service_stop_observed`. The return after it is a new one, owed again —
     * never folded into the reactivation before it.
     */
    public function test_a_stop_read_between_two_returns_separates_them(): void
    {
        $this->reactivate($this->employee);
        $this->travel(1)->days();
        $this->sync($this->syncer, $this->snapshot());
        $this->assertSame(1, FollowUp::query()->count());
        StarlinkAccount::query()->whereKey($this->device->id)->update(['service_status' => 'إيقاف مؤقت']);
        $this->sync($this->syncer, $this->snapshot(['service_line' => $this->line(active: false)]));
        $this->assertSame(1, Event::query()->where('operation', Event::OP_SERVICE_STOP_OBSERVED)->count());
        $this->travel(1)->days();

        $this->sync($this->syncer, $this->snapshot());

        $this->assertSame(2, FollowUp::query()->count());
        $this->assertSame(FollowUp::EVIDENCE_OBSERVED, FollowUp::query()->latest('id')->first()->evidence);
    }

    /**
     * LEVANT's reactivation was read back (owed once) and its own sync never
     * came, so LEVANT's column still says stopped. The line stops again and a
     * sync READS it stopped — no change, a reading. A later return is not
     * that old reactivation landing: it is a new one, owed again.
     */
    public function test_a_stop_read_after_a_levant_reactivation_makes_the_next_return_a_new_one(): void
    {
        $this->reactivate($this->employee);
        $this->assertSame(1, FollowUp::query()->count());
        $this->travel(1)->days();
        $this->sync($this->syncer, $this->snapshot(['service_line' => $this->line(active: false)]));
        $this->assertSame(1, Event::query()->where('operation', Event::OP_SERVICE_STOP_OBSERVED)->count());
        $this->travel(1)->days();

        $this->sync($this->syncer, $this->snapshot());

        $this->assertSame(2, FollowUp::query()->count());
        $this->assertSame(FollowUp::EVIDENCE_OBSERVED, FollowUp::query()->latest('id')->first()->evidence);
    }

    public function test_two_reactivations_levant_made_owe_twice(): void
    {
        $this->reactivate($this->employee);
        $this->travel(1)->days();

        $this->reactivate($this->employee);

        $this->assertSame(2, FollowUp::query()->count());
    }

    // ---- delivery -----------------------------------------------------------------------

    public function test_the_follow_up_is_durable_before_and_whatever_its_delivery(): void
    {
        $this->telegram->failSends();

        $this->reactivate($this->employee)->assertCreated();

        $followUp = FollowUp::query()->sole();
        $delivery = Delivery::query()->sole();
        $this->assertSame('failed', $delivery->status);
        $this->assertSame(FollowUp::STATUS_OPEN, $followUp->status);

        $this->telegram->stopFailing();
        $this->travel(6)->minutes();
        $this->artisan('intake:reactivation-payments-recover')->assertExitCode(0);

        $this->assertSame('sent', $delivery->fresh()->status);
        $this->assertSame(1, FollowUp::query()->count(), 'a retried send owes nothing new');
        $this->assertSame(2, $delivery->fresh()->attempt_count);
    }

    public function test_no_supplier_group_keeps_the_card_owed_until_one_is_configured(): void
    {
        IntakeBotSetting::query()->update(['activation_group_chat_id' => null]);

        $this->reactivate($this->employee);

        $this->assertSame(1, FollowUp::query()->count());
        $this->assertSame(['failed', 'supplier_destination_missing'], [Delivery::query()->sole()->status, Delivery::query()->sole()->error_code]);

        IntakeBotSetting::query()->update(['activation_group_chat_id' => '-1001']);
        $this->travel(6)->minutes();
        app(ReactivationPaymentDeliveryService::class)->recover(10);

        $this->assertSame('sent', Delivery::query()->sole()->status);
    }

    public function test_an_uncertain_card_is_never_sent_again(): void
    {
        $this->reactivate($this->employee);
        Delivery::query()->update(['status' => 'sending', 'last_attempt_at' => now()->subMinutes(20)]);

        app(ReactivationPaymentDeliveryService::class)->recover(10);
        app(ReactivationPaymentDeliveryService::class)->recover(10);

        $this->assertSame('uncertain', Delivery::query()->sole()->status);
        $this->assertSame('not_eligible', app(ReactivationPaymentDeliveryService::class)->retry(Delivery::query()->sole()->id));
        $this->assertCount(1, $this->telegram->renderHistoryFor('-1001'));
    }

    /**
     * Telegram said the card failed, but the supplier saw it and paid. The
     * recovery must not then ask them to pay again.
     */
    public function test_a_paid_follow_up_is_never_carded_again(): void
    {
        $this->telegram->failSends();
        $this->reactivate($this->employee);
        $this->telegram->stopFailing();

        $this->press($this->token());
        $this->assertSame(FollowUp::STATUS_COMPLETED, FollowUp::query()->sole()->status);
        $this->travel(6)->minutes();
        app(ReactivationPaymentDeliveryService::class)->recover(10);

        $card = Delivery::query()->where('recipient', Delivery::TO_SUPPLIER)->sole();
        $this->assertSame(['superseded', 'already_completed'], [$card->status, $card->error_code]);
        $this->assertCount(1, array_filter($this->telegram->renderHistoryFor('-1001'), fn ($m) => ! $m->isEdit()));
    }

    // ---- the supplier pays ---------------------------------------------------------------

    public function test_the_supplier_s_tap_completes_it_and_only_the_owning_operator_hears(): void
    {
        $this->reactivate($this->employee);
        $requestBefore = $this->request->fresh()->toArray();

        $this->press($this->token());

        $followUp = FollowUp::query()->sole();
        $this->assertSame(FollowUp::STATUS_COMPLETED, $followUp->status);
        $this->assertNotNull($followUp->completed_at);
        $this->assertSame(User::query()->where('telegram_chat_id', self::SUPPLIER)->value('id'), $followUp->completed_by_user_id);
        $this->assertSame('✅ تم تسجيل الدفع', $this->ack());

        // The card loses its button and says so.
        $edited = $this->telegram->lastRendered('-1001');
        $this->assertTrue($edited->isEdit());
        $this->assertStringContainsString('✅ تمت معالجة الدفع.', $edited->text);
        $this->assertSame([], $edited->callbackData());

        // The request's own Operator, and nobody else.
        $notice = $this->telegram->lastRendered(self::OPERATOR);
        $this->assertNotNull($notice);
        $this->assertStringContainsString('💳 تمت معالجة الدفع بعد إعادة التفعيل', $notice->text);
        $this->assertStringContainsString('REQR0001', $notice->text);
        $this->assertSame([], $this->telegram->renderHistoryFor(self::COLLEAGUE), 'no Classification-wide broadcast');
        $this->assertSame([], $this->telegram->renderHistoryFor(self::SENDER), 'the requester hears nothing');

        // The request is untouched, and no handoff exists.
        $this->assertSame($requestBefore, $this->request->fresh()->toArray());
        $this->assertSame(0, IntakeSupplierHandoff::query()->count());
        $this->assertSame(1, AuditEvent::where('action', 'intake.reactivation_payment.completed')->count());
    }

    public function test_a_second_tap_changes_nothing(): void
    {
        $this->reactivate($this->employee);
        $token = $this->token();

        $this->press($token);
        $this->press($token);

        $this->assertSame('تمت معالجة هذه الدفعة مسبقاً.', $this->ack());
        $this->assertSame(1, Delivery::query()->where('recipient', Delivery::TO_OPERATOR)->count());
        $this->assertCount(1, $this->telegram->renderHistoryFor(self::OPERATOR));
    }

    public function test_only_a_supplier_may_tap(): void
    {
        $this->reactivate($this->employee);

        $this->press($this->token(), self::OPERATOR);

        $this->assertSame('غير مصرّح لك بهذا الإجراء.', $this->ack());
        $this->assertSame(FollowUp::STATUS_OPEN, FollowUp::query()->sole()->status);
        $this->assertSame(1, AuditEvent::where('action', 'intake.reactivation_payment.completion_denied')->count());
    }

    public function test_a_forged_or_old_button_does_nothing(): void
    {
        $this->telegram->failSends();
        $this->reactivate($this->employee);
        $first = $this->token();
        $this->telegram->stopFailing();
        $this->travel(6)->minutes();
        app(ReactivationPaymentDeliveryService::class)->recover(10);
        $current = $this->token();
        $this->assertNotSame($first, $current, 'every card carries its own token');

        $this->press($first);
        $this->assertSame('تعذر تنفيذ الإجراء أو انتهت صلاحيته.', $this->ack());
        $this->press(Str::random(24));
        $this->assertSame('تعذر تنفيذ الإجراء أو انتهت صلاحيته.', $this->ack());
        $this->assertSame(FollowUp::STATUS_OPEN, FollowUp::query()->sole()->status);

        // The control: the card on screen still works.
        $this->press($current);
        $this->assertSame(FollowUp::STATUS_COMPLETED, FollowUp::query()->sole()->status);
    }

    public function test_one_card_s_button_completes_only_its_own_follow_up(): void
    {
        $other = $this->account('1301', ['payment_due_date' => '2026-09-01', 'classification_id' => $this->company->id]);
        $this->reactivate($this->employee);
        $tokenA = $this->token();
        $this->reactivate($this->employee, ['alias_evidence' => [['source' => 'auth_user', 'email' => 'ahmadsyria1301@shamstar.site']], 'device' => []]);
        $this->assertSame(2, FollowUp::query()->count());

        $this->press($tokenA);

        $this->assertSame(FollowUp::STATUS_COMPLETED, FollowUp::query()->where('starlink_account_id', $this->device->id)->sole()->status);
        $this->assertSame(FollowUp::STATUS_OPEN, FollowUp::query()->where('starlink_account_id', $other->id)->sole()->status);
    }

    public function test_an_external_reactivation_with_no_request_completes_and_tells_no_operator(): void
    {
        $this->request->forceFill(['status' => 'done', 'status_updated_at' => now()->subDay()])->saveQuietly();
        $this->sync($this->syncer, $this->snapshot());
        $this->assertSame(FollowUp::ORIGIN_NONE, FollowUp::query()->sole()->origin, 'a request finished before the return is not its origin');

        $this->press($this->token());

        $this->assertSame(FollowUp::STATUS_COMPLETED, FollowUp::query()->sole()->status);
        $this->assertSame(0, Delivery::query()->where('recipient', Delivery::TO_OPERATOR)->count());
        $this->assertSame([], $this->telegram->renderHistoryFor(self::OPERATOR));
        $this->assertSame('no_originating_request', AuditEvent::where('action', 'intake.reactivation_payment.operator_notice_skipped')->sole()->metadata['reason']);
    }

    public function test_two_open_requests_name_no_origin_and_nobody_is_told(): void
    {
        $this->reactivationRequest('REQR0002', $this->operatorOn('703'));

        $this->reactivate($this->employee);
        $this->assertSame(FollowUp::ORIGIN_AMBIGUOUS, FollowUp::query()->sole()->origin);

        $this->press($this->token());

        $this->assertSame(0, Delivery::query()->where('recipient', Delivery::TO_OPERATOR)->count());
        $this->assertSame('request_ambiguous', AuditEvent::where('action', 'intake.reactivation_payment.operator_notice_skipped')->sole()->metadata['reason']);
    }

    public function test_a_completed_request_stays_completed_and_its_operator_still_hears(): void
    {
        $this->reactivate($this->employee);
        // The Operator finished the request after the line came back.
        $this->request->forceFill(['status' => 'done', 'status_updated_at' => now()])->saveQuietly();
        $before = $this->request->fresh()->toArray();

        $this->press($this->token());

        $this->assertSame($before, $this->request->fresh()->toArray());
        $this->assertSame('done', $this->request->fresh()->status);
        $this->assertNotNull($this->telegram->lastRendered(self::OPERATOR));
    }

    public function test_an_operator_no_longer_on_the_classification_is_not_told(): void
    {
        $this->reactivate($this->employee);
        $this->operator->assignedClassifications()->sync([]);

        $this->press($this->token());

        $this->assertSame(['superseded', 'operator_out_of_scope'], [
            Delivery::query()->where('recipient', Delivery::TO_OPERATOR)->sole()->status,
            Delivery::query()->where('recipient', Delivery::TO_OPERATOR)->sole()->error_code,
        ]);
        $this->assertSame([], $this->telegram->renderHistoryFor(self::OPERATOR));
    }

    /** A notice retried after the request changed hands goes to nobody, not to its old owner. */
    public function test_a_notice_retried_after_the_request_changed_hands_is_not_sent(): void
    {
        $this->reactivate($this->employee);
        $this->telegram->failSendsWhen(fn (string $chat): bool => $chat === self::OPERATOR);
        $this->press($this->token());
        $this->assertSame('failed', Delivery::query()->where('recipient', Delivery::TO_OPERATOR)->sole()->status);

        $this->request->forceFill(['owner_operator_id' => IntakeOperator::query()->where('telegram_id', self::COLLEAGUE)->value('id')])->saveQuietly();
        $this->telegram->stopFailing();
        $this->travel(6)->minutes();
        app(ReactivationPaymentDeliveryService::class)->recover(10);

        $this->assertSame('operator_out_of_scope', Delivery::query()->where('recipient', Delivery::TO_OPERATOR)->sole()->error_code);
        $this->assertSame([], $this->telegram->renderHistoryFor(self::COLLEAGUE));
        $this->assertCount(1, $this->telegram->renderHistoryFor(self::OPERATOR), 'only the failed first attempt');
    }

    public function test_the_recovery_is_scheduled(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('intake:reactivation-payments-recover')->assertExitCode(0);
    }

    // ---- helpers ------------------------------------------------------------------------

    private function operatorOn(string $chat): IntakeOperator
    {
        $user = User::factory()->create(['name' => 'مشغّل '.$chat, 'telegram_chat_id' => $chat]);
        $operator = IntakeOperator::create(['user_id' => $user->id, 'telegram_id' => $chat, 'is_active' => true]);
        $operator->assignedClassifications()->sync([$this->company->id]);

        return $operator->fresh();
    }

    private function reactivationRequest(string $reference, IntakeOperator $owner): IntakeSubmission
    {
        $submission = IntakeSubmission::create([
            'reference' => $reference, 'command' => 'stopped_device_reactivation',
            'identifier_type' => 'account_number', 'identifier_value' => '1300',
            'holder_name' => 'Ahmad', 'device_type' => 'standard', 'sender_telegram_id' => self::SENDER,
            'classification_id' => $this->company->id,
            'priority' => 'normal', 'status' => 'pending', 'approval_status' => 'not_required',
            'owner_operator_id' => $owner->id,
        ]);
        $submission->forceFill(['created_at' => now()->subHours(3)])->saveQuietly();

        return $submission->fresh();
    }

    /** @param array<string,mixed> $overrides */
    private function reactivate(User $by, array $overrides = []): TestResponse
    {
        return $this->report($by, $this->event($overrides));
    }

    /**
     * @param  array<string,mixed>  $overrides
     * @return array<string,mixed>
     */
    private function event(array $overrides = []): array
    {
        $now = CarbonImmutable::now()->utc()->format('Y-m-d\TH:i:s.v\Z');

        return $overrides + [
            'event_id' => (string) Str::uuid(),
            'correlation_id' => (string) Str::uuid(),
            'client_occurred_at' => $now,
            'client_sent_at' => $now,
            'operation' => Event::OP_SERVICE_REACTIVATE,
            'source' => Event::SOURCE_EXTENSION,
            'result' => Event::RESULT_SUCCESS,
            'extension_version' => '0.8.2',
            'alias_evidence' => [['source' => 'auth_user', 'email' => 'ahmadsyria1300@shamstar.site']],
            'device' => ['dish_serial_number' => self::SERIAL],
            'service_line_id' => 'SL-623000-80',
            'provider_account_reference' => self::ACC,
            'product_id' => self::UNLIMITED,
            'details' => ['schedule' => false, 'reactivation_path' => 'ended_line', 'verification' => 'verified'],
        ];
    }

    /** @param array<string,mixed> $payload */
    private function report(User $user, array $payload): TestResponse
    {
        $token = $user->createToken('ops', [PairingService::OPERATIONS_ABILITY], now()->addDay())->plainTextToken;

        return $this->withToken($token)->postJson(self::EVENTS, $payload);
    }

    /** A read-back reactivation that happened at `$at`, recorded now — as a late outbox delivers it. */
    private function recordReactivation(User $by, CarbonImmutable $at): void
    {
        $iso = static fn (CarbonImmutable $t): string => $t->utc()->format('Y-m-d\TH:i:s.v\Z');
        $event = app(StarlinkOperationEventRecorder::class)->record(
            (string) Str::uuid(), Event::OP_SERVICE_REACTIVATE, Event::SOURCE_EXTENSION, Event::RESULT_SUCCESS,
            account: $this->device,
            performedBy: $by,
            details: ['verification' => 'verified', 'reactivation_path' => 'ended_line'],
            clientTime: ClientOperationTime::assess($iso($at), $iso(CarbonImmutable::now()), CarbonImmutable::now()),
        );
        $this->assertSame(Event::TIME_CLIENT, $event->occurred_at_source);
        app(ReactivationPaymentFollowUpService::class)->considerRecordedReactivation($event);
    }

    /** A pause Starlink accepted for later, as the Extension reports it: not immediate, with its stop date. */
    private function schedulePause(CarbonImmutable $effectiveAt): void
    {
        $this->report($this->employee, $this->event([
            'operation' => Event::OP_SERVICE_PAUSE,
            'product_id' => null,
            'details' => ['is_immediate' => false, 'effective_at' => $effectiveAt->utc()->format('Y-m-d\TH:i:s\Z')],
        ]))->assertCreated();
    }

    /** Starlink's own Resume, reported from its page — at a time LEVANT trusts, or an hour out. */
    private function cancelPause(bool $untrusted = false): void
    {
        $at = CarbonImmutable::now()->subHours($untrusted ? 1 : 0)->utc()->format('Y-m-d\TH:i:s.v\Z');
        $this->report($this->employee, $this->event([
            'operation' => Event::OP_SERVICE_PAUSE_CANCELLED, 'source' => Event::SOURCE_STARLINK_UI,
            'product_id' => null, 'details' => [],
            'client_occurred_at' => $at, 'client_sent_at' => $at,
        ]))->assertCreated();
    }

    /** A pause Starlink's page sent with `isImmediate: true`, accepted. */
    private function immediatePause(): void
    {
        $this->report($this->employee, $this->event([
            'operation' => Event::OP_SERVICE_PAUSE, 'source' => Event::SOURCE_STARLINK_UI,
            'product_id' => null, 'details' => ['is_immediate' => true],
        ]))->assertCreated();
    }

    private function assertNotOwedBecauseOf(Event $doubt): void
    {
        $audit = AuditEvent::where('action', 'intake.reactivation_payment.not_created')->sole();
        $this->assertSame('stop_unproven', $audit->metadata['reason']);
        $this->assertSame($doubt->id, $audit->metadata['doubt_event_id']);
    }

    /** The token on the supplier's newest card. */
    private function token(): string
    {
        $card = collect($this->telegram->renderHistoryFor('-1001'))->reverse()
            ->first(fn ($message) => str_starts_with((string) ($message->callbackData()[0] ?? ''), 'rpf:p:'));
        $this->assertNotNull($card, 'no supplier card carries a button');

        return substr((string) $card->callbackData()[0], 6);
    }

    private function press(string $token, string $from = self::SUPPLIER): void
    {
        app(IntakeBotService::class)->handle(['callback_query' => [
            'id' => 'cb'.random_int(1000, 999999),
            'from' => ['id' => (int) $from],
            'message' => ['message_id' => 77, 'chat' => ['id' => -1001]],
            'data' => 'rpf:p:'.$token,
        ]]);
    }

    private function ack(): string
    {
        return (string) ($this->telegram->lastCallbackAcknowledgement()['text'] ?? '');
    }

    /**
     * Every snapshot is read the moment it is built, as a browser reads it,
     * unless a test says when (`observed_at`): a stop clears a suspension
     * only from a fresh read.
     *
     * @param  array<string,mixed>  $overrides
     * @return array<string,mixed>
     */
    protected function payload(array $overrides = []): array
    {
        return $this->snapshotPayload($overrides + ['observed_at' => CarbonImmutable::now()->toIso8601ZuluString()]);
    }

    /** Suspended, not paused, with Starlink's billing category beside it. */
    private function held(): ProviderSnapshot
    {
        return $this->snapshot(['service_line' => $this->heldLine(), 'suspensions' => ['categories' => [1], 'read_error' => null]]);
    }

    /** @return array<string,mixed> */
    private function heldLine(): array
    {
        return ['subscription' => [
            'product_id' => self::UNLIMITED, 'product_description' => 'Roam - Unlimited',
            'active' => false, 'is_suspended' => true, 'is_paused' => false,
        ]];
    }

    /**
     * Stopped by somebody: paused, or ended (a company «إيقاف»).
     *
     * @return array<string,mixed>
     */
    private function stoppedLine(bool $paused): array
    {
        return ['subscription' => [
            'product_id' => self::UNLIMITED, 'product_description' => 'Roam - Unlimited',
            'active' => false, 'is_suspended' => false, 'is_paused' => $paused,
        ]];
    }

    /** @return array<string,mixed> the `service_line` override */
    private function line(bool $active = true): array
    {
        return ['subscription' => [
            'product_id' => self::UNLIMITED, 'product_description' => 'Roam - Unlimited',
            'active' => $active, 'is_suspended' => false, 'is_paused' => false,
        ]];
    }
}
