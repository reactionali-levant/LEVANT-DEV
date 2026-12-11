<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderSyncRun;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\StarlinkOperationEvent as Event;
use App\Modules\Accounts\Services\ProviderSync\ProviderEvidenceInterpreter;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\SyncsProviderSnapshots;
use Tests\TestCase;

/**
 * A suspension LEVANT cannot confirm is neither a pause nor service (owner,
 * 2026-11-15).
 *
 * Starlink suspends a line on its own, for reasons only it states — an unpaid
 * bill (1), identity checks (2), its own staff (3), an unsigned letter of
 * authority (4), or a number nobody named. Employees stop a line through the
 * Extension, which Starlink reports as paused or ended; they never stop one
 * in a way Starlink reports only as suspended. So a suspended, unpaused line
 * without Starlink's billing category beside it writes NO status — not
 * «إيقاف مؤقت», which would be a pause nobody made and the start of a supplier
 * payment on its return, and not «فعال» either — and says why, in the one
 * warning every extension can show. The suspension is kept as its own reading
 * (`service_suspension_unconfirmed_observed`), which a later return cannot
 * turn into a payment (`ReactivationPaymentFollowUpTest`).
 *
 * Was: any suspension without the billing category read «إيقاف مؤقت» and was
 * kept as a stop (`ProviderBillingSuspensionSyncTest`, before this change).
 */
final class ProviderUnconfirmedSuspensionSyncTest extends TestCase
{
    use RefreshDatabase;
    use SyncsProviderSnapshots;

    private User $actor;

    private StarlinkAccount $target;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2026-11-15 12:00:00');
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

    /**
     * Every way a suspended line arrives without Starlink's billing category:
     * the snapshot override, what the reading must say it rested on, and the
     * categories it keeps.
     *
     * @return array<string,array{0:array<string,mixed>,1:string,2:?string}>
     */
    public static function unconfirmed(): array
    {
        $suspended = ['subscription' => ['active' => false, 'is_suspended' => true, 'is_paused' => false]];
        $unreadable = ['subscription' => ['active' => false, 'is_suspended' => null, 'is_paused' => false]];
        $current = static fn (?array $categories, ?string $error = null): array => [
            'extension_version' => '0.22.1',
            'suspensions' => ['categories' => $categories, 'read_error' => $error],
        ];

        return [
            'an older extension' => [['extension_version' => '0.21.6', 'service_line' => $suspended], 'not_reported', null],
            'a failed category read' => [$current(null, 'http_503') + ['service_line' => $suspended], 'read_failed', null],
            'no category' => [$current([]) + ['service_line' => $suspended], 'no_category', null],
            'only Starlink\'s "none" (0)' => [$current([0]) + ['service_line' => $suspended], 'no_category', null],
            'identity checks (2)' => [$current([2]) + ['service_line' => $suspended], 'other_category', '2'],
            'a manual hold (3)' => [$current([3]) + ['service_line' => $suspended], 'other_category', '3'],
            'an unsigned letter (4)' => [$current([4]) + ['service_line' => $suspended], 'other_category', '4'],
            'a number nobody named (7)' => [$current([7]) + ['service_line' => $suspended], 'other_category', '7'],
            'several, none billing' => [$current([3, 2]) + ['service_line' => $suspended], 'other_category', '2,3'],
            // A stopped line whose suspension flag could not be read may be a
            // suspension: even beside the billing number it is unconfirmed.
            'the flag unreadable' => [$current([]) + ['service_line' => $unreadable], 'flag_unreadable', null],
            'the flag unreadable beside billing' => [$current([1]) + ['service_line' => $unreadable], 'flag_unreadable', '1'],
            'the flag unreadable, older extension' => [['extension_version' => '0.21.6', 'service_line' => $unreadable], 'flag_unreadable', null],
        ];
    }

    /**
     * @return array<string,array{0:string,1:array<string,mixed>,2:string,3:?string}>
     */
    public static function unconfirmedWhateverLevantHeld(): array
    {
        $cases = [];
        foreach (['فعال', 'إيقاف مؤقت'] as $held) {
            foreach (self::unconfirmed() as $name => [$override, $evidence, $categories]) {
                $cases["LEVANT held {$held}, {$name}"] = [$held, $override, $evidence, $categories];
            }
        }

        return $cases;
    }

