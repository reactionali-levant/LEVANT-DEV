<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Conversion\RequestConversionService;
use App\Modules\StarlinkIntake\Services\IntakeApprovalService;
use App\Modules\StarlinkIntake\Services\SubmissionStatusService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\SeedsOperationalAnalytics;
use Tests\TestCase;

/**
 * What each number on the operations dashboard MEANS.
 *
 * The owner's rule, which every test here is a case of: an operation is an
 * EVENT, counted when it finished, as the type it finished as; the estate is a
 * SNAPSHOT, counted as it is now. A device stopped on the 5th and reactivated
 * on the 10th is one stop, one reactivation, and not suspended.
 */
final class DashboardAnalyticsSemanticsTest extends TestCase
{
    use RefreshDatabase;
    use SeedsOperationalAnalytics;

    private Entity $entity;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(CarbonImmutable::parse('2026-09-20 12:00:00'));
        $this->entity = $this->entityIn($this->classification('شركة الشام'), 'فرع الشمال');
        $this->admin = $this->admin();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- A / B: events and the current state are separate truths --------------------

    public function test_a_device_stopped_and_reactivated_in_one_month_is_one_of_each_and_not_suspended_now(): void
    {
        $this->account('1300', $this->entity, 'فعال');
        $this->request('device_stop', $this->entity, 'done', ['status_updated_at' => '2026-09-05 10:00:00']);
        $this->request('stopped_device_reactivation', $this->entity, 'done', ['status_updated_at' => '2026-09-10 10:00:00']);

        $data = $this->analyticsFor($this->admin)->assertOk()->json();

        $this->assertSame(1, $data['operations']['operations']['device_stop']['count']);
        $this->assertSame(1, $data['operations']['operations']['stopped_device_reactivation']['count']);
        $this->assertSame(0, $data['inventory']['suspended_now']);
        $this->assertSame(1, $data['inventory']['active_now']);
    }

    public function test_a_device_stopped_and_still_stopped_is_one_stop_and_suspended_now(): void
    {
        $this->account('1300', $this->entity, 'إيقاف مؤقت');
        $this->request('device_stop', $this->entity, 'done');

        $data = $this->analyticsFor($this->admin)->assertOk()->json();

        $this->assertSame(1, $data['operations']['operations']['device_stop']['count']);
        $this->assertSame(1, $data['inventory']['suspended_now']);
        $this->assertSame(0, $data['inventory']['active_now']);
    }

    public function test_stop_and_temporary_stop_stay_separate_although_both_suspend(): void
    {
        $this->request('device_stop', $this->entity, 'done');
        $this->request('device_temporary_stop', $this->entity, 'done', ['identifier_value' => '1301']);

        $ops = $this->analyticsFor($this->admin)->json('operations.operations');

        $this->assertSame(1, $ops['device_stop']['count']);
        $this->assertSame(1, $ops['device_temporary_stop']['count']);
    }

    // ---- C / D: the final command, and success only --------------------------------

    /**
     * The three truths about one converted request, side by side.
     *
     * What the requester ASKED for (the filed type), what Operations DID (the
     * final command, once it finished), and that the two differed (one
     * conversion). The filed type used to read the current command, which
     * called a fault a filed reactivation.
     */
    public function test_a_fault_converted_to_a_reactivation_counts_as_a_reactivation_and_one_conversion(): void
    {
        $request = $this->request('fault', $this->entity, 'done');
        $this->conversion($request, 'fault', 'stopped_device_reactivation', '2026-09-03 11:00:00');

        $data = $this->analyticsFor($this->admin)->assertOk()->json();

        $this->assertSame(1, $data['requests']['filed_by_type']['fault'], 'the requester filed a fault');
        $this->assertSame(0, $data['requests']['filed_by_type']['stopped_device_reactivation'], 'nobody filed a reactivation');
        $this->assertSame(1, $data['operations']['operations']['stopped_device_reactivation']['count']);
        $this->assertSame(0, $data['operations']['operations']['fault']['count']);
        $this->assertSame(1, $data['operations']['total'], 'the original and the target were both counted');
        $this->assertSame(1, $data['requests']['conversions']['total']);
        $this->assertSame(
            [['from' => 'fault', 'to' => 'stopped_device_reactivation', 'count' => 1]],
            $data['requests']['conversions']['pairs'],
        );
        $this->assertSame(1, $data['requests']['conversions']['filed_converted']);
    }

