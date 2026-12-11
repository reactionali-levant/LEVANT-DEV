<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\StarlinkOperationEvent as Event;
use App\Modules\Accounts\Services\OperationEvents\ClientOperationTime;
use App\Modules\Accounts\Services\OperationEvents\ExternalChangeObserver;
use App\Modules\Accounts\Services\OperationEvents\StarlinkOperationEventRecorder;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use LogicException;
use Tests\Feature\Concerns\SyncsProviderSnapshots;
use Tests\TestCase;

/**
 * A change a live sync writes that no recorded operation explains becomes an
 * OBSERVATION: no performer, the syncing person as observer.
 *
 * Every "nothing recorded" case sits beside the case that DOES record, on the
 * same fixture, so a blanket refusal could not pass for the rule working.
 */
final class ExternalChangeObservationTest extends TestCase
{
    use RefreshDatabase;
    use SyncsProviderSnapshots;

    private User $actor;

    private StarlinkAccount $target;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2026-09-27 12:00:00');
        $this->bindFakeSyncAccess();

        $this->actor = User::factory()->create();
        $this->actor->forceFill(['role' => User::ROLE_EMPLOYEE])->saveQuietly();

        // Already carries the device the default snapshot reports, so the
        // only changes a sync makes are the ones each test arranges.
        $this->target = $this->account('1300', [
            'serial_number' => self::SERIAL,
            'kit_number' => self::KIT,
            'ut_number' => self::UT,
            'acc_number' => self::ACC,
            'account_name' => 'CUSTOMER NAME',
            'service_status' => 'فعال',
            'financial_value_amount' => '130.00',
        ]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    // ---- recorded ----------------------------------------------------------------

    public function test_an_unexplained_stop_is_observed_by_the_syncing_person_and_performed_by_nobody(): void
    {
        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(active: false)]));

        $event = Event::query()->sole();
        $this->assertSame(Event::OP_EXTERNAL_SERVICE_STATE, $event->operation);
        $this->assertSame(Event::SOURCE_PROVIDER_SYNC, $event->source);
        $this->assertSame(Event::RESULT_OBSERVED, $event->result);
        $this->assertNull($event->performed_by_user_id);
        $this->assertSame((int) $this->actor->id, (int) $event->observed_by_user_id);
        $this->assertSame('فعال', $event->previous_value);
        $this->assertSame('إيقاف مؤقت', $event->new_value);
        $this->assertSame((int) $this->target->id, (int) $event->starlink_account_id);
        $this->assertSame('1300', $event->account_number);
        $this->assertSame(self::SERIAL, $event->serial_number);
        $this->assertSame('SL-623000-80', $event->service_line_id);
        $this->assertSame(self::ACC, $event->acc_number);
        $this->assertArrayHasKey('sync_operation_id', (array) $event->details);
        $this->assertSame('إيقاف مؤقت', $this->target->fresh()->service_status);
    }

    public function test_an_unexplained_resume_is_observed_too(): void
    {
        $this->target->forceFill(['service_status' => 'إيقاف مؤقت'])->saveQuietly();

        $this->sync($this->actor, $this->snapshot());

        $event = Event::query()->sole();
        $this->assertSame(['إيقاف مؤقت', 'فعال'], [$event->previous_value, $event->new_value]);
    }

    public function test_an_unexplained_plan_change_is_observed_with_the_product(): void
    {
        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(product: self::ROAM_100, description: 'Roam - 100 GB')]));

        $event = Event::query()->sole();
        $this->assertSame(Event::OP_EXTERNAL_PLAN_CHANGE, $event->operation);
        $this->assertSame(['130.00', '65.00'], [$event->previous_value, $event->new_value]);
        $this->assertSame(self::ROAM_100, $event->product_id);
        $this->assertNull($event->performed_by_user_id);
        $this->assertSame((int) $this->actor->id, (int) $event->observed_by_user_id);
        $this->assertSame('65.00', (string) $this->target->fresh()->financial_value_amount);
    }

    public function test_a_stop_and_a_plan_change_in_one_sync_are_two_observations(): void
    {
        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(active: false, product: self::ROAM_100, description: 'Roam - 100 GB')]));

        $this->assertEqualsCanonicalizing(
            [Event::OP_EXTERNAL_SERVICE_STATE, Event::OP_EXTERNAL_PLAN_CHANGE],
            Event::query()->pluck('operation')->all(),
        );
    }

    // ---- explained by a correlated operation ----------------------------------------

    public function test_a_correlated_reactivation_is_not_recorded_again(): void
    {
        $this->target->forceFill(['service_status' => 'إيقاف مؤقت'])->saveQuietly();
        $correlation = $this->performed(Event::OP_SERVICE_REACTIVATE, $this->actor);

        $this->sync($this->actor, $this->snapshot(['correlation_id' => $correlation]));

        $this->assertSame(0, $this->observations()->count());
        $this->assertSame('فعال', $this->target->fresh()->service_status);
    }

    public function test_a_correlation_explains_only_its_own_kind_of_change(): void
    {
        $this->target->forceFill(['service_status' => 'إيقاف مؤقت'])->saveQuietly();
        $correlation = $this->performed(Event::OP_SERVICE_REACTIVATE, $this->actor);

        // The reactivation explains the resume, not a plan LEVANT had wrong.
        $this->sync($this->actor, $this->snapshot([
            'correlation_id' => $correlation,
            'service_line' => $this->line(product: self::ROAM_100, description: 'Roam - 100 GB'),
        ]));

        $this->assertSame([Event::OP_EXTERNAL_PLAN_CHANGE], $this->observations()->pluck('operation')->all());
    }

    /**
     * «تغيير الباقة» from the Extension (0.10.4) reports exactly this: an
     * immediate `service_plan_change`, verified, then its own sync under the
     * same correlation. The 130 → 65 that sync writes is the employee's
     * operation, never an external change nobody made — and the same sync
     * without the correlation would have recorded one (the control).
     */
    public function test_the_extensions_plan_change_explains_the_value_its_sync_writes(): void
    {
        $details = ['schedule' => false, 'is_immediate' => true, 'verification' => 'verified', 'http_status' => 200];
        $correlation = $this->performed(Event::OP_SERVICE_PLAN_CHANGE, $this->actor, details: $details, productId: self::ROAM_100);

        $this->sync($this->actor, $this->snapshot([
            'correlation_id' => $correlation,
            'service_line' => $this->line(product: self::ROAM_100, description: 'Roam - 100 GB'),
        ]));

        $this->assertSame('65.00', (string) $this->target->fresh()->financial_value_amount);
        $this->assertSame(0, $this->observations()->count(), 'the employee\'s plan change was logged as nobody\'s');

        // Control: the same change, synced without the operation's correlation, is observed.
        $this->target->fresh()->forceFill(['financial_value_amount' => '130.00'])->saveQuietly();
        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(product: self::ROAM_100, description: 'Roam - 100 GB')]));
        $this->assertSame([Event::OP_EXTERNAL_PLAN_CHANGE], $this->observations()->pluck('operation')->all());
    }

    public function test_a_correlated_plan_change_does_not_explain_a_stop(): void
    {
        $correlation = $this->performed(Event::OP_SERVICE_PLAN_CHANGE, $this->actor);

        $this->sync($this->actor, $this->snapshot([
            'correlation_id' => $correlation,
            'service_line' => $this->line(active: false),
        ]));

        $this->assertSame([Event::OP_EXTERNAL_SERVICE_STATE], $this->observations()->pluck('operation')->all());
    }

    public function test_somebody_elses_operation_does_not_explain_this_persons_sync(): void
    {
        $this->target->forceFill(['service_status' => 'إيقاف مؤقت'])->saveQuietly();
        $colleague = User::factory()->create();
        // An unclassified update explains only through its correlation, never
        // as a standing operation: only the correlation is under test.
        $correlation = $this->performed(Event::OP_SUBSCRIPTION_UPDATE, $colleague);

        $this->sync($this->actor, $this->snapshot(['correlation_id' => $correlation]));

        $this->assertSame(1, $this->observations()->count());
    }

    public function test_the_same_persons_correlation_explains_its_own_unclassified_update(): void
    {
        // The control for the case above and the two below.
        $this->target->forceFill(['service_status' => 'إيقاف مؤقت'])->saveQuietly();
        $correlation = $this->performed(Event::OP_SUBSCRIPTION_UPDATE, $this->actor);

        $this->sync($this->actor, $this->snapshot(['correlation_id' => $correlation]));

        $this->assertSame(0, $this->observations()->count());
    }

    public function test_an_operation_recorded_against_no_account_explains_nothing(): void
    {
        // The finding this closes: one identifier-less report must not silence
        // a day of observations on every account its author syncs.
        $this->target->forceFill(['service_status' => 'إيقاف مؤقت'])->saveQuietly();
        $correlation = $this->performed(Event::OP_SUBSCRIPTION_UPDATE, $this->actor, unresolved: true);

        $this->sync($this->actor, $this->snapshot(['correlation_id' => $correlation]));

        $this->assertSame(1, $this->observations()->count());
    }

    public function test_an_operation_on_another_account_explains_nothing(): void
    {
        $this->target->forceFill(['service_status' => 'إيقاف مؤقت'])->saveQuietly();
        $correlation = (string) Str::uuid();
        app(StarlinkOperationEventRecorder::class)->record(
            (string) Str::uuid(), Event::OP_SUBSCRIPTION_UPDATE, Event::SOURCE_EXTENSION, Event::RESULT_SUCCESS,
            account: $this->account('1301'), performedBy: $this->actor, correlationId: $correlation,
            clientTime: $this->clientTime(),
        );

        $this->sync($this->actor, $this->snapshot(['correlation_id' => $correlation]));

        $this->assertSame(1, $this->observations()->count());
    }

    public function test_a_failed_operation_explains_nothing(): void
    {
        $this->target->forceFill(['service_status' => 'إيقاف مؤقت'])->saveQuietly();
        $correlation = $this->performed(Event::OP_SERVICE_REACTIVATE, $this->actor, result: Event::RESULT_FAILURE);

        $this->sync($this->actor, $this->snapshot(['correlation_id' => $correlation]));

        $this->assertSame(1, $this->observations()->count());
    }

    public function test_an_accepted_but_unverified_operation_explains_the_resume(): void
    {
        $this->target->forceFill(['service_status' => 'إيقاف مؤقت'])->saveQuietly();
        $correlation = $this->performed(Event::OP_SUBSCRIPTION_UPDATE, $this->actor, result: Event::RESULT_VERIFICATION_UNKNOWN);

        $this->sync($this->actor, $this->snapshot(['correlation_id' => $correlation]));

        $this->assertSame(0, $this->observations()->count());
    }

    public function test_a_correlation_older_than_a_day_explains_nothing_by_itself(): void
    {
        $this->target->forceFill(['service_status' => 'إيقاف مؤقت'])->saveQuietly();
        CarbonImmutable::setTestNow('2026-09-25 11:00:00');
        $correlation = $this->performed(Event::OP_SUBSCRIPTION_UPDATE, $this->actor);
        CarbonImmutable::setTestNow('2026-09-27 12:00:00');

        $this->sync($this->actor, $this->snapshot(['correlation_id' => $correlation]));

        $this->assertSame(1, $this->observations()->count());
    }

    // ---- explained by a scheduled effect landing -------------------------------------

    /*
     * Finding B replaced "any pause or reactivation in the last 45 days
     * explains a change in its direction" with "only a SCHEDULED effect, near
     * its own date, while nothing later superseded it". The tests below that
     * used to pass a bare pause now pass what the real one carries:
     * `is_immediate` false and the stop date Starlink answered with.
     */

    public function test_a_scheduled_pause_explains_the_stop_its_date_brings(): void
    {
        CarbonImmutable::setTestNow('2026-09-07 12:00:00');
        $this->scheduledPause(User::factory()->create(), '2026-09-26T00:00:00Z');
        CarbonImmutable::setTestNow('2026-09-27 12:00:00');

        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(active: false)]));

        $this->assertSame(0, $this->observations()->count());
    }

    /**
     * The explained stop is not an outside change — and still the fact that
     * Starlink HAD the line stopped is kept: a reading, with no performer, the
     * syncing person as who read it, and Starlink's value alone (#47). The
     * pause only said the line was scheduled to stop.
     */
    public function test_an_explained_stop_still_leaves_a_reading_that_starlink_had_it_stopped(): void
    {
        CarbonImmutable::setTestNow('2026-09-07 12:00:00');
        $this->scheduledPause(User::factory()->create(), '2026-09-26T00:00:00Z');
        CarbonImmutable::setTestNow('2026-09-27 12:00:00');

        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(active: false)]));
        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(active: false)]));

        $reading = Event::query()->where('operation', Event::OP_SERVICE_STOP_OBSERVED)->sole();
        $this->assertSame(Event::SOURCE_PROVIDER_SYNC, $reading->source);
        $this->assertSame(Event::RESULT_OBSERVED, $reading->result);
        $this->assertNull($reading->performed_by_user_id);
        $this->assertSame($this->actor->id, $reading->observed_by_user_id);
        $this->assertSame([null, 'إيقاف مؤقت'], [$reading->previous_value, $reading->new_value]);
        $this->assertSame(Event::TIME_SERVER, $reading->occurred_at_source);
        $this->assertSame(0, $this->observations()->count(), 'a reading is never an outside change');
    }

    /** A line LEVANT already held stopped changes nothing, and the reading is kept all the same. */
    public function test_a_stop_levant_already_held_is_read_once_until_the_line_runs_again(): void
    {
        $this->target->forceFill(['service_status' => 'إيقاف مؤقت'])->saveQuietly();

        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(active: false)]));
        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(active: false)]));
        $this->assertSame(1, Event::query()->where('operation', Event::OP_SERVICE_STOP_OBSERVED)->count(), 'one reading per stop');

        // Back (an outside return, observed), then stopped again — and LEVANT
        // already held that stop too (the workbook), so again no change.
        $this->sync($this->actor, $this->snapshot());
        $this->target->fresh()->forceFill(['service_status' => 'إيقاف مؤقت'])->saveQuietly();
        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(active: false)]));

        $this->assertSame(2, Event::query()->where('operation', Event::OP_SERVICE_STOP_OBSERVED)->count(), 'stopped again after it came back');
    }

    /** An unexplained stop is already an observation of it; no second row says the same. */
    public function test_an_unexplained_stop_is_not_read_twice(): void
    {
        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(active: false)]));

        $this->assertSame(1, $this->observations()->count());
        $this->assertSame(0, Event::query()->where('operation', Event::OP_SERVICE_STOP_OBSERVED)->count());
    }

    /** Shadow writes nothing and reads nothing into the record. */
    public function test_shadow_keeps_no_reading(): void
    {
        $this->target->forceFill(['service_status' => 'إيقاف مؤقت'])->saveQuietly();

        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(active: false)]), ProviderSyncMode::SHADOW);

        $this->assertSame(0, Event::query()->where('operation', Event::OP_SERVICE_STOP_OBSERVED)->count());
    }

    public function test_a_scheduled_pause_long_past_its_date_explains_nothing(): void
    {
        CarbonImmutable::setTestNow('2026-07-01 12:00:00');
        $this->scheduledPause(User::factory()->create(), '2026-07-26T00:00:00Z');
        CarbonImmutable::setTestNow('2026-09-27 12:00:00');

        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(active: false)]));

        $this->assertSame(1, $this->observations()->count());
    }

    public function test_a_stop_found_well_before_the_scheduled_date_is_not_that_pause(): void
    {
        CarbonImmutable::setTestNow('2026-09-07 12:00:00');
        $this->scheduledPause($this->actor, '2026-10-26T00:00:00Z');
        CarbonImmutable::setTestNow('2026-09-27 12:00:00');

        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(active: false)]));

        $this->assertSame(1, $this->observations()->count());
    }

    public function test_an_immediate_pause_with_a_date_is_still_not_a_scheduled_one(): void
    {
        CarbonImmutable::setTestNow('2026-09-07 12:00:00');
        $this->performed(Event::OP_SERVICE_PAUSE, $this->actor, details: ['is_immediate' => true, 'effective_at' => '2026-09-26T00:00:00Z']);
        CarbonImmutable::setTestNow('2026-09-27 12:00:00');

        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(active: false)]));

        $this->assertSame(1, $this->observations()->count());
    }

    public function test_only_a_pause_schedules_a_stop(): void
    {
        // A reactivation carrying a date is not a stop waiting to happen.
        CarbonImmutable::setTestNow('2026-09-07 12:00:00');
        $this->performed(Event::OP_SERVICE_REACTIVATE, $this->actor, details: ['is_immediate' => false, 'effective_at' => '2026-09-26T00:00:00Z']);
        CarbonImmutable::setTestNow('2026-09-27 12:00:00');

        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(active: false)]));

        $this->assertSame(1, $this->observations()->count());
    }

    public function test_a_pause_without_its_stop_date_explains_nothing_later(): void
    {
        CarbonImmutable::setTestNow('2026-09-07 12:00:00');
        $this->performed(Event::OP_SERVICE_PAUSE, $this->actor, details: ['is_immediate' => false]);
        CarbonImmutable::setTestNow('2026-09-27 12:00:00');

        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(active: false)]));

        $this->assertSame(1, $this->observations()->count());
    }

    public function test_a_cancelled_scheduled_pause_cannot_hide_a_later_unrelated_stop(): void
    {
        // Day 1 the stop is scheduled for day 30; day 5 the employee presses
        // Starlink's own Resume; day 30 a stop is found. It is not that pause.
        CarbonImmutable::setTestNow('2026-09-01 12:00:00');
        $this->scheduledPause($this->actor, '2026-09-30T00:00:00Z');
        CarbonImmutable::setTestNow('2026-09-05 12:00:00');
        $this->performed(Event::OP_SERVICE_PAUSE_CANCELLED, $this->actor, source: Event::SOURCE_STARLINK_UI);
        CarbonImmutable::setTestNow('2026-09-30 12:00:00');

        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(active: false)]));

        $this->assertSame(1, $this->observations()->count());
        // The pause row itself is untouched: cancellation is read from order.
        $this->assertSame(1, Event::query()->where('operation', Event::OP_SERVICE_PAUSE)->count());
    }

    public function test_a_failed_cancellation_leaves_the_scheduled_pause_standing(): void
    {
        CarbonImmutable::setTestNow('2026-09-01 12:00:00');
        $this->scheduledPause($this->actor, '2026-09-30T00:00:00Z');
        CarbonImmutable::setTestNow('2026-09-05 12:00:00');
        $this->performed(Event::OP_SERVICE_PAUSE_CANCELLED, $this->actor, Event::RESULT_FAILURE, source: Event::SOURCE_STARLINK_UI);
        CarbonImmutable::setTestNow('2026-09-30 12:00:00');

        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(active: false)]));

        $this->assertSame(0, $this->observations()->count());
    }

    public function test_a_pause_does_not_explain_a_resume(): void
    {
        $this->target->forceFill(['service_status' => 'إيقاف مؤقت'])->saveQuietly();
        CarbonImmutable::setTestNow('2026-09-17 12:00:00');
        $this->scheduledPause($this->actor, '2026-09-26T00:00:00Z');
        CarbonImmutable::setTestNow('2026-09-27 12:00:00');

        $this->sync($this->actor, $this->snapshot());

        $this->assertSame(1, $this->observations()->count());
    }

    /**
     * ACC-01, as the operations log sees it. LEVANT holds the line stopped
     * while Starlink's pause still waits for its date, and a sync reads it
     * active. Nobody resumed it, but Starlink and LEVANT disagreed, and that
     * stays on the page: the observer never hides a return to keep money from
     * being owed. Whether it owes anything is `ReactivationStopEvidence`'s
     * (ReactivationPaymentFollowUpTest): it does not.
     */
    public function test_a_line_read_active_while_its_scheduled_pause_waits_is_still_recorded(): void
    {
        $this->target->forceFill(['service_status' => 'إيقاف مؤقت'])->saveQuietly();
        CarbonImmutable::setTestNow('2026-09-17 12:00:00');
        $this->scheduledPause($this->actor, '2026-10-26T00:00:00Z');
        CarbonImmutable::setTestNow('2026-09-27 12:00:00');

        $this->sync($this->actor, $this->snapshot());

        $observation = $this->observations()->sole();
        $this->assertSame(['إيقاف مؤقت', 'فعال'], [$observation->previous_value, $observation->new_value]);
        $this->assertNull($observation->performed_by_user_id);
    }

    /** The same after the pause was cancelled before its date: recorded, never hidden. */
    public function test_a_line_read_active_after_its_scheduled_pause_was_cancelled_is_still_recorded(): void
    {
        $this->target->forceFill(['service_status' => 'إيقاف مؤقت'])->saveQuietly();
        CarbonImmutable::setTestNow('2026-09-01 12:00:00');
        $this->scheduledPause($this->actor, '2026-09-30T00:00:00Z');
        CarbonImmutable::setTestNow('2026-09-05 12:00:00');
        $this->performed(Event::OP_SERVICE_PAUSE_CANCELLED, $this->actor, source: Event::SOURCE_STARLINK_UI);
        CarbonImmutable::setTestNow('2026-09-27 12:00:00');

        $this->sync($this->actor, $this->snapshot());

        $this->assertSame(1, $this->observations()->count());
    }

    public function test_a_later_reactivation_supersedes_a_scheduled_pause(): void
    {
        CarbonImmutable::setTestNow('2026-09-07 12:00:00');
        $this->scheduledPause($this->actor, '2026-09-26T00:00:00Z');
        CarbonImmutable::setTestNow('2026-09-17 12:00:00');
        $this->performed(Event::OP_SERVICE_REACTIVATE, $this->actor);
        CarbonImmutable::setTestNow('2026-09-27 12:00:00');

        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(active: false)]));

        $this->assertSame(1, $this->observations()->count());
    }

    public function test_an_old_immediate_pause_does_not_hide_a_later_stop(): void
    {
        // Finding B, as reproduced: an immediate pause on the 1st, an external
        // resume on the 10th (recorded), an unrelated stop on the 20th.
        $this->target->forceFill(['service_status' => 'إيقاف مؤقت'])->saveQuietly();
        CarbonImmutable::setTestNow('2026-09-01 10:00:00');
        $this->performed(Event::OP_SERVICE_PAUSE, $this->actor, source: Event::SOURCE_STARLINK_UI, details: ['is_immediate' => true]);
        CarbonImmutable::setTestNow('2026-09-10 10:00:00');
        $this->sync($this->actor, $this->snapshot());
        CarbonImmutable::setTestNow('2026-09-20 10:00:00');
        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(active: false)]));

        $this->assertSame(2, $this->observations()->count());
    }

    public function test_an_old_reactivation_does_not_hide_a_later_resume(): void
    {
        CarbonImmutable::setTestNow('2026-09-01 10:00:00');
        $this->performed(Event::OP_SERVICE_REACTIVATE, $this->actor);
        CarbonImmutable::setTestNow('2026-09-10 10:00:00');
        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(active: false)]));
        CarbonImmutable::setTestNow('2026-09-20 10:00:00');
        $this->sync($this->actor, $this->snapshot());

        $this->assertSame(2, $this->observations()->count());
    }

    public function test_a_correlated_pause_does_not_explain_a_resume(): void
    {
        $this->target->forceFill(['service_status' => 'إيقاف مؤقت'])->saveQuietly();
        $correlation = $this->performed(Event::OP_SERVICE_PAUSE, $this->actor);

        $this->sync($this->actor, $this->snapshot(['correlation_id' => $correlation]));

        $this->assertSame(1, $this->observations()->count());
    }

    // ---- plan changes -----------------------------------------------------------

    public function test_a_standby_reactivation_explains_its_resume_and_its_plan(): void
    {
        // LEVANT held 100GB and stopped; the employee came back through
        // Standby onto Unlimited. Both changes are the operation's own.
        $this->target->forceFill(['service_status' => 'إيقاف مؤقت', 'financial_value_amount' => '65.00'])->saveQuietly();
        $correlation = $this->performed(Event::OP_SERVICE_REACTIVATE, $this->actor, details: ['reactivation_path' => Event::PATH_STANDBY]);

        $this->sync($this->actor, $this->snapshot(['correlation_id' => $correlation]));

        $this->assertSame(0, $this->observations()->count());
        $this->assertSame('130.00', (string) $this->target->fresh()->financial_value_amount);
        $this->assertSame('فعال', $this->target->fresh()->service_status);
    }

    public function test_an_ended_line_reactivation_still_does_not_explain_a_plan_change(): void
    {
        $this->target->forceFill(['service_status' => 'إيقاف مؤقت', 'financial_value_amount' => '65.00'])->saveQuietly();
        $correlation = $this->performed(Event::OP_SERVICE_REACTIVATE, $this->actor, details: ['reactivation_path' => Event::PATH_ENDED_LINE]);

        $this->sync($this->actor, $this->snapshot(['correlation_id' => $correlation]));

        $this->assertSame([Event::OP_EXTERNAL_PLAN_CHANGE], $this->observations()->pluck('operation')->all());
    }

    public function test_a_scheduled_plan_change_explains_its_own_product_landing(): void
    {
        CarbonImmutable::setTestNow('2026-09-07 12:00:00');
        $this->performed(Event::OP_SERVICE_PLAN_CHANGE, $this->actor, source: Event::SOURCE_STARLINK_UI,
            details: ['schedule' => true, 'effective_at' => '2026-09-26T00:00:00Z'], productId: self::ROAM_100);
        CarbonImmutable::setTestNow('2026-09-27 12:00:00');

        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(product: self::ROAM_100, description: 'Roam - 100 GB')]));

        $this->assertSame(0, $this->observations()->count());
    }

    public function test_an_immediate_plan_change_never_explains_a_later_one(): void
    {
        CarbonImmutable::setTestNow('2026-09-07 12:00:00');
        $this->performed(Event::OP_SERVICE_PLAN_CHANGE, $this->actor, source: Event::SOURCE_STARLINK_UI,
            details: ['schedule' => false, 'effective_at' => '2026-09-07T12:00:00Z'], productId: self::ROAM_100);
        CarbonImmutable::setTestNow('2026-09-27 12:00:00');

        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(product: self::ROAM_100, description: 'Roam - 100 GB')]));

        $this->assertSame(1, $this->observations()->count());
    }

    public function test_a_scheduled_plan_change_to_another_product_explains_nothing(): void
    {
        CarbonImmutable::setTestNow('2026-09-07 12:00:00');
        $this->performed(Event::OP_SERVICE_PLAN_CHANGE, $this->actor, source: Event::SOURCE_STARLINK_UI,
            details: ['schedule' => true, 'effective_at' => '2026-09-26T00:00:00Z'], productId: 'cy-consumer-subscription-0526');
        CarbonImmutable::setTestNow('2026-09-27 12:00:00');

        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(product: self::ROAM_100, description: 'Roam - 100 GB')]));

        $this->assertSame(1, $this->observations()->count());
    }

    // ---- never recorded ----------------------------------------------------------

    public function test_shadow_changes_nothing_and_observes_nothing(): void
    {
        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(active: false)]), ProviderSyncMode::SHADOW);

        $this->assertSame(0, Event::query()->count());
        $this->assertSame('فعال', $this->target->fresh()->service_status);
    }

    public function test_a_first_status_is_not_a_change_anybody_made(): void
    {
        $this->target->forceFill(['service_status' => null])->saveQuietly();

        $this->sync($this->actor, $this->snapshot());

        $this->assertSame(0, Event::query()->count());
        $this->assertSame('فعال', $this->target->fresh()->service_status);
    }

    public function test_leaving_a_levent_decision_is_not_an_external_change(): void
    {
        $this->target->forceFill(['service_status' => 'محجوز للنقل'])->saveQuietly();

        $this->sync($this->actor, $this->snapshot());

        $this->assertSame(0, Event::query()->count());
        $this->assertSame('فعال', $this->target->fresh()->service_status);
    }

    public function test_an_unchanged_line_records_nothing(): void
    {
        $this->sync($this->actor, $this->snapshot());

        $this->assertSame(0, Event::query()->count());
    }

    public function test_a_replayed_sync_does_not_observe_twice(): void
    {
        $snapshot = $this->snapshot(['service_line' => $this->line(active: false)]);

        $this->sync($this->actor, $snapshot);
        $this->sync($this->actor, $snapshot);

        $this->assertSame(1, Event::query()->count());
    }

    public function test_the_correlation_is_not_evidence(): void
    {
        $payload = $this->payload(['service_line' => $this->line(active: false)]);

        $this->sync($this->actor, $this->snapshot($payload));
        // The same operation, a different correlation: a replay, not a reuse.
        $this->sync($this->actor, $this->snapshot(['correlation_id' => (string) Str::uuid()] + $payload));

        $this->assertSame(1, Event::query()->count());
    }

    // ---- operation time, not arrival --------------------------------------------------
    //
    // The Extension's outbox can deliver an event hours late, and two browsers
    // deliver independently. Order is what happened, and an order LEVANT
    // cannot prove hides nothing.

    public function test_a_delayed_pause_stays_before_the_cancellation_another_browser_recorded_first(): void
    {
        // 20:00 browser A schedules the stop; LEVANT is away, so it waits.
        // 20:10 browser B cancels it and is recorded at once.
        // 22:00 A's pause finally arrives. By ARRIVAL it would be last.
        $a = User::factory()->create();
        $b = User::factory()->create();
        CarbonImmutable::setTestNow('2026-09-27 20:10:00');
        $this->performed(Event::OP_SERVICE_PAUSE_CANCELLED, $b, source: Event::SOURCE_STARLINK_UI);
        CarbonImmutable::setTestNow('2026-09-27 22:00:00');
        $this->scheduledPause($a, '2026-10-26T00:00:00Z', at: CarbonImmutable::parse('2026-09-27 20:00:00'));

        $pause = Event::query()->where('operation', Event::OP_SERVICE_PAUSE)->sole();
        $this->assertSame('2026-09-27 20:00:00', $pause->occurred_at->format('Y-m-d H:i:s'), 'filed at the hour it was done');
        $this->assertSame('2026-09-27 22:00:00', $pause->created_at->format('Y-m-d H:i:s'), 'and the late arrival stays visible');
        $this->assertSame(Event::TIME_CLIENT, $pause->occurred_at_source);

        CarbonImmutable::setTestNow('2026-10-26 12:00:00');
        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(active: false)]));

        $this->assertSame(1, $this->observations()->count(), 'the cancelled pause explained a stop');
    }

    public function test_the_genuinely_later_pause_wins_whatever_order_they_arrive_in(): void
    {
        // 20:00 a cancellation, delivered late; 20:10 a NEW scheduled pause,
        // delivered at once. The pause is the later operation.
        CarbonImmutable::setTestNow('2026-09-27 20:10:00');
        $this->scheduledPause($this->actor, '2026-10-26T00:00:00Z');
        CarbonImmutable::setTestNow('2026-09-27 22:00:00');
        $this->performed(Event::OP_SERVICE_PAUSE_CANCELLED, User::factory()->create(), source: Event::SOURCE_STARLINK_UI,
            at: CarbonImmutable::parse('2026-09-27 20:00:00'));

        CarbonImmutable::setTestNow('2026-10-26 12:00:00');
        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(active: false)]));

        $this->assertSame(0, $this->observations()->count(), 'the later pause lost to an earlier cancellation');
    }

    public function test_operations_too_close_to_order_hide_nothing(): void
    {
        // A cancellation one minute before the pause, by another clock: either
        // could really have been first. Recorded, not guessed.
        CarbonImmutable::setTestNow('2026-09-27 20:00:00');
        $this->performed(Event::OP_SERVICE_PAUSE_CANCELLED, User::factory()->create(), source: Event::SOURCE_STARLINK_UI);
        CarbonImmutable::setTestNow('2026-09-27 20:01:00');
        $this->scheduledPause($this->actor, '2026-10-26T00:00:00Z');

        CarbonImmutable::setTestNow('2026-10-26 12:00:00');
        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(active: false)]));

        $this->assertSame(1, $this->observations()->count());
    }

    public function test_a_gap_of_exactly_the_tolerance_is_an_order(): void
    {
        // Two clocks each off by the allowed skew could close this gap to
        // zero, never reverse it: at exactly the tolerance the order holds.
        CarbonImmutable::setTestNow('2026-09-27 20:00:00');
        $this->performed(Event::OP_SERVICE_PAUSE_CANCELLED, User::factory()->create(), source: Event::SOURCE_STARLINK_UI);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-27 20:00:00')->addSeconds(ExternalChangeObserver::ORDERING_TOLERANCE_SECONDS));
        $this->scheduledPause($this->actor, '2026-10-26T00:00:00Z');

        CarbonImmutable::setTestNow('2026-10-26 12:00:00');
        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(active: false)]));

        $this->assertSame(0, $this->observations()->count());
    }

    public function test_a_pause_whose_time_is_in_the_future_cannot_explain_a_stop(): void
    {
        // The client says it happened an hour from now: its own clock is fast.
        CarbonImmutable::setTestNow('2026-09-27 20:00:00');
        $future = CarbonImmutable::parse('2026-09-27 21:00:00');
        $this->performed(Event::OP_SERVICE_PAUSE, $this->actor,
            details: ['is_immediate' => false, 'effective_at' => '2026-10-26T00:00:00Z'],
            clientTime: $this->clientTime($future, $future));

        $pause = Event::query()->sole();
        $this->assertSame(Event::TIME_RECEIVED, $pause->occurred_at_source);
        $this->assertSame('2026-09-27 20:00:00', $pause->occurred_at->format('Y-m-d H:i:s'), 'the clock did not move the event');
        $this->assertSame($future->utc()->format(ClientOperationTime::CANONICAL_FORMAT), $pause->client_occurred_at, 'what the client said is kept');

        CarbonImmutable::setTestNow('2026-10-26 12:00:00');
        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(active: false)]));

        $this->assertSame(1, $this->observations()->count());
    }

    public function test_a_pause_older_than_the_outbox_can_hold_cannot_explain_a_stop(): void
    {
        CarbonImmutable::setTestNow('2026-09-27 20:00:00');
        $this->performed(Event::OP_SERVICE_PAUSE, $this->actor,
            details: ['is_immediate' => false, 'effective_at' => '2026-10-26T00:00:00Z'],
            clientTime: $this->clientTime(CarbonImmutable::parse('2026-09-18 20:00:00')));

        $this->assertSame(Event::TIME_RECEIVED, Event::query()->sole()->occurred_at_source);

        CarbonImmutable::setTestNow('2026-10-26 12:00:00');
        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(active: false)]));

        $this->assertSame(1, $this->observations()->count());
    }

    public function test_an_untrusted_cancellation_arriving_after_the_pause_blocks_it(): void
    {
        // Its time cannot be trusted, so it may have come after the pause.
        CarbonImmutable::setTestNow('2026-09-27 20:00:00');
        $this->scheduledPause($this->actor, '2026-10-26T00:00:00Z');
        CarbonImmutable::setTestNow('2026-09-27 22:00:00');
        $this->performed(Event::OP_SERVICE_PAUSE_CANCELLED, User::factory()->create(), source: Event::SOURCE_STARLINK_UI,
            clientTime: ClientOperationTime::none());

        CarbonImmutable::setTestNow('2026-10-26 12:00:00');
        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(active: false)]));

        $this->assertSame(1, $this->observations()->count());
    }

    public function test_an_untrusted_cancellation_received_well_before_the_pause_does_not(): void
    {
        // The control: it was RECEIVED before the pause was made, so it
        // certainly happened before it — an untrusted time is an upper bound.
        CarbonImmutable::setTestNow('2026-09-27 12:00:00');
        $this->performed(Event::OP_SERVICE_PAUSE_CANCELLED, User::factory()->create(), source: Event::SOURCE_STARLINK_UI,
            clientTime: ClientOperationTime::none());
        CarbonImmutable::setTestNow('2026-09-27 20:00:00');
        $this->scheduledPause($this->actor, '2026-10-26T00:00:00Z');

        CarbonImmutable::setTestNow('2026-10-26 12:00:00');
        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(active: false)]));

        $this->assertSame(0, $this->observations()->count());
    }

    public function test_an_untrusted_operation_explains_nothing_even_when_correlated(): void
    {
        $this->target->forceFill(['service_status' => 'إيقاف مؤقت'])->saveQuietly();
        $correlation = $this->performed(Event::OP_SERVICE_REACTIVATE, $this->actor, clientTime: ClientOperationTime::none());

        $this->sync($this->actor, $this->snapshot(['correlation_id' => $correlation]));

        $this->assertSame(1, $this->observations()->count());

        // The control: the same operation with a trusted time explains it.
        $this->target->forceFill(['service_status' => 'إيقاف مؤقت'])->saveQuietly();
        $trusted = $this->performed(Event::OP_SERVICE_REACTIVATE, $this->actor);
        $this->sync($this->actor, $this->snapshot(['correlation_id' => $trusted, 'client_operation_id' => (string) Str::uuid()]));
        $this->assertSame('فعال', $this->target->fresh()->service_status, 'the second sync wrote nothing, so it proves nothing');
        $this->assertSame(1, $this->observations()->count());
    }

    public function test_an_observation_is_filed_at_server_time(): void
    {
        CarbonImmutable::setTestNow('2026-09-27 12:34:56');
        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(active: false)]));

        $observation = $this->observations()->sole();
        $this->assertSame(Event::TIME_SERVER, $observation->occurred_at_source);
        $this->assertSame('2026-09-27 12:34:56', $observation->occurred_at->format('Y-m-d H:i:s'));
        $this->assertNull($observation->client_occurred_at);
    }

    // ---- the recorder's own guarantees ------------------------------------------------

    public function test_an_observation_cannot_name_a_performer(): void
    {
        $this->expectException(LogicException::class);

        app(StarlinkOperationEventRecorder::class)->record(
            (string) Str::uuid(), Event::OP_EXTERNAL_SERVICE_STATE, Event::SOURCE_PROVIDER_SYNC, Event::RESULT_OBSERVED,
            performedBy: $this->actor, observedBy: $this->actor,
        );
    }

    public function test_an_operation_cannot_be_merely_observed(): void
    {
        $this->expectException(LogicException::class);

        app(StarlinkOperationEventRecorder::class)->record(
            (string) Str::uuid(), Event::OP_SERVICE_PAUSE, Event::SOURCE_EXTENSION, Event::RESULT_SUCCESS,
            observedBy: $this->actor,
        );
    }

    public function test_a_recorded_event_can_be_neither_edited_nor_removed(): void
    {
        $event = app(StarlinkOperationEventRecorder::class)->record(
            (string) Str::uuid(), Event::OP_SERVICE_PAUSE, Event::SOURCE_EXTENSION, Event::RESULT_SUCCESS,
            performedBy: $this->actor,
        );

        try {
            $event->forceFill(['result' => Event::RESULT_FAILURE])->save();
            $this->fail('An event was edited.');
        } catch (LogicException) {
        }
        try {
            $event->delete();
            $this->fail('An event was removed.');
        } catch (LogicException) {
        }

        $this->assertSame(Event::RESULT_SUCCESS, Event::query()->sole()->result);
    }

    public function test_only_the_allow_listed_details_are_kept(): void
    {
        $event = app(StarlinkOperationEventRecorder::class)->record(
            (string) Str::uuid(), Event::OP_SERVICE_PAUSE, Event::SOURCE_EXTENSION, Event::RESULT_SUCCESS,
            performedBy: $this->actor,
            details: ['http_status' => 200, 'raw_response' => 'SECRETBODY', 'authorization' => 'Bearer X', 'headers' => ['a' => 'b']],
        );

        $this->assertSame(['http_status' => 200], $event->details);
    }

    // ---- helpers ----------------------------------------------------------------

    /**
     * Changes the observer recorded as made outside LEVANT. A sync that reads
     * a line stopped also leaves a `service_stop_observed` reading under the
     * same source (#47); that is not an observation, and these tests are
     * about observations.
     *
     * @return Builder<Event>
     */
    private function observations(): Builder
    {
        return Event::query()->whereIn('operation', Event::EXTERNAL_OPERATIONS);
    }

    /** @return array<string,mixed> the service_line override */
    private function line(bool $active = true, string $product = self::UNLIMITED, string $description = 'Roam - Unlimited'): array
    {
        return [
            'subscription' => [
                'product_id' => $product,
                'product_description' => $description,
                'active' => $active,
                'is_suspended' => false,
                'is_paused' => false,
            ],
        ];
    }

    /**
     * An operation somebody performed through LEVANT; returns its correlation id.
     *
     * It carries the Extension's own stamps, as a live client sends them: the
     * operation time (now unless `$at` places it) and a delivery-clock reading
     * that agrees with LEVANT's. Since the delayed-delivery review only an
     * operation whose time LEVANT trusts may explain a change; the untrusted
     * cases have tests of their own.
     *
     * @param  array<string,mixed>  $details
     */
    private function performed(
        string $operation,
        User $by,
        string $result = Event::RESULT_SUCCESS,
        bool $unresolved = false,
        string $source = Event::SOURCE_EXTENSION,
        array $details = [],
        ?string $productId = null,
        ?CarbonImmutable $at = null,
        ?ClientOperationTime $clientTime = null,
    ): string {
        $correlation = (string) Str::uuid();
        app(StarlinkOperationEventRecorder::class)->record(
            (string) Str::uuid(), $operation, $source, $result,
            account: $unresolved ? null : $this->target,
            performedBy: $by,
            productId: $productId,
            correlationId: $correlation,
            details: $details,
            clientTime: $clientTime ?? $this->clientTime($at),
        );

        return $correlation;
    }

    /** The Extension's two stamps: when it happened, and this delivery's clock (LEVANT's now unless skewed). */
    private function clientTime(?CarbonImmutable $occurredAt = null, ?CarbonImmutable $sentAt = null): ClientOperationTime
    {
        $now = CarbonImmutable::now();
        $iso = static fn (CarbonImmutable $t): string => $t->utc()->format('Y-m-d\TH:i:s.v\Z');

        return ClientOperationTime::assess($iso($occurredAt ?? $now), $iso($sentAt ?? $now), $now);
    }

    /** A pause as the real one is recorded: accepted, not immediate, with its stop date. */
    private function scheduledPause(User $by, string $effectiveAt, ?CarbonImmutable $at = null): string
    {
        return $this->performed(Event::OP_SERVICE_PAUSE, $by, details: ['is_immediate' => false, 'effective_at' => $effectiveAt], at: $at);
    }
}