    /**
     * @param  array<string,mixed>  $override
     */
    #[DataProvider('unconfirmedWhateverLevantHeld')]
    public function test_an_unconfirmed_suspension_keeps_levant_status_says_why_and_is_kept_as_a_reading(string $held, array $override, string $evidence, ?string $categories): void
    {
        $this->target->forceFill(['service_status' => $held])->save();

        $result = $this->sync($this->actor, $this->snapshot($override));

        $this->assertSame($held, $this->target->fresh()->service_status, 'an unconfirmed suspension wrote a status');
        $this->assertNotContains('service_status', array_column($result->changes, 'field'));
        $this->assertContains(ProviderEvidenceInterpreter::WARN_SUSPENSION_UNCONFIRMED, $result->warnings);
        // The one an older extension can word.
        $this->assertContains(ProviderEvidenceInterpreter::WARN_SERVICE_STATE_UNREADABLE, $result->warnings);
        $this->assertNotContains(ProviderEvidenceInterpreter::WARN_BILLING_SUSPENDED, $result->warnings);
        $this->assertSame(0, Event::query()->whereIn('operation', [Event::OP_SERVICE_STOP_OBSERVED, Event::OP_EXTERNAL_SERVICE_STATE])->count(), 'an unconfirmed suspension was kept as a stop');
        $this->assertSame(0, Event::query()->where('operation', Event::OP_SERVICE_BILLING_SUSPENSION_OBSERVED)->count());

        $reading = Event::query()->where('operation', Event::OP_SERVICE_SUSPENSION_UNCONFIRMED_OBSERVED)->sole();
        $this->assertSame([$evidence, $categories], [$reading->details['suspension_evidence'] ?? null, $reading->details['suspension_categories'] ?? null]);
        $this->assertSame(Event::RESULT_OBSERVED, $reading->result);
        $this->assertSame(Event::SOURCE_PROVIDER_SYNC, $reading->source);
        $this->assertNull($reading->performed_by_user_id, 'a reading names nobody as having done it');
        $this->assertSame($this->actor->id, $reading->observed_by_user_id);
        $this->assertNull($reading->new_value, 'a suspension is no status');
        $this->assertSame($this->target->id, $reading->starlink_account_id);

        // Read again: still one suspension, still no status.
        $this->travel(1)->hours();
        $this->sync($this->actor, $this->snapshot($override));
        $this->assertSame(1, Event::query()->where('operation', Event::OP_SERVICE_SUSPENSION_UNCONFIRMED_OBSERVED)->count());
        $this->assertSame($held, $this->target->fresh()->service_status);
    }

    /**
     * A real pause, or an ended line (a company «إيقاف» is a DELETE), is still
     * «إيقاف مؤقت», from any extension — a pause beside a suspension included.
     *
     * @return array<string,array{0:array<string,mixed>,1:string}>
     */
    public static function stopsSomebodyMade(): array
    {
        $current = ['extension_version' => '0.22.1', 'suspensions' => ['categories' => [3], 'read_error' => null]];
        $older = ['extension_version' => '0.21.6'];
        $paused = ['subscription' => ['active' => false, 'is_suspended' => false, 'is_paused' => true]];
        $pausedAndSuspended = ['subscription' => ['active' => false, 'is_suspended' => true, 'is_paused' => true]];
        $ended = ['subscription' => ['active' => false, 'is_suspended' => false, 'is_paused' => false]];
        $endedPauseUnread = ['subscription' => ['active' => false, 'is_suspended' => false, 'is_paused' => null]];

        return [
            'paused, current' => [$current + ['service_line' => $paused], Event::STOP_CAUSE_PAUSED],
            'paused, older' => [$older + ['service_line' => $paused], Event::STOP_CAUSE_PAUSED],
            'paused beside a suspension, current' => [$current + ['service_line' => $pausedAndSuspended], Event::STOP_CAUSE_PAUSED],
            'paused beside a suspension, older' => [$older + ['service_line' => $pausedAndSuspended], Event::STOP_CAUSE_PAUSED],
            'ended, current' => [$current + ['service_line' => $ended], Event::STOP_CAUSE_INACTIVE],
            'ended, older' => [$older + ['service_line' => $ended], Event::STOP_CAUSE_INACTIVE],
            // Not suspended and not active: paused or ended, either one a stop somebody made.
            'ended, the pause flag unread' => [$current + ['service_line' => $endedPauseUnread], Event::STOP_CAUSE_INACTIVE],
        ];
    }