    public function test_a_request_converted_twice_is_filed_as_its_first_type_and_done_as_its_last(): void
    {
        $request = $this->request('fault', $this->entity, 'done');
        $this->conversion($request, 'fault', 'device_stop', '2026-09-03 11:00:00');
        $this->conversion($request, 'device_stop', 'stopped_device_reactivation', '2026-09-04 11:00:00');

        $data = $this->analyticsFor($this->admin)->json();

        $this->assertSame(1, $data['requests']['filed_by_type']['fault']);
        $this->assertSame(0, $data['requests']['filed_by_type']['device_stop'], 'an intermediate type was never filed');
        $this->assertSame(0, $data['requests']['filed_by_type']['stopped_device_reactivation']);
        $this->assertSame(1, $data['operations']['total']);
        $this->assertSame(1, $data['operations']['operations']['stopped_device_reactivation']['count']);
        $this->assertSame(0, $data['operations']['operations']['fault']['count']);
        $this->assertSame(2, $data['requests']['conversions']['total']);
        $this->assertSame(1, $data['requests']['conversions']['requests']);
    }

    public function test_a_converted_request_still_in_progress_is_filed_as_its_original_type_and_is_no_operation(): void
    {
        $request = $this->request('fault', $this->entity, 'pending');
        $this->conversion($request, 'fault', 'stopped_device_reactivation', '2026-09-03 11:00:00');

        $data = $this->analyticsFor($this->admin)->json();

        $this->assertSame(1, $data['requests']['filed_by_type']['fault']);
        $this->assertSame(0, $data['operations']['total'], 'nothing has been done yet');
        $this->assertSame(1, $data['requests']['conversions']['total']);
    }

    public function test_an_unconverted_request_is_filed_as_its_own_command(): void
    {
        $this->request('device_stop', $this->entity, 'pending');
        $this->request('password_change', $this->entity, 'done', ['identifier_value' => '1301']);

        $filed = $this->analyticsFor($this->admin)->json('requests.filed_by_type');

        $this->assertSame(1, $filed['device_stop']);
        $this->assertSame(1, $filed['password_change']);
        $this->assertSame(0, $filed['unknown']);
    }

    /**
     * The invariant the filed type rests on, through the real service.
     *
     * `RequestConversionService` writes the history row, the new command and
     * the revision in ONE transaction, so a converted request always has the
     * history that names its original type.
     */
    public function test_a_real_conversion_leaves_the_history_the_filed_type_is_read_from(): void
    {
        $operatorUser = $this->operatorOf([$this->entity->classification()->firstOrFail()]);
        $operator = IntakeOperator::query()->where('user_id', $operatorUser->id)->firstOrFail();
        // Every conversion now waits for the Classification Supervisor, and one
        // nobody could approve is refused — so the branch has one.
        $this->supervisorOf($this->entity->classification()->firstOrFail());
        // Only the request's owner converts it (claim rule, 2026-10-22).
        $request = $this->request('fault', $this->entity, 'pending', ['owner_operator_id' => $operator->id]);

        $result = app(RequestConversionService::class)
            ->convert($operator, $request->id, 0, 'stopped_device_reactivation', 'التشخيص الفعلي بعد الفحص');

        $this->assertTrue($result->ok(), 'the conversion itself was refused');
        $fresh = $request->fresh();
        $this->assertSame(1, $fresh->command_revision);
        $this->assertSame('stopped_device_reactivation', $fresh->command);
        $this->assertSame(['fault'], $fresh->conversions()->pluck('from_command')->all());
        $this->assertSame(1, $this->analyticsFor($this->admin)->json('requests.filed_by_type.fault'));
    }

