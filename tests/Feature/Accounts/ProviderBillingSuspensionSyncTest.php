<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\StarlinkOperationEvent as Event;
use App\Modules\Accounts\Services\OperationEvents\StarlinkOperationEventRecorder;
use App\Modules\Accounts\Services\ProviderSync\ProviderEvidenceInterpreter;
use App\Modules\Accounts\Services\ProviderSync\ProviderSnapshot;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncMode;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\SyncsProviderSnapshots;
use Tests\TestCase;

/**
 * A line Starlink holds over an unpaid bill is not a pause (team lead,
 * 2026-11-14).
 *
 * M176 (2026-11-06) read `active: false, isSuspended: true, isPaused: false`,
 * and the account's `active-suspension-categories` held 1 — Starlink's own
 * billing category. The sync wrote «إيقاف مؤقت» and recorded a stop. Now, with
 * that category read in the same snapshot, LEVANT keeps the status it holds,
 * says why, and keeps the hold as its own reading. A real pause is still a
 * pause. A suspension without that evidence keeps the status too, as one
 * LEVANT could not confirm (owner, 2026-11-15) — its boundary is
 * `ProviderUnconfirmedSuspensionSyncTest`.
 */
final class ProviderBillingSuspensionSyncTest extends TestCase
{
    use RefreshDatabase;
    use SyncsProviderSnapshots;

    private User $actor;

    private StarlinkAccount $target;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2026-11-14 12:00:00');
        $this->bindFakeSyncAccess();

        $this->actor = User::factory()->create();
        $this->actor->forceFill(['role' => User::ROLE_EMPLOYEE])->saveQuietly();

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

    public function test_a_billing_hold_keeps_levant_status_says_why_and_is_kept_as_a_reading(): void
    {
        $result = $this->sync($this->actor, $this->held());

        $this->assertSame('فعال', $this->target->fresh()->service_status, 'a billing hold was written as a pause');
        $this->assertContains(ProviderEvidenceInterpreter::WARN_BILLING_SUSPENDED, $result->warnings);
        // Only an extension that reads the categories can confirm a hold, and
        // every one of those words it: no fallback, and no unconfirmed reason.
        $this->assertNotContains(ProviderEvidenceInterpreter::WARN_SERVICE_STATE_UNREADABLE, $result->warnings);
        $this->assertNotContains(ProviderEvidenceInterpreter::WARN_SUSPENSION_UNCONFIRMED, $result->warnings);
        $this->assertSame(0, Event::query()->where('operation', Event::OP_SERVICE_STOP_OBSERVED)->count(), 'a billing hold was recorded as a stop');
        $this->assertSame(0, Event::query()->where('operation', Event::OP_EXTERNAL_SERVICE_STATE)->count());
        $this->assertSame(0, Event::query()->where('operation', Event::OP_SERVICE_SUSPENSION_UNCONFIRMED_OBSERVED)->count());

        $reading = Event::query()->where('operation', Event::OP_SERVICE_BILLING_SUSPENSION_OBSERVED)->sole();
        $this->assertSame(['billing_category', '1'], [$reading->details['suspension_evidence'] ?? null, $reading->details['suspension_categories'] ?? null]);
        $this->assertSame(Event::RESULT_OBSERVED, $reading->result);
        $this->assertNull($reading->performed_by_user_id, 'a reading names nobody as having done it');
        $this->assertSame($this->actor->id, $reading->observed_by_user_id);

        // Read again: still one hold, still no status written.
        $this->travel(1)->hours();
        $this->sync($this->actor, $this->held());
        $this->assertSame(1, Event::query()->where('operation', Event::OP_SERVICE_BILLING_SUSPENSION_OBSERVED)->count());
        $this->assertSame('فعال', $this->target->fresh()->service_status);
    }

    public function test_a_status_levant_already_held_stopped_is_kept_too(): void
    {
        $this->target->forceFill(['service_status' => 'إيقاف مؤقت'])->save();

        $this->sync($this->actor, $this->held());

        $this->assertSame('إيقاف مؤقت', $this->target->fresh()->service_status);
        $this->assertSame(0, Event::query()->where('operation', Event::OP_SERVICE_STOP_OBSERVED)->count());
    }