    /** @param array<string,mixed> $override */
    #[DataProvider('stopsSomebodyMade')]
    public function test_a_stop_somebody_made_is_still_a_pause_from_any_extension(array $override, string $cause): void
    {
        $result = $this->sync($this->actor, $this->snapshot($override));

        $this->assertSame('إيقاف مؤقت', $this->target->fresh()->service_status);
        $this->assertNotContains(ProviderEvidenceInterpreter::WARN_SUSPENSION_UNCONFIRMED, $result->warnings);
        $this->assertNotContains(ProviderEvidenceInterpreter::WARN_SERVICE_STATE_UNREADABLE, $result->warnings);
        $stop = Event::query()->where('operation', Event::OP_EXTERNAL_SERVICE_STATE)->sole();
        $this->assertSame(['إيقاف مؤقت', $cause], [$stop->new_value, $stop->details['stop_cause'] ?? null]);
        $this->assertSame(0, Event::query()->whereIn('operation', Event::SUSPENSION_READINGS)->count());
    }

    /**
     * Unknown is not service either. Only a fresh read of the line in service
     * writes «فعال» — and a line whose flags say nothing still writes nothing.
     */
    public function test_only_a_read_of_the_line_in_service_writes_active(): void
    {
        $this->target->forceFill(['service_status' => 'إيقاف مؤقت'])->save();
        $suspended = ['service_line' => ['subscription' => ['active' => false, 'is_suspended' => true, 'is_paused' => false]]];
        $this->sync($this->actor, $this->snapshot($suspended));

        $this->travel(1)->hours();
        $result = $this->sync($this->actor, $this->snapshot(['service_line' => ['subscription' => ['active' => null, 'is_suspended' => null, 'is_paused' => null]]]));
        $this->assertSame('إيقاف مؤقت', $this->target->fresh()->service_status);
        $this->assertSame([ProviderEvidenceInterpreter::WARN_SERVICE_STATE_UNREADABLE], array_values(array_intersect(
            $result->warnings, [ProviderEvidenceInterpreter::WARN_SERVICE_STATE_UNREADABLE, ProviderEvidenceInterpreter::WARN_SUSPENSION_UNCONFIRMED],
        )), 'flags that say nothing are no suspension');
        $this->assertSame(1, Event::query()->where('operation', Event::OP_SERVICE_SUSPENSION_UNCONFIRMED_OBSERVED)->count());

        $this->travel(1)->hours();
        $this->sync($this->actor, $this->snapshot());
        $this->assertSame('فعال', $this->target->fresh()->service_status);
    }