    /**
     * A conversion the Classification Supervisor REJECTED changed nothing —
     * the request went back to its type — so it is not a conversion in the
     * counts, and the request is not «converted» in the cohort rate, even
     * though its revision moved twice. The filed type is untouched.
     */
    public function test_a_rejected_conversion_is_not_counted_as_a_conversion(): void
    {
        $classification = $this->entity->classification()->firstOrFail();
        $operator = IntakeOperator::query()->where('user_id', $this->operatorOf([$classification])->id)->firstOrFail();
        $supervisorUser = $this->supervisorOf($classification);
        $supervisor = IntakePartySupervisor::query()->where('user_id', $supervisorUser->id)->firstOrFail();
        $conversions = app(RequestConversionService::class);
        $approvals = app(IntakeApprovalService::class);

        $rejected = $this->request('fault', $this->entity, 'pending', ['owner_operator_id' => $operator->id]);
        $this->assertTrue($conversions->convert($operator, $rejected->id, 0, 'device_stop', 'اقتراح مرفوض')->ok());
        $this->assertSame('conversion_rejected', $approvals->reject($supervisor, $rejected->id, 1)->status);
        $this->assertSame(2, (int) $rejected->fresh()->command_revision);

        $approved = $this->request('fault', $this->entity, 'pending', ['owner_operator_id' => $operator->id]);
        $this->assertTrue($conversions->convert($operator, $approved->id, 0, 'stopped_device_reactivation', 'اقتراح مقبول')->ok());
        $this->assertSame('approved', $approvals->approve($supervisor, $approved->id, 1)->status);

        $data = $this->analyticsFor($this->admin)->json('requests');
        $this->assertSame(1, $data['conversions']['total'], 'a rejected conversion was counted');
        $this->assertSame(1, $data['conversions']['filed_converted']);
        $this->assertSame([['from' => 'fault', 'to' => 'stopped_device_reactivation', 'count' => 1]], $data['conversions']['pairs']);
        $this->assertSame(2, $data['filed_by_type']['fault']);
    }

    public function test_a_converted_row_with_no_history_is_unknown_and_never_given_a_type(): void
    {
        // Cannot be produced by the service (see the test above); a row broken
        // by hand is counted as unknown rather than as the type it now carries.
        $this->request('stopped_device_reactivation', $this->entity, 'pending', ['command_revision' => 1]);

        $filed = $this->analyticsFor($this->admin)->json('requests.filed_by_type');

        $this->assertSame(1, $filed['unknown']);
        $this->assertSame(0, $filed['stopped_device_reactivation']);
    }

    public function test_the_query_count_does_not_grow_with_the_number_of_converted_requests(): void
    {
        $convert = function (int $n): void {
            foreach (range(1, $n) as $i) {
                $request = $this->request('fault', $this->entity, 'done', ['identifier_value' => (string) (5000 + $i)]);
                $this->conversion($request, 'fault', 'stopped_device_reactivation', '2026-09-03 11:00:00');
            }
        };
        $convert(1);
        // Warm-up: the first sign-in also enrols two-factor, which is not the
        // dashboard's cost.
        $this->analyticsFor($this->admin)->assertOk();
        $one = $this->queriesFor($this->admin);

        $convert(25);
        $many = $this->queriesFor($this->admin);

        $this->assertSame($one, $many, 'a per-request query crept in');
        $this->assertSame(26, $this->analyticsFor($this->admin)->json('requests.filed_by_type.fault'));
    }

    public function test_a_reactivation_that_was_not_done_is_an_outcome_and_not_an_operation(): void
    {
        $this->request('stopped_device_reactivation', $this->entity, 'not_done');

        $data = $this->analyticsFor($this->admin)->json();

        $this->assertSame(0, $data['operations']['operations']['stopped_device_reactivation']['count']);
        $this->assertSame(1, $data['requests']['outcomes']['not_done']);
        $this->assertSame(0, $data['requests']['outcomes']['done']);
    }