    public function test_a_real_pause_is_still_a_pause_whatever_the_account_owes(): void
    {
        foreach ([[], [1]] as $categories) {
            $this->target->forceFill(['service_status' => 'فعال'])->save();
            Event::query()->delete();

            $result = $this->sync($this->actor, $this->snapshot([
                'service_line' => $this->line(active: false, suspended: $categories !== [], paused: true),
                'suspensions' => ['categories' => $categories, 'read_error' => null],
            ]));

            $this->assertSame('إيقاف مؤقت', $this->target->fresh()->service_status, json_encode($categories));
            $this->assertNotContains(ProviderEvidenceInterpreter::WARN_BILLING_SUSPENDED, $result->warnings);
            $this->assertSame(0, Event::query()->where('operation', Event::OP_SERVICE_BILLING_SUSPENSION_OBSERVED)->count());
        }
    }

    /**
     * A stop LEVANT already held is kept as a reading (a changed status is an
     * external observation instead), and the reading says which flag it saw:
     * only a stop somebody made clears a suspension. Was: a suspension was a
     * stop too, kept as `stop_cause: suspended`; it now writes no status and
     * leaves no stop reading at all (owner, 2026-11-15), only its own.
     */
    public function test_a_stop_reading_says_whether_it_saw_a_pause_or_an_ended_line(): void
    {
        foreach ([[true, false, Event::STOP_CAUSE_PAUSED], [false, true, null], [false, false, Event::STOP_CAUSE_INACTIVE]] as [$paused, $suspended, $cause]) {
            $this->target->forceFill(['service_status' => 'إيقاف مؤقت'])->save();
            Event::query()->delete();

            $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(active: false, suspended: $suspended, paused: $paused)]));

            $readings = Event::query()->where('operation', Event::OP_SERVICE_STOP_OBSERVED)->get();
            $this->assertSame($cause === null ? [] : [$cause], $readings->map(fn (Event $e): ?string => $e->details['stop_cause'] ?? null)->all());
            $this->assertSame($suspended ? 1 : 0, Event::query()->where('operation', Event::OP_SERVICE_SUSPENSION_UNCONFIRMED_OBSERVED)->count());
        }
    }

    /**
     * One stop, one reading — except that a line last seen stopped as a
     * suspension and now read paused or ended was stopped by somebody since,
     * the one stop a suspension waits for (review of #146). No sync writes a
     * stop with `stop_cause: suspended` any more, but #146's server did, so
     * this one is kept as that server left it. Nothing else is news: the same
     * cause again, or an ended line after a pause. A suspension after the
     * pause is no stop at all — it is its own reading — and the pause after
     * THAT is a new stop again.
     */
    public function test_a_stop_somebody_made_after_one_kept_as_a_suspension_is_a_new_reading(): void
    {
        $this->target->forceFill(['service_status' => 'إيقاف مؤقت'])->save();
        app(StarlinkOperationEventRecorder::class)->record(
            eventUuid: (string) Str::uuid(),
            operation: Event::OP_SERVICE_STOP_OBSERVED,
            source: Event::SOURCE_PROVIDER_SYNC,
            result: Event::RESULT_OBSERVED,
            account: $this->target,
            observedBy: $this->actor,
            newValue: ServiceStatus::Suspended->value,
            details: ['sync_operation_id' => (string) Str::uuid(), 'stop_cause' => Event::STOP_CAUSE_SUSPENDED],
        );
        $read = function (bool $suspended, bool $paused): array {
            $this->travel(1)->hours();
            $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(active: false, suspended: $suspended, paused: $paused)]));

            return Event::query()->where('operation', Event::OP_SERVICE_STOP_OBSERVED)->orderBy('id')->get()
                ->map(fn (Event $e): ?string => $e->details['stop_cause'] ?? null)->all();
        };
        $suspended = Event::STOP_CAUSE_SUSPENDED;
        $paused = Event::STOP_CAUSE_PAUSED;

        $this->assertSame([$suspended, $paused], $read(false, true), 'a pause after a suspension was lost');
        $this->assertSame([$suspended, $paused], $read(false, true), 'the same pause read again');
        $this->assertSame([$suspended, $paused], $read(false, false), 'an ended line after a pause is no news');
        $this->assertSame([$suspended, $paused], $read(true, false), 'a suspension was kept as a stop');
        $this->assertSame(1, Event::query()->where('operation', Event::OP_SERVICE_SUSPENSION_UNCONFIRMED_OBSERVED)->count());
        $this->assertSame([$suspended, $paused, $paused], $read(false, true), 'a pause after a suspension reading was lost');
    }

    /**
     * A stop LEVANT did not hold is an outside observation and no stop reading
     * — so the observation says what was read. A return says nothing of the
     * kind. Was also: a suspension, observed as `stop_cause: suspended`; a
     * suspension is no stop and moves no status now, so it leaves no outside
     * observation (`ProviderUnconfirmedSuspensionSyncTest`).
     */
    #[DataProvider('stopsReadAs')]
    public function test_an_outside_stop_says_what_it_saw_and_a_return_says_nothing(bool $paused, bool $suspended, string $cause): void
    {
        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(active: false, suspended: $suspended, paused: $paused)]));

        $stop = Event::query()->where('operation', Event::OP_EXTERNAL_SERVICE_STATE)->sole();
        $this->assertSame([ServiceStatus::Suspended->value, $cause], [$stop->new_value, $stop->details['stop_cause'] ?? null]);
        $this->assertSame(0, Event::query()->where('operation', Event::OP_SERVICE_STOP_OBSERVED)->count());

        $this->travel(1)->hours();
        $this->sync($this->actor, $this->snapshot());
        $return = Event::query()->where('operation', Event::OP_EXTERNAL_SERVICE_STATE)->latest('id')->first();
        $this->assertSame(ServiceStatus::Active->value, $return->new_value);
        $this->assertArrayNotHasKey('stop_cause', $return->details ?? []);
    }

    /** The same read moving the plan too: the plan observation is no stop and says no cause. */
    public function test_a_plan_observed_on_a_stopped_read_says_no_stop_cause(): void
    {
        $this->sync($this->actor, $this->snapshot(['service_line' => ['subscription' => [
            'product_id' => self::ROAM_100, 'product_description' => 'Roam - 100 GB',
            'active' => false, 'is_suspended' => false, 'is_paused' => true,
        ]]]));

        $this->assertSame(Event::STOP_CAUSE_PAUSED, Event::query()->where('operation', Event::OP_EXTERNAL_SERVICE_STATE)->sole()->details['stop_cause'] ?? null);
        $plan = Event::query()->where('operation', Event::OP_EXTERNAL_PLAN_CHANGE)->sole();
        $this->assertArrayNotHasKey('stop_cause', $plan->details ?? []);
    }

    /** @return array<string,array{0:bool,1:bool,2:string}> */
    public static function stopsReadAs(): array
    {
        return [
            'paused' => [true, false, Event::STOP_CAUSE_PAUSED],
            'paused beside a suspension' => [true, true, Event::STOP_CAUSE_PAUSED],
            'ended' => [false, false, Event::STOP_CAUSE_INACTIVE],
        ];
    }

    /**
     * Without Starlink's billing category read in the same snapshot nothing
     * here is a billing hold: an extension before 0.22.0 (no section), a read
     * that failed, a hold for another reason. Was: those read exactly as
     * before, «إيقاف مؤقت» and a stop. Now each keeps LEVANT's status as a
     * suspension LEVANT could not confirm (owner, 2026-11-15); the whole
     * boundary is `ProviderUnconfirmedSuspensionSyncTest`.
     *
     * @return array<string,array{0:array<string,mixed>}>
     */
    public static function withoutBillingEvidence(): array
    {
        return [
            'an older extension' => [[]],
            'a failed read' => [['suspensions' => ['categories' => null, 'read_error' => 'http_503']]],
            'nothing held' => [['suspensions' => ['categories' => [], 'read_error' => null]]],
            'a manual hold' => [['suspensions' => ['categories' => [3], 'read_error' => null]]],
        ];
    }

    /** @param array<string,mixed> $suspensions */
    #[DataProvider('withoutBillingEvidence')]
    public function test_a_suspension_without_billing_evidence_is_no_billing_hold_and_no_pause(array $suspensions): void
    {
        $result = $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(active: false, suspended: true)] + $suspensions));

        $this->assertSame('فعال', $this->target->fresh()->service_status, 'an unconfirmed suspension was written as a pause');
        $this->assertNotContains(ProviderEvidenceInterpreter::WARN_BILLING_SUSPENDED, $result->warnings);
        $this->assertContains(ProviderEvidenceInterpreter::WARN_SUSPENSION_UNCONFIRMED, $result->warnings);
        $this->assertSame(0, Event::query()->where('operation', Event::OP_EXTERNAL_SERVICE_STATE)->count());
        $this->assertSame(0, Event::query()->where('operation', Event::OP_SERVICE_BILLING_SUSPENSION_OBSERVED)->count());
        $this->assertSame(1, Event::query()->where('operation', Event::OP_SERVICE_SUSPENSION_UNCONFIRMED_OBSERVED)->count());
    }

    public function test_recovery_is_a_fresh_read_of_the_line_in_service_not_a_cleared_category(): void
    {
        $this->target->forceFill(['service_status' => 'إيقاف مؤقت'])->save();
        $this->sync($this->actor, $this->held());

        // The bill is paid and Starlink lifts the category, but the line is
        // still suspended: nothing says it is back, so nothing writes «فعال».
        $this->travel(1)->hours();
        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(active: false, suspended: true), 'suspensions' => ['categories' => [], 'read_error' => null]]));
        $this->assertNotSame('فعال', $this->target->fresh()->service_status);

        // A fresh read of the line in service is what writes it.
        $this->travel(1)->hours();
        $this->sync($this->actor, $this->snapshot(['suspensions' => ['categories' => [], 'read_error' => null]]));
        $this->assertSame('فعال', $this->target->fresh()->service_status);
    }

    public function test_a_shadow_sync_reads_the_hold_and_records_nothing(): void
    {
        $result = $this->sync($this->actor, $this->held(), ProviderSyncMode::SHADOW);

        $this->assertContains(ProviderEvidenceInterpreter::WARN_BILLING_SUSPENDED, $result->warnings);
        $this->assertSame(0, Event::query()->where('operation', Event::OP_SERVICE_BILLING_SUSPENSION_OBSERVED)->count());
    }

    public function test_an_older_extension_retry_fingerprints_as_it_always_did(): void
    {
        $old = $this->payload();
        $this->assertArrayNotHasKey('suspensions', $old);
        $with = $this->payload(['suspensions' => ['categories' => [], 'read_error' => null]]);

        // Absent is not "nothing held": the two are different evidence, and an
        // older client's digest is untouched by a section it never sends.
        $this->assertNotSame(ProviderSnapshot::fromValidated($old)->evidenceDigest(), ProviderSnapshot::fromValidated($with)->evidenceDigest());
        $this->assertFalse(ProviderSnapshot::fromValidated($old)->suspensionsReported);
        $this->assertFalse(ProviderSnapshot::fromValidated($with)->reportsBillingSuspension());
        $this->assertTrue(ProviderSnapshot::fromValidated($this->payload(['suspensions' => ['categories' => [0, 1], 'read_error' => null]]))->reportsBillingSuspension());
    }

    private function held(): ProviderSnapshot
    {
        return $this->snapshot([
            'service_line' => $this->line(active: false, suspended: true),
            'suspensions' => ['categories' => [1], 'read_error' => null],
        ]);
    }

    /** @return array<string,mixed> */
    private function line(bool $active = true, bool $suspended = false, bool $paused = false): array
    {
        return ['subscription' => [
            'product_id' => self::UNLIMITED, 'product_description' => 'Roam - Unlimited',
            'active' => $active, 'is_suspended' => $suspended, 'is_paused' => $paused,
        ]];
    }
}
