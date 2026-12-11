<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\ExcelSync\ExcelAccountSyncService;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\WithdrawsGlobalAccountVisibility;
use Tests\TestCase;

/**
 * When an activation may hold a workbook row back — and when it may not.
 *
 * ## The defect this file was written for
 *
 * An account activated yesterday, through the ordinary Activation V2 flow. Today
 * Data Entry selects its row and syncs. The sync answered:
 *
 *     synced: 1     failed: 0     fields withheld because activation owns them: 1
 *
 * The account had no live job. It had a *finished* one, and `activated_at` set
 * permanently by that success — which the ownership rule read as "the workflow
 * holds this account", forever. Every account the estate ever activated was
 * quietly excluded from serial, status, name and hierarchy sync for the rest of
 * its life, and the operator was told the row synced.
 *
 * A completed activation is history. History does not own columns.
 *
 * ## The rule that replaced it
 *
 * A row is held only while an activation is genuinely in flight — an
 * `intake_activation_jobs` row whose status `isActive()`. That is the domain's
 * own definition, mirrored into `active_slot` by the model, so `activated`,
 * `failed` and `cancelled` release the account the moment they are written and
 * no status string is repeated here.
 *
 * ## And it refuses rather than half-writes
 *
 * The old behaviour stripped the owned columns and wrote the rest, reporting the
 * row as synced with a note. Under the authoritative-row contract that is the
 * dangerous answer: the operator declared the whole row true, and got a row that
 * is now half the workbook and half something else, counted as a success. A row
 * that collides with a live activation is refused whole — nothing mutates, and
 * the reason says why. Retrying once the job is terminal syncs everything.
 *
 * Both surfaces now ask the same question — `ActivationOwnedAccountFields::inFlight()`
 * — and differ only in what they do with the answer. Smart Import strips the
 * colliding columns and reports them, because a bulk file may be stale and may
 * carry thousands of rows nobody looked at; this one refuses the row whole,
 * because a synced Excel row is one row an operator is looking at as they press
 * the button. Smart Import used to ask a broader question that withheld from
 * any account with activation HISTORY; that froze accounts nobody was
 * activating, and the guard against reviving a live device lives in
 * `ServiceStatusTransitionService::poolBlockers()` instead.
 */
final class ExcelSyncActivationOwnershipTest extends TestCase
{
    use RefreshDatabase;
    use WithdrawsGlobalAccountVisibility;

    private const URL = '/api/accounts/excel-sync/rows';

    private Classification $classification;

    private Entity $entity;