    public function test_a_supervisors_refusal_is_a_rejection_and_never_a_not_done(): void
    {
        // The approval service writes status = not_done with rejected_at and no
        // status_updated_at; it never reached an Operator.
        $this->request('device_stop', $this->entity, 'not_done', [
            'approval_status' => IntakeSubmission::APPROVAL_REJECTED,
            'rejected_at' => '2026-09-06 10:00:00',
            'status_updated_at' => null,
        ]);

        $outcomes = $this->analyticsFor($this->admin)->json('requests.outcomes');

        $this->assertSame(1, $outcomes['rejected']);
        $this->assertSame(0, $outcomes['not_done']);
    }

    // ---- E / L: the completion time decides the period ------------------------------

    public function test_a_request_filed_last_month_and_finished_this_month_belongs_to_this_month(): void
    {
        $this->request('device_stop', $this->entity, 'done', [
            'created_at' => '2026-08-20 09:00:00',
            'status_updated_at' => '2026-09-03 10:00:00',
        ]);

        $this->assertSame(1, $this->analyticsFor($this->admin, 'this_month')->json('operations.operations.device_stop.count'));
        $previous = $this->analyticsFor($this->admin, 'previous_month')->json();
        $this->assertSame(0, $previous['operations']['operations']['device_stop']['count']);
        // It was FILED in August, and that is counted where filing is counted.
        $this->assertSame(1, $previous['requests']['outcomes']['filed']);
    }

    public function test_the_month_boundary_puts_each_completion_in_exactly_one_period(): void
    {
        $this->request('fault', $this->entity, 'done', ['created_at' => '2026-08-30 09:00:00', 'status_updated_at' => '2026-08-31 23:59:59']);
        $this->request('fault', $this->entity, 'done', ['created_at' => '2026-08-30 09:00:00', 'status_updated_at' => '2026-09-01 00:00:00', 'identifier_value' => '1301']);

        $this_ = $this->analyticsFor($this->admin, 'this_month')->json();
        $previous = $this->analyticsFor($this->admin, 'previous_month')->json();

        $this->assertSame(1, $this_['operations']['operations']['fault']['count']);
        $this->assertSame(1, $previous['operations']['operations']['fault']['count']);
        $this->assertSame(['date' => '2026-09-01', 'fault' => 1], array_intersect_key($this_['operations']['trend'][0], ['date' => 0, 'fault' => 0]));
        $last = $previous['operations']['trend'][count($previous['operations']['trend']) - 1];
        $this->assertSame(['date' => '2026-08-31', 'fault' => 1], array_intersect_key($last, ['date' => 0, 'fault' => 0]));
        $this->assertSame('2026-08-01T00:00:00+00:00', $previous['period']['start']);
        $this->assertSame('2026-08-31T23:59:59+00:00', $previous['period']['end']);
        $this->assertSame(31, $previous['period']['days']);
        $this->assertSame('2026-09-01T00:00:00+00:00', $this_['period']['start']);
        $this->assertSame('2026-09-20T12:00:00+00:00', $this_['period']['end']);
    }

    public function test_the_period_is_reported_in_the_application_timezone(): void
    {
        config()->set('app.timezone', 'Asia/Damascus');

        $period = $this->analyticsFor($this->admin)->json('period');

        $this->assertSame('Asia/Damascus', $period['timezone']);
        $this->assertSame('2026-09-01T00:00:00+03:00', $period['start']);
        $this->assertSame('2026-09-20T15:00:00+03:00', $period['end']);
    }

    public function test_a_note_added_after_completion_does_not_move_the_completion(): void
    {
        // `SubmissionStatusService` used to restamp status_updated_at on a
        // note-only edit, which moved September's fault into October.
        $request = $this->request('fault', $this->entity, 'done', ['status_updated_at' => '2026-09-05 10:00:00']);

        app(SubmissionStatusService::class)->change($this->admin, $request, null, 'ملاحظة لاحقة', true);

        $fresh = $request->fresh();
        $this->assertSame('ملاحظة لاحقة', $fresh->note);
        $this->assertSame('2026-09-05 10:00:00', $fresh->status_updated_at?->format('Y-m-d H:i:s'));

        // Control: a real status change still restamps it.
        app(SubmissionStatusService::class)->change($this->admin, $fresh, IntakeSubmission::STATUS_NOT_DONE, null, false);
        $this->assertSame('2026-09-20 12:00:00', $request->fresh()->status_updated_at?->format('Y-m-d H:i:s'));
    }

