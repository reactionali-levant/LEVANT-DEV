<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\StarlinkOperationEvent as Event;
use App\Modules\Accounts\Services\OperationEvents\ClientOperationTime;
use App\Modules\Accounts\Services\OperationEvents\StarlinkOperationEventRecorder;
use App\Modules\Accounts\Services\ProviderSync\ProviderEvidenceInterpreter as I;
use App\Modules\Accounts\Services\ProviderSync\ProviderSnapshot;
use App\Modules\Accounts\ValueObjects\ProviderPlanValue;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\SyncsProviderSnapshots;
use Tests\TestCase;

/**
 * A line in Standby is a bridge, not a state.
 *
 * Captured 2026-09-27: a stopped line put into Standby reports `active` true
 * on `cy-standby-mode`. Read like any other line it would have become `فعال`
 * and been priced as an unknown plan — for a device nobody is using, for the
 * few minutes before the employee reactivates it. So the status and the plan
 * value are left as LEVANT held them, everything else reconciles, and the
 * sync after the reactivation writes the real ones.
 */
final class ProviderSyncStandbyTest extends TestCase
{
    use RefreshDatabase;
    use SyncsProviderSnapshots;

    private User $actor;

    private StarlinkAccount $target;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bindFakeSyncAccess();
        $this->actor = User::factory()->create();
        $this->target = $this->account('1300', [
            'serial_number' => self::SERIAL, 'kit_number' => self::KIT, 'ut_number' => self::UT, 'acc_number' => self::ACC,
            'account_name' => 'OLD NAME',
            'service_status' => 'إيقاف مؤقت',
            'financial_value_amount' => '65.00',
        ]);
    }

    public function test_a_standby_line_keeps_levents_status_and_plan_and_still_reconciles_the_rest(): void
    {
        $result = $this->sync($this->actor, $this->snapshot(['service_line' => $this->standby()]));

        $fresh = $this->target->fresh();
        $this->assertSame('إيقاف مؤقت', $fresh->service_status);
        $this->assertSame('65.00', (string) $fresh->financial_value_amount);
        $this->assertSame('CUSTOMER NAME', $fresh->account_name, 'other provider fields still reconcile');
        $this->assertContains(I::WARN_STANDBY_TRANSITIONAL, $result->warnings);
        $this->assertNotContains(I::WARN_PLAN_UNKNOWN, $result->warnings, 'Standby is not an unknown plan');
        $this->assertSame(0, Event::query()->count(), 'no false Active and no plan observation');
    }

    public function test_an_active_levent_account_is_not_stopped_by_standby_either(): void
    {
        $this->target->forceFill(['service_status' => 'فعال', 'financial_value_amount' => '130.00'])->saveQuietly();

        $this->sync($this->actor, $this->snapshot(['service_line' => $this->standby()]));

        $this->assertSame('فعال', $this->target->fresh()->service_status);
        $this->assertSame('130.00', (string) $this->target->fresh()->financial_value_amount);
        $this->assertSame(0, Event::query()->count());
    }

    public function test_a_line_heading_into_standby_is_left_alone_too(): void
    {
        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(product: self::UNLIMITED, active: true, standby: false, pending: true)]));

        $this->assertSame('إيقاف مؤقت', $this->target->fresh()->service_status);
        $this->assertSame('65.00', (string) $this->target->fresh()->financial_value_amount);
    }

    public function test_the_standby_flag_alone_is_enough(): void
    {
        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(product: self::UNLIMITED, active: true, standby: true, pending: false)]));

        $this->assertSame('إيقاف مؤقت', $this->target->fresh()->service_status);
    }

    public function test_an_older_extension_is_read_by_the_standby_product(): void
    {
        // No flags at all: an extension before 0.8.0. The product id says it.
        $line = $this->standby();
        unset($line['subscription']['is_standby'], $line['subscription']['is_standby_pending']);

        $result = $this->sync($this->actor, $this->snapshot(['service_line' => $line]));

        $this->assertSame('إيقاف مؤقت', $this->target->fresh()->service_status);
        $this->assertContains(I::WARN_STANDBY_TRANSITIONAL, $result->warnings);
    }

    public function test_an_older_extension_on_a_normal_plan_is_read_as_before(): void
    {
        $line = $this->line(product: self::UNLIMITED, active: true, standby: false, pending: false);
        unset($line['subscription']['is_standby'], $line['subscription']['is_standby_pending']);

        $this->sync($this->actor, $this->snapshot(['service_line' => $line]));

        $this->assertSame('فعال', $this->target->fresh()->service_status);
        $this->assertSame('130.00', (string) $this->target->fresh()->financial_value_amount);
    }

    public function test_reported_but_unreadable_standby_flags_fail_closed_on_the_status(): void
    {
        $result = $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(product: self::UNLIMITED, active: true, standby: null, pending: false)]));

        $fresh = $this->target->fresh();
        $this->assertSame('إيقاف مؤقت', $fresh->service_status, 'active alone cannot say the line is in service');
        $this->assertContains(I::WARN_SERVICE_STATE_UNREADABLE, $result->warnings);
        // The plan is the product's and does not depend on Standby.
        $this->assertSame('130.00', (string) $fresh->financial_value_amount);
    }

    public function test_the_same_line_with_readable_flags_is_written(): void
    {
        // The control for the case above.
        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(product: self::UNLIMITED, active: true, standby: false, pending: false)]));

        $this->assertSame('فعال', $this->target->fresh()->service_status);
    }

    public function test_a_pending_data_entry_item_waits_for_the_line_to_leave_standby(): void
    {
        $task = $this->pendingTask($this->target);

        $this->sync($this->actor, $this->snapshot(['service_line' => $this->standby()]));
        $this->assertSame(ActivationDataEntryTask::STATUS_PENDING, $task->fresh()->status);

        $this->sync($this->actor, $this->snapshot(['service_line' => $this->line(product: self::UNLIMITED, active: true, standby: false, pending: false)]));
        $this->assertNotSame(ActivationDataEntryTask::STATUS_PENDING, $task->fresh()->status);
    }

    public function test_after_the_standby_reactivation_the_fresh_sync_writes_the_real_plan_and_state(): void
    {
        $this->sync($this->actor, $this->snapshot(['service_line' => $this->standby()]));

        $correlation = (string) Str::uuid();
        app(StarlinkOperationEventRecorder::class)->record(
            (string) Str::uuid(), Event::OP_SERVICE_REACTIVATE, Event::SOURCE_EXTENSION, Event::RESULT_SUCCESS,
            account: $this->target, performedBy: $this->actor, productId: self::UNLIMITED,
            correlationId: $correlation, details: ['reactivation_path' => Event::PATH_STANDBY, 'schedule' => false],
            // The stamps a live Extension sends; an untrusted time explains nothing.
            clientTime: ClientOperationTime::assess($now = CarbonImmutable::now()->utc()->format('Y-m-d\TH:i:s.v\Z'), $now, CarbonImmutable::now()),
        );

        $this->sync($this->actor, $this->snapshot([
            'correlation_id' => $correlation,
            'service_line' => $this->line(product: self::UNLIMITED, active: true, standby: false, pending: false),
        ]));

        $fresh = $this->target->fresh();
        $this->assertSame('فعال', $fresh->service_status);
        $this->assertSame('130.00', (string) $fresh->financial_value_amount);
        $this->assertSame(0, Event::query()->where('source', Event::SOURCE_PROVIDER_SYNC)->count(), 'the reactivation explains both');
    }

    public function test_an_older_extensions_snapshot_fingerprints_exactly_as_before_the_flags(): void
    {
        // Computed at 5b2622f, before the flags existed. A pending sync saved
        // by an older extension must still replay after this ships, not come
        // back as `provider_sync_operation_reused`.
        $payload = json_decode((string) file_get_contents(__DIR__.'/fixtures/provider-snapshot-0.7.0.json'), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(
            '16d2ed9cf48a4647c4380d61cd31b62d55c347ce00c2577348172b0d294c52e9',
            ProviderSnapshot::fromValidated($payload)->digest(),
        );

        // And reported flags ARE evidence: the same line with them differs.
        $payload['service_line']['subscription'] += ['is_standby' => false, 'is_standby_pending' => false];
        $this->assertNotSame(
            '16d2ed9cf48a4647c4380d61cd31b62d55c347ce00c2577348172b0d294c52e9',
            ProviderSnapshot::fromValidated($payload)->digest(),
        );
    }

    /** @return array<string,mixed> the service_line override for a line in Standby, as captured */
    private function standby(): array
    {
        $line = $this->line(product: ProviderPlanValue::STANDBY_PRODUCT_ID, active: true, standby: true, pending: false);
        $line['subscription']['product_description'] = 'Standby Mode';

        return $line;
    }

    /** @return array<string,mixed> */
    private function line(string $product, ?bool $active, ?bool $standby, ?bool $pending): array
    {
        return [
            'subscription' => [
                'product_id' => $product,
                'product_description' => $product === self::UNLIMITED ? 'Roam - Unlimited' : null,
                'active' => $active,
                'is_suspended' => false,
                'is_paused' => false,
                'is_standby' => $standby,
                'is_standby_pending' => $pending,
            ],
        ];
    }
}