    /**
     * One suspension, one reading, whichever client reads it — and the reason
     * known later is news: Starlink's billing category, read by a newer
     * extension, after an older one saw only "suspended". The gap afterwards
     * (category lifted, line still suspended) is the same hold.
     */
    public function test_one_suspension_is_one_reading_and_a_billing_hold_confirmed_later_is_news(): void
    {
        $older = ['extension_version' => '0.21.6', 'service_line' => ['subscription' => ['active' => false, 'is_suspended' => true, 'is_paused' => false]]];
        $current = static fn (array $categories): array => ['extension_version' => '0.22.1', 'suspensions' => ['categories' => $categories, 'read_error' => null]] + $older;
        $readings = function (array $override): array {
            $this->travel(10)->minutes();
            $this->sync($this->actor, $this->snapshot($override));

            return Event::query()->whereIn('operation', Event::SUSPENSION_READINGS)->orderBy('id')->pluck('operation')->all();
        };
        $unconfirmed = Event::OP_SERVICE_SUSPENSION_UNCONFIRMED_OBSERVED;
        $billing = Event::OP_SERVICE_BILLING_SUSPENSION_OBSERVED;

        $this->assertSame([$unconfirmed], $readings($older));
        $this->assertSame([$unconfirmed], $readings($current([3])), 'the same suspension, read with a reason that is not billing');
        $this->assertSame([$unconfirmed, $billing], $readings($current([1])), 'a billing hold confirmed later was lost');
        $this->assertSame([$unconfirmed, $billing], $readings($older), 'an older extension during the hold is a second suspension');
        $this->assertSame([$unconfirmed, $billing], $readings($current([])), 'the gap is a second suspension');
        $this->assertSame([$unconfirmed, $billing], $readings($current([1])), 'the same billing hold read again');
        $this->assertSame('فعال', $this->target->fresh()->service_status);
    }

    /** A retry of the same operation is the run it replays: no second reading. */
    public function test_a_replayed_sync_records_the_suspension_once(): void
    {
        $snapshot = $this->snapshot(['service_line' => ['subscription' => ['active' => false, 'is_suspended' => true, 'is_paused' => false]]]);

        $first = $this->sync($this->actor, $snapshot);
        $this->travel(1)->minutes();
        $replay = $this->sync($this->actor, $snapshot);

        $this->assertSame($first->warnings, $replay->warnings);
        $this->assertSame(1, ProviderSyncRun::query()->count());
        $this->assertSame(1, Event::query()->where('operation', Event::OP_SERVICE_SUSPENSION_UNCONFIRMED_OBSERVED)->count());
    }

    public function test_a_shadow_sync_reads_the_suspension_and_records_nothing(): void
    {
        $result = $this->sync($this->actor, $this->snapshot(['service_line' => ['subscription' => ['active' => false, 'is_suspended' => true, 'is_paused' => false]]]), ProviderSyncMode::SHADOW);

        $this->assertContains(ProviderEvidenceInterpreter::WARN_SUSPENSION_UNCONFIRMED, $result->warnings);
        $this->assertSame(0, Event::query()->whereIn('operation', Event::SUSPENSION_READINGS)->count());
        $this->assertSame('فعال', $this->target->fresh()->service_status);
    }

    /**
     * The reading commits with the sync that read it, or not at all: it is
     * written inside the sync's transaction, under the account lock the sync
     * took first. A failure after it — here the run's own completion, the
     * transaction's last write, refused only once the reading exists — leaves
     * no reading, and the run failed.
     */
    public function test_a_sync_that_fails_after_the_reading_leaves_no_reading(): void
    {
        DB::statement("CREATE TRIGGER refuse_completion_after_suspension BEFORE UPDATE ON provider_sync_runs
            WHEN NEW.status = 'completed'
                AND (SELECT COUNT(*) FROM starlink_operation_events WHERE operation = 'service_suspension_unconfirmed_observed') > 0
            BEGIN SELECT RAISE(ABORT, 'simulated'); END");

        try {
            $this->sync($this->actor, $this->snapshot(['service_line' => ['subscription' => ['active' => false, 'is_suspended' => true, 'is_paused' => false]]]));
            $this->fail('the simulated failure did not happen after the reading');
        } catch (QueryException $e) {
            $this->assertStringContainsString('simulated', $e->getMessage());
        }

        $this->assertSame(0, Event::query()->whereIn('operation', Event::SUSPENSION_READINGS)->count(), 'a reading outlived its sync');
        $this->assertSame(ProviderSyncRun::STATUS_FAILED, ProviderSyncRun::query()->sole()->status);

        DB::statement('DROP TRIGGER refuse_completion_after_suspension');
        $this->sync($this->actor, $this->snapshot(['service_line' => ['subscription' => ['active' => false, 'is_suspended' => true, 'is_paused' => false]]]));
        $this->assertSame(1, Event::query()->whereIn('operation', Event::SUSPENSION_READINGS)->count());
    }
}