    // ---- G: operations and devices differ ------------------------------------------

    public function test_repeated_work_on_one_device_is_counted_as_operations_and_as_devices(): void
    {
        $this->request('device_stop', $this->entity, 'done', ['identifier_value' => '1300', 'status_updated_at' => '2026-09-03 10:00:00']);
        $this->request('device_stop', $this->entity, 'done', ['identifier_value' => '1300', 'status_updated_at' => '2026-09-12 10:00:00']);
        $this->request('device_stop', $this->entity, 'done', ['identifier_value' => '1301']);

        $stop = $this->analyticsFor($this->admin)->json('operations.operations.device_stop');

        $this->assertSame(['count' => 3, 'devices' => 2], $stop);
    }

    // ---- F: payments -----------------------------------------------------------------

    public function test_one_supplier_payment_account_paid_twice_in_the_period_counts_once(): void
    {
        $this->payment('ACC-1', '2026-09-08', '100.00');
        $this->payment('ACC-1', '2026-09-09', '30.00');
        $this->payment('ACC-2', '2026-09-09', '55.00');
        $this->payment('ACC-3', '2026-08-30', '999.00');

        // Finance reads the ledger by role; an administrator no longer does.
        $finance = $this->analyticsFor($this->financeUser())->json('finance');

        $this->assertSame(2, $finance['accounts']);
        $this->assertSame(3, $finance['entry_count']);
        $this->assertSame('185.00', $finance['total_amount_usd']);
        $this->assertSame(2, $finance['paid_days']);
    }

    public function test_the_account_payment_date_column_is_not_offered_as_a_monthly_payment_count(): void
    {
        /*
         * `starlink_accounts.payment_date` is Starlink's billing day (Provider
         * Sync writes it; the workbook still sends its `=DAY(payment_due_date)`):
         * a day-of-month with no month or year. "Paid this month" cannot be read
         * from it, so the dashboard does not pretend to — this pins that no
         * inventory figure is built from it.
         */
        $this->account('1300', $this->entity, 'فعال', ['payment_date' => '5']);

        $inventory = $this->analyticsFor($this->admin)->json('inventory');

        foreach (array_keys($inventory) as $key) {
            $this->assertStringNotContainsString('paid', $key);
            $this->assertStringNotContainsString('payment', $key);
        }
    }

    // ---- N / O ----------------------------------------------------------------------

    public function test_a_soft_deleted_request_is_not_counted(): void
    {
        $this->request('device_stop', $this->entity, 'done', ['deleted_at' => '2026-09-06 10:00:00']);
        $this->request('device_stop', $this->entity, 'done', ['identifier_value' => '1301']);

        $this->assertSame(1, $this->analyticsFor($this->admin)->json('operations.operations.device_stop.count'));
    }

    public function test_legacy_and_unknown_statuses_are_kept_apart_and_never_read_as_active_or_suspended(): void
    {
        $this->account('1300', $this->entity, 'فعال');
        $this->account('1301', $this->entity, 'ايقاف مؤقت');
        $this->account('1302', $this->entity, 'محجوز');
        $this->account('1303', $this->entity, 'غير فعال');
        $this->account('1304', $this->entity, null);
        $this->account('1305', $this->entity, 'فعالة');

        $inventory = $this->analyticsFor($this->admin)->json('inventory');

        $this->assertSame(6, $inventory['total']);
        $this->assertSame(1, $inventory['active_now']);
        $this->assertSame(1, $inventory['suspended_now'], 'the hamza-less alias is the canonical status');
        $buckets = collect($inventory['by_service_status'])->mapWithKeys(fn (array $b): array => [($b['status'] ?? $b['kind']) => [$b['kind'], $b['count']]]);
        $this->assertSame(['legacy', 1], $buckets['محجوز']);
        $this->assertSame(['legacy', 1], $buckets['غير فعال']);
        $this->assertSame(['unset', 1], $buckets['unset']);
        $this->assertSame(['other', 1], $buckets['other']);
        $this->assertSame(['canonical', 0], $buckets['محظور'], 'an approved status with no accounts is a real zero');
    }