    private DistributionPlace $place;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->entity = new Entity;
        $this->entity->forceFill(['classification_id' => $this->classification->id, 'name' => 'الجهة'])->save();
        $this->place = new DistributionPlace;
        $this->place->forceFill(['entity_id' => $this->entity->id, 'name' => 'المستودع'])->save();
    }

    // ---- 1. nothing in flight -------------------------------------------------

    public function test_an_account_with_no_activation_job_syncs_completely(): void
    {
        $account = $this->account('109');
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [$this->row('109')]])
            ->assertOk()
            ->assertJsonPath('synced', 1)
            ->assertJsonPath('failed', 0)
            ->assertJsonPath('results.0.status', 'synced');

        $fresh = $account->fresh();
        $this->assertSame('4PBA10000001', $fresh->serial_number);
        $this->assertSame('فعال', $fresh->service_status);
        $this->assertSame('اسم من الملف', $fresh->account_name);
    }

    // ---- 2. genuinely in flight: refuse the row whole --------------------------

    /** @return array<string,array{0:ActivationStatus}> */
    public static function activeStatuses(): array
    {
        return [
            'waiting for an account' => [ActivationStatus::WaitingForAccount],
            'pending with Billing' => [ActivationStatus::Pending],
            'awaiting a failure reason' => [ActivationStatus::AwaitingFailureReason],
            'dispatch failed, still open' => [ActivationStatus::DispatchFailed],
        ];
    }

    #[DataProvider('activeStatuses')]
    public function test_a_live_activation_refuses_the_whole_row(ActivationStatus $status): void
    {
        $account = $this->account('109');
        $before = $account->fresh()->toArray();
        $this->jobFor($account, $status);
        $this->asWorkbook($this->operator());

        $response = $this->postJson(self::URL, ['rows' => [$this->row('109')]])->assertOk();

        $response->assertJsonPath('synced', 0)
            ->assertJsonPath('failed', 1)
            ->assertJsonPath('results.0.status', 'failed')
            ->assertJsonPath('results.0.reason', 'activation_in_progress');

        // No partial mutation. The authoritative row either lands whole or does
        // not land — a column that slipped through would be the half-sync this
        // rule exists to stop.
        $after = $account->fresh()->toArray();
        foreach (['serial_number', 'service_status', 'account_name', 'kit_number', 'financial_status', 'entity_id'] as $column) {
            $this->assertSame($before[$column] ?? null, $after[$column] ?? null, "{$column} mutated under a live activation");
        }
    }

    public function test_a_live_activation_does_not_stop_a_row_it_has_no_claim_on(): void
    {
        /*
         * The control for the test above. A blanket refusal would pass that
         * assertion whether or not the collision check works, so this proves the
         * refusal is about the fields the row carries — not about the account
         * having a job at all.
         *
         * `financial_status` is nobody's but the operator's, live job or not.
         */
        $account = $this->account('109');
        $this->jobFor($account, ActivationStatus::Pending);
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [[
            'row' => 2,
            'account_number' => '109',
            'financial_status' => 'مدفوع',
        ]]])
            ->assertOk()
            ->assertJsonPath('synced', 1)
            ->assertJsonPath('results.0.status', 'synced');

        $this->assertSame('مدفوع', $account->fresh()->financial_status);
    }

    // ---- 3-5. terminal jobs release ------------------------------------------

    /** @return array<string,array{0:ActivationStatus}> */
    public static function terminalStatuses(): array
    {
        return [
            'activated yesterday — the reported defect' => [ActivationStatus::Activated],
            'failed' => [ActivationStatus::Failed],
            'cancelled' => [ActivationStatus::Cancelled],
        ];
    }

    #[DataProvider('terminalStatuses')]
    public function test_a_terminal_activation_releases_every_field(ActivationStatus $status): void
    {
        $account = $this->account('109');
        $this->jobFor($account, $status);

        // What a successful activation leaves behind, and what the old rule read
        // as ownership for the rest of the account's life.
        $account->forceFill([
            'activated_at' => now()->subDay(),
            'service_status' => ServiceStatus::Active->value,
            'serial_number' => '4PBA99999999',
        ])->saveQuietly();

        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [$this->row('109')]])
            ->assertOk()
            ->assertJsonPath('synced', 1)
            ->assertJsonPath('failed', 0)
            ->assertJsonPath('results.0.status', 'synced')
            // Nothing was held back, so nothing is reported as held back.
            ->assertJsonMissingPath('results.0.withheld');

        $fresh = $account->fresh();
        $this->assertSame('4PBA10000001', $fresh->serial_number, 'the serial did not synchronize');
        $this->assertSame('اسم من الملف', $fresh->account_name);
    }

    public function test_a_history_of_terminal_jobs_does_not_accumulate_into_a_hold(): void
    {
        // Retried activations are ordinary. Three finished attempts are three
        // history rows, not three claims.
        $account = $this->account('109');
        foreach ([ActivationStatus::Failed, ActivationStatus::Cancelled, ActivationStatus::Activated] as $i => $status) {
            $this->jobFor($account, $status, $i + 1);
        }
        $account->forceFill(['activated_at' => now()->subDays(3)])->saveQuietly();
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [$this->row('109')]])
            ->assertOk()
            ->assertJsonPath('synced', 1)
            ->assertJsonPath('results.0.status', 'synced');

        $this->assertSame('4PBA10000001', $account->fresh()->serial_number);
    }

    // ---- 6. history is kept, not deleted --------------------------------------

    public function test_releasing_ownership_does_not_cost_the_audit_trail(): void
    {
        /*
         * The obvious wrong fix: delete or blank the finished job so nothing
         * reads it as a hold. The job is the record that this account was
         * activated, for whom, by whom and when — releasing a column must not
         * cost that.
         */
        $account = $this->account('109');
        $this->jobFor($account, ActivationStatus::Activated);
        $account->forceFill(['activated_at' => now()->subDay()])->saveQuietly();
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [$this->row('109')]])->assertOk();

        $job = IntakeActivationJob::query()->where('starlink_account_id', $account->id)->first();
        $this->assertNotNull($job, 'the activation history was destroyed to release a field');
        $this->assertSame(ActivationStatus::Activated, $job->status);
        $this->assertNotNull($account->fresh()->activated_at, 'activated_at was cleared to dodge the ownership rule');
    }

    // ---- 7. the transition between the two states -----------------------------

    public function test_a_job_turning_terminal_turns_a_refusal_into_a_full_sync(): void
    {
        /*
         * The concurrency property stated as a sequence, which is the part that
         * can actually be asserted: the row is refused whole while the job is
         * live and syncs whole once it is not. There is no third outcome in
         * between — no state where some columns took and others did not — and
         * the refusal path throws inside the transaction, so a job that becomes
         * active mid-row takes every write back with it.
         */
        $account = $this->account('109');
        $this->jobFor($account, ActivationStatus::Pending);
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [$this->row('109')]])
            ->assertOk()
            ->assertJsonPath('results.0.reason', 'activation_in_progress');
        $this->assertNull($account->fresh()->serial_number, 'a refused row still wrote');

        IntakeActivationJob::query()
            ->where('starlink_account_id', $account->id)
            ->first()
            ->forceFill(['status' => ActivationStatus::Activated])
            ->save();

        $this->postJson(self::URL, ['rows' => [$this->row('109')]])
            ->assertOk()
            ->assertJsonPath('synced', 1)
            ->assertJsonPath('results.0.status', 'synced');

        $this->assertSame('4PBA10000001', $account->fresh()->serial_number);
    }

    // ---- helpers --------------------------------------------------------------

    /** @return array<string,mixed> */
    private function row(string $number): array
    {
        return [
            'row' => 2,
            'account_number' => $number,
            'serial_number' => '4PBA10000001',
            'service_status' => ServiceStatus::Active->value,
            'account_name' => 'اسم من الملف',
            'kit_number' => 'KIT-1',
        ];
    }

    private function account(string $number): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'device_type' => DeviceType::Standard->value,
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
        ])->saveQuietly();

        return $account->fresh();
    }

    private function jobFor(StarlinkAccount $account, ActivationStatus $status, int $attempt = 1): void
    {
        $submission = IntakeSubmission::create([
            'reference' => 'REQX'.$account->id.$attempt, 'command' => 'new_activation',
            'identifier_type' => 'serial', 'identifier_value' => 'M1HT8800000'.$attempt,
            'holder_name' => 'عميل', 'device_type' => 'standard', 'sender_telegram_id' => '500',
            'classification_id' => $this->classification->id,
            'status' => 'pending', 'approval_status' => 'approved', 'package' => '100gb',
        ]);

        IntakeActivationJob::create([
            'submission_id' => $submission->id, 'attempt_number' => $attempt,
            'starlink_account_id' => $account->id, 'classification_id' => $this->classification->id,
            'classification_name_snapshot' => 'شركة الشام', 'device_type' => DeviceType::Standard,
            'package' => '100gb', 'identifier_type' => 'serial', 'identifier_value' => 'M1HT8800000'.$attempt,
            'customer_name' => 'عميل', 'entity' => 'الجهة', 'distribution_place' => 'المستودع',
            'status' => $status,
        ]);
    }

    private function asWorkbook(User $user): void
    {
        $this->withToken(
            $user->createToken('excel-sync', [ExcelAccountSyncService::ABILITY], now()->addDay())->plainTextToken,
        );
    }

    private function operator(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id,
            'classification_id' => $this->classification->id,
            'granted_at' => now(),
        ])->save();

        // No notes grant: nothing in these fixtures writes `notes`, and adding
        // authority a test does not need is how a test stops proving the thing
        // it was written for.
        return $user->fresh();
    }
}
