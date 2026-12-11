<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ServiceStatusTransitionService;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * `جاهز للتفعيل` — the V2 pool-membership transition.
 *
 * This file restates `ReservedServiceStatusTest`, which pinned the retired
 * `محجوز` contract: entering the word moved an allocation queue, leaving it
 * released a slot, and a whole rollout enum staged the cutover. V2 deleted the
 * queue, so the transition service shrank to what the business rule actually
 * needs:
 *
 *  - the vocabulary is the `ServiceStatus` enum, aliases canonicalise, unknown words
 *    refuse — and an unchanged legacy value still tolerates a re-send;
 *  - an account may claim `جاهز للتفعيل` only when it could actually serve as
 *    pool stock: no serial, no activation history, no active job;
 *  - no status may change at all while an activation job holds the account —
 *    the web form must not repaint a device mid-flight;
 *  - everything else is an ordinary column write with an audit row. No queue,
 *    no machine-column choreography, no modes.
 */
final class ReadyServiceStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_entering_the_pool_is_an_ordinary_audited_write(): void
    {
        $account = $this->account('1001', ServiceStatus::LEGACY_INACTIVE);
        $actor = $this->admin();

        $effect = $this->apply($actor, $account, 'جاهز للتفعيل');

        $this->assertSame(ServiceStatusTransitionService::EFFECT_ENTERED_POOL, $effect);
        $this->assertSame('جاهز للتفعيل', $account->fresh()->service_status);
        $this->assertDatabaseHas('audit_events', ['action' => 'account.service_status_transitioned']);
    }

    public function test_an_alias_is_stored_in_its_canonical_spelling(): void
    {
        $account = $this->account('1002', 'فعال');

        $this->apply($this->admin(), $account, 'ايقاف مؤقت');

        $this->assertSame('إيقاف مؤقت', $account->fresh()->service_status, 'the hamza-less alias must canonicalise on write');
    }

    public function test_an_unknown_word_is_refused(): void
    {
        $account = $this->account('1003', 'فعال');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(ServiceStatusTransitionService::ERR_NOT_APPROVED);

        $this->apply($this->admin(), $account, 'معلق');
    }

    public function test_a_retired_status_is_refused_as_a_new_value(): void
    {
        $account = $this->account('1004', 'فعال');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(ServiceStatusTransitionService::ERR_NOT_APPROVED);

        $this->apply($this->admin(), $account, 'محجوز');
    }

    public function test_an_unchanged_legacy_value_still_tolerates_the_resend(): void
    {
        // The account form sends the whole record back; an operator editing a
        // note must not be blocked by a status they did not touch.
        $account = $this->account('1005', 'عطل كهربائي');

        $effect = $this->apply($this->admin(), $account, 'عطل كهربائي');

        $this->assertSame(ServiceStatusTransitionService::EFFECT_NONE, $effect);
        $this->assertSame('عطل كهربائي', $account->fresh()->service_status);
    }

    public function test_a_serial_bearing_account_cannot_claim_the_pool(): void
    {
        $account = $this->account('1006', ServiceStatus::NotYetActivated->value, serial: 'M1HT12345678');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(ServiceStatusTransitionService::ERR_SERIAL_PRESENT);

        $this->apply($this->admin(), $account, 'جاهز للتفعيل');
    }

    public function test_an_activated_account_cannot_claim_the_pool(): void
    {
        $account = $this->account('1007', 'فعال');
        $account->forceFill(['activated_at' => now()->subDay()])->saveQuietly();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(ServiceStatusTransitionService::ERR_ALREADY_ACTIVATED);

        $this->apply($this->admin(), $account, 'جاهز للتفعيل');
    }

    public function test_no_status_change_while_an_activation_job_holds_the_account(): void
    {
        $account = $this->account('1008', ServiceStatus::ReadyForActivation->value);
        $this->activeJob($account);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(ServiceStatusTransitionService::ERR_ACTIVE_JOB);

        $this->apply($this->admin(), $account, 'إيقاف مؤقت');
    }

    public function test_leaving_the_pool_is_free_when_nothing_holds_the_account(): void
    {
        $account = $this->account('1009', ServiceStatus::ReadyForActivation->value);

        $effect = $this->apply($this->admin(), $account, 'إيقاف مؤقت');

        $this->assertSame(ServiceStatusTransitionService::EFFECT_LEFT_POOL, $effect);
        $this->assertSame('إيقاف مؤقت', $account->fresh()->service_status);
    }

    public function test_no_queue_columns_move_any_more(): void
    {
        // The sabotage control for the whole retirement: entering the pool
        // must not touch the V1 allocation machinery. Only service_status
        // changes.
        $account = $this->account('1010', ServiceStatus::LEGACY_INACTIVE);
        $before = $account->only(['allocation_status', 'allocation_order', 'inventory_service_status', 'reserved_at']);

        $this->apply($this->admin(), $account, 'جاهز للتفعيل');

        $this->assertSame(
            $before,
            $account->fresh()->only(['allocation_status', 'allocation_order', 'inventory_service_status', 'reserved_at']),
            'a V1 allocation column moved during a V2 transition',
        );
    }

    // ---- the read-only twin -----------------------------------------------------

    public function test_blockers_for_agrees_with_apply_across_the_matrix(): void
    {
        $service = app(ServiceStatusTransitionService::class);
        $actor = $this->admin();

        $rows = [
            ['1020', ServiceStatus::LEGACY_INACTIVE, null, 'جاهز للتفعيل'],
            ['1021', ServiceStatus::NotYetActivated->value, 'M1HT00000021', 'جاهز للتفعيل'],
            ['1022', 'فعال', null, 'محجوز'],
            ['1023', ServiceStatus::ReadyForActivation->value, null, 'فعال'],
            ['1024', 'عطل كهربائي', null, 'عطل كهربائي'],
        ];

        foreach ($rows as [$number, $status, $serial, $requested]) {
            $account = $this->account($number, $status, serial: $serial);
            $predicted = $service->blockersFor($account, $requested);

            $refused = null;
            try {
                $this->apply($actor, $account->fresh(), $requested);
            } catch (InvalidArgumentException $e) {
                $refused = $e->getMessage();
            }

            $this->assertSame(
                $predicted === [] ? null : $predicted[0],
                $refused,
                "preview and apply disagreed about {$number} → {$requested}",
            );
        }
    }

    // ---- helpers ----------------------------------------------------------------

    private function apply(User $actor, StarlinkAccount $account, ?string $status): string
    {
        return DB::transaction(fn (): string => app(ServiceStatusTransitionService::class)->applyLocked(
            $actor,
            StarlinkAccount::query()->lockForUpdate()->findOrFail($account->id),
            $status,
        ));
    }

    private function account(string $number, ?string $status, ?string $serial = null): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'device_type' => DeviceType::Standard->value,
            'service_status' => $status,
            'serial_number' => $serial,
        ])->saveQuietly();

        return $account->fresh();
    }

    private function activeJob(StarlinkAccount $account): void
    {
        $classification = Classification::query()->firstOrCreate(['name' => 'شركة الشام']);
        $submission = IntakeSubmission::create([
            'reference' => 'REQ'.substr(md5($account->account_number), 0, 5),
            'command' => 'new_activation',
            'identifier_type' => 'serial', 'identifier_value' => sprintf('4PBA%08d', $account->id),
            'holder_name' => 'عميل', 'device_type' => 'standard',
            'sender_telegram_id' => '500', 'classification_id' => $classification->id,
            'status' => 'pending', 'approval_status' => 'approved', 'package' => '100gb',
        ]);
        IntakeActivationJob::create([
            'submission_id' => $submission->id, 'attempt_number' => 1,
            'starlink_account_id' => $account->id, 'classification_id' => $classification->id,
            'classification_name_snapshot' => 'شركة الشام', 'device_type' => DeviceType::Standard,
            'package' => '100gb', 'identifier_type' => 'serial',
            'identifier_value' => sprintf('4PBA%08d', $account->id),
            'customer_name' => 'عميل', 'entity' => 'الفرع', 'distribution_place' => 'المستودع',
            'status' => ActivationStatus::Pending,
        ]);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
    }
}