    /**
     * The package split reads LEVANT's plan amount, not the `package` column.
     *
     * `package` is written only by the activation workflow, so most of the
     * estate carried null there and the chart read «غير محدد». The amount is
     * what sync and the workbook keep current: 65.00 is 100GB, 130.00 is
     * Unlimited, anything else — null, a provider price, 65.50 — is unknown.
     * The `package` values planted here disagree with the amounts on purpose,
     * so a split still read from `package` fails every assertion.
     */
    public function test_the_package_split_is_read_from_the_plan_amount_and_writes_nothing(): void
    {
        $this->account('1300', $this->entity, 'فعال', ['financial_value_amount' => '65.00', 'package' => 'unlimited']);
        $this->account('1301', $this->entity, 'فعال', ['financial_value_amount' => '65.00', 'package' => 'unlimited']);
        $this->account('1302', $this->entity, 'فعال', ['financial_value_amount' => '130.00', 'package' => '100gb']);
        $this->account('1303', $this->entity, 'فعال', ['financial_value_amount' => null, 'package' => '100gb']);
        $this->account('1304', $this->entity, 'فعال', ['financial_value_amount' => '95.00']);
        $this->account('1305', $this->entity, 'فعال', ['financial_value_amount' => '65.50']);
        $before = DB::table('starlink_accounts')->orderBy('id')->get(['id', 'package', 'financial_value_amount', 'updated_at'])->map(fn (object $row): array => (array) $row)->all();

        $response = $this->analyticsFor($this->admin);

        $this->assertSame(['100gb' => 2, 'unlimited' => 1, 'unknown' => 3], $response->json('inventory.by_package'));
        $this->assertSame($before, DB::table('starlink_accounts')->orderBy('id')->get(['id', 'package', 'financial_value_amount', 'updated_at'])->map(fn (object $row): array => (array) $row)->all(), 'nothing is written back');
        // A category leaves; an amount never does.
        $this->assertStringNotContainsString('65.5', (string) $response->getContent());
        $this->assertStringNotContainsString('95.00', (string) $response->getContent());
    }

    // ---- requests, speed and activations -----------------------------------------------

    public function test_open_awaiting_and_actionable_are_counted_now(): void
    {
        $this->request('fault', $this->entity, 'pending');
        $this->request('device_stop', $this->entity, 'pending', ['approval_status' => IntakeSubmission::APPROVAL_PENDING, 'identifier_value' => '1301']);
        $this->request('device_stop', $this->entity, 'pending', ['approval_status' => IntakeSubmission::APPROVAL_APPROVED, 'identifier_value' => '1302']);

        $outcomes = $this->analyticsFor($this->admin)->json('requests.outcomes');

        $this->assertSame(3, $outcomes['open_now']);
        $this->assertSame(1, $outcomes['awaiting_approval_now']);
        $this->assertSame(2, $outcomes['actionable_now']);
    }

    public function test_lead_time_oldest_open_and_overdue(): void
    {
        $this->request('fault', $this->entity, 'done', ['created_at' => '2026-09-05 08:00:00', 'status_updated_at' => '2026-09-05 10:00:00']);
        $this->request('fault', $this->entity, 'done', ['created_at' => '2026-09-05 08:00:00', 'status_updated_at' => '2026-09-05 14:00:00', 'identifier_value' => '1301']);
        // fault SLA is 12h: 13h old is overdue. A stop has none, so 24h: 23h is not.
        $this->request('fault', $this->entity, 'pending', ['created_at' => '2026-09-19 23:00:00', 'identifier_value' => '1302']);
        $this->request('device_stop', $this->entity, 'pending', ['created_at' => '2026-09-19 13:00:00', 'identifier_value' => '1303']);

        $performance = $this->analyticsFor($this->admin)->json('requests.performance');

        $this->assertEquals(['count' => 2, 'median_hours' => 4.0, 'p90_hours' => 6.0, 'p95_hours' => 6.0], $performance['lead_time']);
        $this->assertEquals(23.0, $performance['oldest_open_hours']);
        $this->assertSame(1, $performance['overdue_now']);
    }

