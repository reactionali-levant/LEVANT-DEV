<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Console\Commands\MarkProviderServiceSchedulesDueCommand;
use App\Modules\Accounts\Models\ProviderServiceSchedule;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\StarlinkOperationEvent;
use App\Modules\Accounts\Services\ProviderServiceScheduleService;
use App\Modules\Accounts\Services\ProviderSync\ProviderSnapshot;
use App\Platform\Audit\AuditEvent;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\SyncsProviderSnapshots;
use Tests\TestCase;

final class ProviderServiceScheduleTest extends TestCase
{
    use RefreshDatabase;
    use SyncsProviderSnapshots;

    private User $actor;

    private StarlinkAccount $subject;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-18T12:00:00Z'));
        $this->actor = User::factory()->create();
        $this->subject = $this->account('1300', ['acc_number' => self::ACC, 'serial_number' => self::SERIAL]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function observe(array $subscription, string $read = '2026-11-18T12:00:00Z', ?string $cause = null, array $errors = []): ?array
    {
        $payload = $this->payload(['observed_at' => $read, 'read_errors' => $errors]);
        $payload['account']['provider_account_reference'] = $this->subject->acc_number;
        $payload['service_line']['account_reference_id'] = $this->subject->acc_number;
        $payload['service_line']['subscription'] = array_replace($payload['service_line']['subscription'], $subscription);

        return DB::transaction(function () use ($payload, $cause): ?array {
            $account = StarlinkAccount::whereKey($this->subject->id)->lockForUpdate()->firstOrFail();

            return app(ProviderServiceScheduleService::class)->observe($account, ProviderSnapshot::fromValidated($payload), $this->actor, $cause);
        });
    }

    /**
     * The sweep marks the row due once. Since the owner's ruling of
     * 2026-11-20 it also writes «إيقاف مؤقت» — but only for a line LEVANT
     * holds ACTIVE (next test); this one holds another status, which the date
     * leaves exactly as it is.
     */
    public function test_due_date_marks_only_local_unverified_state_and_is_idempotent(): void
    {
        $this->subject->forceFill(['service_status' => 'غير مفعل بعد'])->saveQuietly();
        $before = $this->subject->fresh()->service_status;
        $this->assertSame('scheduled', $this->observe(['end_date' => '2026-11-18T15:01:00+03:00'])['state']);
        $row = ProviderServiceSchedule::firstOrFail();
        $this->assertSame('2026-11-18T12:01:00+00:00', $row->effective_at->toIso8601String());
        CarbonImmutable::setTestNow('2026-11-18T12:01:00Z');
        $service = app(ProviderServiceScheduleService::class);
        $this->assertSame(1, $service->markDue(100, true));
        $this->assertSame('scheduled', $row->fresh()->state);
        $this->assertSame(1, $service->markDue());
        $this->assertSame(0, $service->markDue());
        $this->assertSame('due_unverified', $row->fresh()->state);
        $this->assertSame($before, $this->subject->fresh()->service_status);
        $this->assertNull($row->fresh()->status_applied_at);
        $this->assertSame(0, StarlinkOperationEvent::count());
    }

    public function test_missing_error_stale_and_future_readings_cannot_cancel_or_replace(): void
    {
        $this->observe(['end_date' => '2026-12-01T00:00:00Z']);
        foreach ([
            [[], '2026-11-18T12:00:01Z', []],
            [['end_date' => null], '2026-11-18T12:00:01Z', [['source' => 'service_line', 'reason' => 'failed']]],
            [['end_date' => null], '2026-11-18T11:59:59Z', []],
            [['end_date' => null], '2026-11-18T12:00:31Z', []],
            [['end_date' => 'not a date'], '2026-11-18T12:00:02Z', []],
        ] as [$fields, $read, $errors]) {
            $this->assertNull($this->observe($fields, $read, null, $errors));
            $this->assertSame('scheduled', ProviderServiceSchedule::firstOrFail()->state);
        }
        $this->assertSame('cancelled', $this->observe(['end_date' => null], '2026-11-18T12:00:02Z')['state']);
        $this->assertNull($this->observe(['end_date' => '2026-12-02T00:00:00Z'], '2026-11-18T12:00:01Z'));
        $this->assertSame('cancelled', ProviderServiceSchedule::firstOrFail()->state);
    }

    public function test_explicit_null_without_previous_schedule_keeps_cancellation_watermark(): void
    {
        $this->observe(['end_date' => null]);
        $this->assertNull($this->observe(['end_date' => '2026-12-01T00:00:00Z'], '2026-11-18T11:59:59Z'));
        $this->assertSame('cancelled', ProviderServiceSchedule::firstOrFail()->state);
    }

    public function test_only_actual_pause_or_inactive_evidence_fulfils_schedule(): void
    {
        $this->observe(['end_date' => '2026-12-01T00:00:00Z', 'can_resume_service' => true]);
        $this->assertNull($this->observe([], '2026-11-18T12:00:01Z', 'suspended'));
        $result = $this->observe([], '2026-11-18T12:00:02Z', 'paused');
        $this->assertSame('fulfilled', $result['state']);
        $this->assertNotNull($result['confirmed_at']);
        $this->assertSame('provider_service_end', $result['kind']);
    }

    public function test_rebound_account_does_not_inherit_old_due_schedule(): void
    {
        $this->observe(['end_date' => '2026-11-18T12:01:00Z']);
        $this->subject->forceFill(['serial_number' => 'DIFFERENT-DEVICE'])->saveQuietly();
        CarbonImmutable::setTestNow('2026-11-18T12:02:00Z');
        app(ProviderServiceScheduleService::class)->markDue();
        $this->assertSame('cancelled', ProviderServiceSchedule::firstOrFail()->state);
    }

    public function test_a_read_delivered_too_late_is_not_imported(): void
    {
        $this->assertNull($this->observe(['end_date' => '2026-12-01T00:00:00Z'], '2026-11-18T11:57:59Z'));
        $this->assertSame(0, ProviderServiceSchedule::count());
    }

    public function test_fractional_read_order_is_preserved(): void
    {
        $this->observe(['end_date' => null], '2026-11-18T12:00:00.900Z');
        $this->assertNull($this->observe(['end_date' => '2026-12-01T00:00:00Z'], '2026-11-18T12:00:00.500Z'));
        $this->assertSame('cancelled', ProviderServiceSchedule::firstOrFail()->state);
    }

    public function test_stored_schedule_is_hidden_for_changed_identity(): void
    {
        $this->observe(['end_date' => '2026-12-01T00:00:00Z']);
        $this->subject->setRelation('providerServiceSchedule', ProviderServiceSchedule::firstOrFail());
        $service = app(ProviderServiceScheduleService::class);
        $this->assertSame('scheduled', $service->forAccount($this->subject)['state']);
        $this->subject->serial_number = 'ANOTHER-DEVICE';
        $this->assertNull($service->forAccount($this->subject));
    }

    public function test_database_dates_remain_utc_when_application_timezone_differs(): void
    {
        $this->observe(['end_date' => '2026-12-01T03:00:00+03:00']);
        $before = date_default_timezone_get();
        try {
            date_default_timezone_set('Asia/Damascus');
            $this->assertSame('2026-12-01T00:00:00+00:00', ProviderServiceSchedule::firstOrFail()->effective_at->toIso8601String());
        } finally {
            date_default_timezone_set($before);
        }
    }

    public function test_live_sync_imports_schedule_but_shadow_does_not(): void
    {
        $this->bindFakeSyncAccess();
        $this->actor->forceFill(['role' => User::ROLE_EMPLOYEE])->saveQuietly();
        $this->subject->forceFill(['kit_number' => self::KIT, 'ut_number' => self::UT, 'account_name' => 'CUSTOMER NAME', 'service_status' => 'فعال'])->saveQuietly();
        $payload = $this->payload(['observed_at' => '2026-11-18T12:00:00Z']);
        $payload['service_line']['subscription']['end_date'] = '2026-12-01T00:00:00Z';
        $this->sync($this->actor, ProviderSnapshot::fromValidated($payload), 'shadow');
        $this->assertSame(0, ProviderServiceSchedule::count());
        $payload['client_operation_id'] = (string) Str::uuid();
        $result = $this->sync($this->actor, ProviderSnapshot::fromValidated($payload));
        $this->assertSame('scheduled', $result->serviceEndSchedule['state'] ?? null, json_encode($result));
        $this->assertSame(1, ProviderServiceSchedule::count());
    }

    /**
     * The owner's case (2026-11-20): an employee cancels service on the 5th —
     * the extension's «إيقاف مؤقت» or Starlink's own «Cancel service» — and
     * Starlink says "Your service is scheduled to end on 12/12/2026". LEVANT
     * keeps that date, the line stays «فعال» until it, and AT it LEVANT itself
     * writes «إيقاف مؤقت» (no Starlink read needed). A later read of the line
     * stopped confirms it; nothing is written twice.
     */
    private function activeSubjectWithStopOn(string $endDate, string $readAt = '2026-12-05T09:00:00Z'): void
    {
        $this->bindFakeSyncAccess();
        $this->actor->forceFill(['role' => User::ROLE_EMPLOYEE])->saveQuietly();
        $this->subject->forceFill(['kit_number' => self::KIT, 'ut_number' => self::UT, 'account_name' => 'CUSTOMER NAME', 'service_status' => 'فعال'])->saveQuietly();
        CarbonImmutable::setTestNow($readAt);
        $payload = $this->payload(['observed_at' => $readAt]);
        $payload['service_line']['subscription']['end_date'] = $endDate;
        $payload['client_operation_id'] = (string) Str::uuid();
        $this->assertSame('scheduled', $this->sync($this->actor, ProviderSnapshot::fromValidated($payload))->serviceEndSchedule['state'] ?? null);
    }

    private function syncLine(string $readAt, array $subscription): void
    {
        CarbonImmutable::setTestNow($readAt);
        $payload = $this->payload(['observed_at' => $readAt]);
        $payload['service_line']['subscription'] = array_replace($payload['service_line']['subscription'], $subscription);
        $payload['client_operation_id'] = (string) Str::uuid();
        $this->sync($this->actor, ProviderSnapshot::fromValidated($payload));
    }

    public function test_at_the_scheduled_date_levant_pauses_an_active_line_itself(): void
    {
        $this->activeSubjectWithStopOn('2026-12-12T00:00:00Z');
        $this->assertSame('2026-12-12T00:00:00+00:00', ProviderServiceSchedule::firstOrFail()->effective_at->toIso8601String());
        $this->assertSame('فعال', $this->subject->fresh()->service_status, 'a future stop paused the service early');

        $service = app(ProviderServiceScheduleService::class);
        CarbonImmutable::setTestNow('2026-12-11T23:59:59Z');
        $this->assertSame(0, $service->markDue());
        $this->assertSame('فعال', $this->subject->fresh()->service_status);

        CarbonImmutable::setTestNow('2026-12-12T00:00:00Z');
        $this->assertSame(1, $service->markDue());
        $this->assertSame(0, $service->markDue(), 'a repeated sweep changed the row again');
        $row = ProviderServiceSchedule::firstOrFail();
        $this->assertSame('due_unverified', $row->state);
        $this->assertSame('2026-12-12T00:00:00+00:00', $row->status_applied_at->toIso8601String());
        $this->assertSame('إيقاف مؤقت', $this->subject->fresh()->service_status);
        $this->assertSame(0, StarlinkOperationEvent::count(), 'the date wrote an operation nobody performed');
        $this->assertTrue(AuditEvent::query()->where('action', 'account.service_status_transitioned')->whereNull('actor_user_id')->exists());

        // Starlink stopped it as scheduled: the next read confirms, and changes nothing more.
        $this->syncLine('2026-12-12T10:00:00Z', ['is_paused' => true, 'active' => false, 'end_date' => '2026-12-12T00:00:00Z']);
        $this->assertSame('fulfilled', ProviderServiceSchedule::firstOrFail()->state);
        $this->assertSame('إيقاف مؤقت', $this->subject->fresh()->service_status);
    }

    public function test_a_resume_before_the_date_clears_the_schedule_and_the_line_stays_active(): void
    {
        $this->activeSubjectWithStopOn('2026-12-12T00:00:00Z');
        // Resumed on the 8th (the extension observed Starlink's Resume and synced):
        // the read shows no end date.
        $this->syncLine('2026-12-08T11:00:00Z', ['end_date' => null]);
        $this->assertSame('cancelled', ProviderServiceSchedule::firstOrFail()->state);
        CarbonImmutable::setTestNow('2026-12-13T00:00:00Z');
        $this->assertSame(0, app(ProviderServiceScheduleService::class)->markDue());
        $this->assertSame('فعال', $this->subject->fresh()->service_status);
        $this->assertNull(ProviderServiceSchedule::firstOrFail()->status_applied_at);
    }

    public function test_a_resume_levant_never_saw_is_corrected_by_the_next_read(): void
    {
        $this->activeSubjectWithStopOn('2026-12-12T00:00:00Z');
        CarbonImmutable::setTestNow('2026-12-12T00:00:01Z');
        app(ProviderServiceScheduleService::class)->markDue();
        $this->assertSame('إيقاف مؤقت', $this->subject->fresh()->service_status);
        // Resumed where no extension saw it: the next read shows it running.
        $this->syncLine('2026-12-14T08:00:00Z', ['end_date' => null, 'active' => true, 'is_paused' => false]);
        $this->assertSame('فعال', $this->subject->fresh()->service_status);
    }

    public function test_a_line_levant_does_not_hold_active_is_left_as_it_is_at_the_date(): void
    {
        $this->activeSubjectWithStopOn('2026-12-12T00:00:00Z');
        $this->subject->forceFill(['service_status' => 'إيقاف مؤقت'])->saveQuietly();
        CarbonImmutable::setTestNow('2026-12-12T00:00:00Z');
        $this->assertSame(1, app(ProviderServiceScheduleService::class)->markDue());
        $this->assertNull(ProviderServiceSchedule::firstOrFail()->status_applied_at, 'a status LEVANT already held was claimed as applied by date');
        $this->assertSame(0, AuditEvent::query()->where('action', 'account.service_status_transitioned')->count());
    }

    public function test_a_new_date_after_the_status_was_applied_is_a_new_schedule(): void
    {
        $this->activeSubjectWithStopOn('2026-12-12T00:00:00Z');
        CarbonImmutable::setTestNow('2026-12-12T00:00:00Z');
        app(ProviderServiceScheduleService::class)->markDue();
        $this->assertNotNull(ProviderServiceSchedule::firstOrFail()->status_applied_at);
        $this->syncLine('2026-12-14T08:00:00Z', ['end_date' => '2027-01-12T00:00:00Z', 'active' => true, 'is_paused' => false]);
        $row = ProviderServiceSchedule::firstOrFail();
        $this->assertSame('scheduled', $row->state);
        $this->assertNull($row->status_applied_at);
    }

    public function test_a_reschedule_or_a_resume_before_the_date_follows_the_newest_read(): void
    {
        $this->observe(['end_date' => '2026-12-01T00:00:00Z']);
        // Rescheduled in Starlink: the newer read's date replaces ours.
        $this->assertSame('scheduled', $this->observe(['end_date' => '2026-12-05T00:00:00Z'], '2026-11-18T12:00:01Z')['state']);
        $this->assertSame('2026-12-05T00:00:00+00:00', ProviderServiceSchedule::firstOrFail()->effective_at->toIso8601String());
        // Resume before the date: Starlink's explicit null cancels it.
        $this->assertSame('cancelled', $this->observe(['end_date' => null], '2026-11-18T12:00:02Z')['state']);
        CarbonImmutable::setTestNow('2026-12-06T00:00:00Z');
        $this->assertSame(0, app(ProviderServiceScheduleService::class)->markDue(), 'a resumed stop became due');
        $this->assertSame('cancelled', ProviderServiceSchedule::firstOrFail()->state);
    }

    public function test_a_schedule_moved_after_it_became_due_is_scheduled_again(): void
    {
        $this->observe(['end_date' => '2026-11-18T12:01:00Z']);
        CarbonImmutable::setTestNow('2026-11-18T12:02:00Z');
        app(ProviderServiceScheduleService::class)->markDue();
        $this->assertSame('due_unverified', ProviderServiceSchedule::firstOrFail()->state);
        $this->assertSame('scheduled', $this->observe(['end_date' => '2026-11-25T00:00:00Z'], '2026-11-18T12:02:00Z')['state']);
        $this->assertSame('2026-11-25T00:00:00+00:00', ProviderServiceSchedule::firstOrFail()->effective_at->toIso8601String());
    }

    public function test_no_schedule_null_and_initial_stopped_read_do_not_claim_a_schedule(): void
    {
        $this->assertNull($this->observe(['end_date' => null]));
        $this->assertNull($this->observe(['end_date' => null], '2026-11-18T12:00:01Z', 'paused'));
        $this->assertSame('cancelled', ProviderServiceSchedule::firstOrFail()->state);
        $this->assertNull(ProviderServiceSchedule::firstOrFail()->confirmed_at);
    }

    public function test_cancelled_schedule_is_not_fulfilled_by_unrelated_later_stop(): void
    {
        $this->observe(['end_date' => '2026-12-01T00:00:00Z']);
        $this->observe(['end_date' => null], '2026-11-18T12:00:01Z');
        $this->assertNull($this->observe([], '2026-11-18T12:00:02Z', 'paused'));
        $this->assertSame('cancelled', $this->observe(['end_date' => null], '2026-11-18T12:00:03Z', 'inactive')['state']);
        $this->assertSame('cancelled', ProviderServiceSchedule::firstOrFail()->state);
        $this->assertNull(ProviderServiceSchedule::firstOrFail()->confirmed_at);
        // A fresh explicit schedule may still be confirmed stopped.
        $this->assertSame('fulfilled', $this->observe(['end_date' => '2026-12-02T00:00:00Z'], '2026-11-18T12:00:04Z', 'paused')['state']);
    }

    public function test_clearing_completed_schedule_preserves_history_without_claiming_cancellation(): void
    {
        $this->observe(['end_date' => '2026-12-01T00:00:00Z']);
        $this->observe([], '2026-11-18T12:00:01Z', 'paused');
        $confirmed = ProviderServiceSchedule::firstOrFail()->confirmed_at->toIso8601String();
        $this->assertNull($this->observe(['end_date' => null], '2026-11-18T12:00:03Z'));
        $row = ProviderServiceSchedule::firstOrFail();
        $this->assertSame('fulfilled', $row->state);
        $this->assertSame($confirmed, $row->confirmed_at->toIso8601String());
        $this->assertSame('2026-11-18T12:00:03+00:00', $row->observed_at->toIso8601String());
        $this->assertNull($this->observe(['end_date' => '2026-12-02T00:00:00Z'], '2026-11-18T12:00:02Z'));
        $this->assertSame('scheduled', $this->observe(['end_date' => '2026-12-02T00:00:00Z'], '2026-11-18T12:00:04Z')['state']);
        $this->assertNull(ProviderServiceSchedule::firstOrFail()->confirmed_at);
    }

    /*
     * Fulfilment is confirmed once. Every later fresh read of the same stopped
     * line (with or without its end date) advanced `confirmed_at` to that read,
     * so the instant the stop was first confirmed was lost — while clearing
     * the date, above, keeps it as historical proof. The watermark still
     * advances; a new schedule (another date) is a new confirmation.
     */
    public function test_repeated_stopped_reads_keep_the_first_confirmation_instant(): void
    {
        $this->observe(['end_date' => '2026-11-18T12:00:30Z']);
        $this->assertSame('fulfilled', $this->observe([], '2026-11-18T12:00:01Z', 'paused')['state']);
        $first = ProviderServiceSchedule::firstOrFail()->confirmed_at->toIso8601String();
        $this->assertSame('2026-11-18T12:00:01+00:00', $first);

        $this->observe([], '2026-11-18T12:00:05Z', 'paused');
        $this->observe(['end_date' => '2026-11-18T12:00:30Z'], '2026-11-18T12:00:09Z', 'inactive');
        $row = ProviderServiceSchedule::firstOrFail();
        $this->assertSame('fulfilled', $row->state);
        $this->assertSame($first, $row->confirmed_at->toIso8601String());
        $this->assertSame('2026-11-18T12:00:09+00:00', $row->observed_at->toIso8601String());

        // The control: a different end date is a different schedule, confirmed afresh.
        $this->assertSame('fulfilled', $this->observe(['end_date' => '2026-11-18T12:00:20Z'], '2026-11-18T12:00:12Z', 'paused')['state']);
        $this->assertSame('2026-11-18T12:00:12+00:00', ProviderServiceSchedule::firstOrFail()->confirmed_at->toIso8601String());
    }

    public function test_command_repeated_execution_changes_due_row_and_audit_only_once(): void
    {
        $this->observe(['end_date' => '2026-11-18T12:01:00Z']);
        CarbonImmutable::setTestNow('2026-11-18T12:02:00Z');
        $this->artisan('accounts:mark-provider-schedules-due')->assertSuccessful();
        $this->artisan('accounts:mark-provider-schedules-due')->assertSuccessful();
        $this->assertSame('due_unverified', ProviderServiceSchedule::firstOrFail()->state);
        $this->assertSame(1, AuditEvent::where('action', 'provider_service_schedule_due')->count());
        $this->assertSame(0, StarlinkOperationEvent::count());
    }

    public function test_cooperative_time_budget_stops_before_starting_another_row(): void
    {
        $this->observe(['end_date' => '2026-11-18T12:01:00Z']);
        CarbonImmutable::setTestNow('2026-11-18T12:02:00Z');
        $delayed = false;
        DB::listen(function ($query) use (&$delayed): void {
            if (! $delayed && str_contains($query->sql, 'provider_service_schedules')) {
                $delayed = true;
                usleep(1_100_000);
            }
        });
        $this->assertSame(0, app(ProviderServiceScheduleService::class)->markDue(1000, false, 1));
        $this->assertTrue($delayed);
        $this->assertSame('scheduled', ProviderServiceSchedule::firstOrFail()->state);
    }

    public function test_partial_batch_reports_backlog_and_zero_budget_preserves_pending_rows(): void
    {
        $this->observe(['end_date' => '2026-11-18T12:01:00Z']);
        $this->subject = $this->account('1301', ['acc_number' => 'ACC-SYNTHETIC-SECOND', 'serial_number' => 'SECOND-SYNTHETIC']);
        $this->observe(['end_date' => '2026-11-18T12:01:00Z']);
        CarbonImmutable::setTestNow('2026-11-18T12:02:00Z');
        $service = app(ProviderServiceScheduleService::class);
        $this->assertSame(0, $service->markDue(1000, false, 0));
        $this->assertSame(2, $service->remainingDueCount());
        $this->artisan('accounts:mark-provider-schedules-due', ['--limit' => 1])->assertSuccessful();
        $last = Cache::get(MarkProviderServiceSchedulesDueCommand::SUCCESS_KEY);
        $this->assertSame(1, $last['count']);
        $this->assertSame(1, $last['remaining_due_count']);
        $this->assertSame('bounded_batch_not_all_due_rows', $last['scope']);
        $this->assertSame(1, $service->remainingDueCount());
        $this->artisan('accounts:mark-provider-schedules-due')->assertSuccessful();
        $this->assertSame(0, $service->remainingDueCount());
    }

    public function test_candidate_cancelled_before_row_lock_is_rechecked_and_skipped(): void
    {
        $this->observe(['end_date' => '2026-11-18T12:01:00Z']);
        CarbonImmutable::setTestNow('2026-11-18T12:02:00Z');
        $cancelled = false;
        DB::listen(function ($query) use (&$cancelled): void {
            if (! $cancelled && str_contains($query->sql, 'select "starlink_account_id"') && str_contains($query->sql, 'provider_service_schedules')) {
                $cancelled = true;
                DB::table('provider_service_schedules')->update(['state' => 'cancelled']);
            }
        });
        $this->assertSame(0, app(ProviderServiceScheduleService::class)->markDue());
        $this->assertTrue($cancelled);
        $this->assertSame('cancelled', ProviderServiceSchedule::firstOrFail()->state);
    }
}