    public function test_activation_decisions_are_filed_by_their_processing_time(): void
    {
        $this->activationJob($this->entity, 'activated', '2026-09-05 10:00:00', ['package' => '100gb', 'device_type' => 'standard']);
        $this->activationJob($this->entity, 'activated', '2026-09-06 10:00:00', ['package' => 'unlimited', 'device_type' => 'mini']);
        $this->activationJob($this->entity, 'failed', '2026-09-07 10:00:00');
        $this->activationJob($this->entity, 'activated', '2026-08-31 10:00:00');
        $this->activationJob($this->entity, 'pending', null, ['created_at' => '2026-09-18 12:00:00']);
        $this->activationJob($this->entity, 'dispatch_failed', null, ['created_at' => '2026-09-19 12:00:00']);

        $activations = $this->analyticsFor($this->admin)->json('activations');

        $this->assertSame(2, $activations['activated']);
        $this->assertSame(1, $activations['failed']);
        $this->assertEquals(66.7, $activations['success_rate']);
        $this->assertSame(['100gb' => 1, 'unlimited' => 1, 'commercial' => 0, 'other' => 0], $activations['by_package']);
        $this->assertSame(['standard' => 1, 'mini' => 1, 'other' => 0], $activations['by_device_type']);
        $this->assertSame(2, $activations['waiting_total']);
        $this->assertSame(1, $activations['waiting_now']['dispatch_failed']);
        $this->assertEquals(48.0, $activations['oldest_waiting_hours']);
    }

    public function test_no_decisions_is_no_success_rate_rather_than_zero(): void
    {
        $this->assertNull($this->analyticsFor($this->admin)->json('activations.success_rate'));
    }

    // ---- the read is a read -----------------------------------------------------------

    public function test_opening_the_dashboard_writes_nothing(): void
    {
        $this->account('1300', $this->entity, 'فعال');
        $this->request('device_stop', $this->entity, 'done');
        $this->activationJob($this->entity, 'pending', null);
        $before = $this->fingerprint();

        foreach (['today', 'this_month', 'last_90_days'] as $period) {
            $this->analyticsFor($this->admin, $period)->assertOk();
        }

        $this->assertSame($before, $this->fingerprint());
    }

    public function test_an_unknown_period_is_refused(): void
    {
        $this->analyticsFor($this->admin, 'forever')
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_error');
    }

    // ---- helpers ------------------------------------------------------------------------

    private function queriesFor(User $user): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->analyticsFor($user)->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    /** @return array<string,mixed> */
    private function fingerprint(): array
    {
        $out = [];
        foreach (['intake_submissions', 'starlink_accounts', 'intake_activation_jobs', 'intake_submission_conversions', 'provider_billing_entries', 'audit_events'] as $table) {
            $out[$table] = [
                DB::table($table)->count(),
                DB::table($table)->max(in_array($table, ['intake_submission_conversions', 'audit_events'], true) ? 'id' : 'updated_at'),
            ];
        }

        return $out;
    }

    private function payment(string $acc, string $paidOn, string $amount): void
    {
        $entry = new ProviderBillingEntry;
        $entry->public_id = (string) Str::ulid();
        $entry->submission_uuid = (string) Str::uuid();
        $entry->acc_snapshot = $acc;
        $entry->billing_account = 'bg.6';
        $entry->amount_usd = $amount;
        $entry->billing_month = substr($paidOn, 0, 7);
        $entry->due_date = $paidOn;
        $entry->paid_on = $paidOn;
        $entry->match_state = ProviderBillingEntry::MATCHED;
        $entry->recorded_by_user_id = $this->admin->id;
        $entry->recorded_at = now();
        $entry->save();
    }
}
