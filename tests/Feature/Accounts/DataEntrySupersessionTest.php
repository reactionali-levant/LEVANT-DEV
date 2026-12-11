<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\ActivationDataEntryTask as Task;
use App\Modules\Accounts\Models\ProviderSyncRun;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\StarlinkOperationEvent;
use App\Modules\Accounts\Services\ActivationDataEntry\ActivationDataEntryService;
use App\Modules\Accounts\Services\ProviderSync\ProviderSnapshot;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncMode;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncResult;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Lifecycle\CompletedRequest;
use App\Modules\StarlinkIntake\Services\Lifecycle\DataEntryNotifier;
use App\Modules\StarlinkIntake\Services\Lifecycle\RequestLifecycleEffect;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Platform\Audit\AuditEvent;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\Feature\Concerns\SyncsProviderSnapshots;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\TestCase;

/**
 * A lifecycle follow-up a newer Starlink reading made stale is SUPERSEDED —
 * and only that.
 *
 *   stop / temporary stop + a clean live sync reading «فعال»       → superseded
 *   reactivation          + a clean live sync reading «إيقاف مؤقت»  → superseded
 *   a reading that MATCHES                                          → pending (Data Entry's workbook)
 *   a new activation's item                                         → never superseded; the bridge completes it
 *   a failed, conflicting, partial, Standby or shadow sync          → nothing inferred
 *
 * Fixture: account 1300, the sync reading the line at 09:00 (test clock
 * 10:00), follow-ups filed at 07:00 unless a test is about their age.
 */
final class DataEntrySupersessionTest extends TestCase
{
    use EnrolsTwoFactor;
    use RefreshDatabase;
    use SyncsProviderSnapshots;

    private const BLOCK = <<<'TXT'
        === START ===
        ACCOUNT_ID: ACC-DF-14897372-36983-66
        ACCOUNT_NAME: JAMEEL ALKURDI 1300
        DEVICE_KIT: KIT4059010954MQ
        DEVICE_SN: 4PBA059189104K8
        DEVICE_UT: ut21401101-03128002-9996f08d
        FINANCIAL_STATUS: التجوال - غير محدود - 95 EUR
        STATUS: فعال
        DUE_DATE: 28/8/2026
        BILLING: bg.28.03
        KUNYA: ahmadsyria1300
        === END ===
        TXT;

    private User $actor;

    private StarlinkAccount $account;

    private FakeIntakeTelegramClient $telegram;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2026-09-20 10:00:00');
        $this->actor = User::factory()->admin()->create(['name' => 'المزامِن']);
        $this->bindFakeSyncAccess();
        $this->telegram = new FakeIntakeTelegramClient;
        $this->app->instance(IntakeTelegramClient::class, $this->telegram);
        $this->account = $this->account('1300');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    // ---- 42–43: a contradicting reading supersedes -------------------------------------

    public function test_a_stop_s_follow_up_is_superseded_when_starlink_reads_the_line_active(): void
    {
        foreach (['device_stop', 'device_temporary_stop'] as $operation) {
            $task = $this->followUp($operation);

            $result = $this->sync($this->actor, $this->snapshot(['correlation_id' => $correlation = (string) Str::uuid()]));

            $task->refresh();
            $this->assertSame(Task::STATUS_SUPERSEDED, $task->status, $operation);
            $this->assertSame(Task::SUPERSEDED_PROVIDER_ACTIVE, $task->superseded_reason);
            $this->assertNotNull($task->superseded_at);
            $this->assertSame((int) $this->actor->id, (int) $task->superseded_by_user_id);
            $run = ProviderSyncRun::query()->latest('id')->firstOrFail();
            $this->assertSame((int) $run->id, (int) $task->superseded_by_sync_run_id);
            $this->assertSame($correlation, $task->superseded_correlation_id);
            $this->assertNull($task->completed_at, 'superseded is not completed');
            $this->assertSame(ProviderSyncResult::TASK_NONE, $result->task);

            // 52: the audit names the run.
            $audit = AuditEvent::where('action', 'activation.data_entry.superseded')->latest('id')->firstOrFail();
            $this->assertSame((int) $task->id, (int) $audit->metadata['activation_data_entry_task_id']);
            $this->assertSame((int) $run->id, (int) $audit->metadata['provider_sync_run_id']);
            $this->assertSame($operation, $audit->metadata['operation']);
        }
    }

    /**
     * Was: read SUSPENDED. A suspension now writes no status (owner,
     * 2026-11-15) — it is Starlink's own hold, no stop anybody made — so the
     * contradiction a reactivation's item gives way to is a line read paused
     * or ended; the next test keeps the suspension's own boundary.
     */
    public function test_a_reactivation_s_follow_up_is_superseded_when_starlink_reads_the_line_stopped(): void
    {
        $task = $this->followUp('stopped_device_reactivation');

        $this->sync($this->actor, $this->stoppedSnapshot());

        $this->assertSame(Task::STATUS_SUPERSEDED, $task->fresh()->status);
        $this->assertSame(Task::SUPERSEDED_PROVIDER_SUSPENDED, $task->fresh()->superseded_reason);
    }

    /**
     * A line Starlink suspended on its own — a billing hold, or a reason
     * LEVANT could not confirm — is not read as stopped: the reading has no
     * status, and a reading without one infers nothing.
     */
    public function test_a_suspension_supersedes_no_reactivation_follow_up(): void
    {
        $task = $this->followUp('stopped_device_reactivation');

        foreach ([[], ['suspensions' => ['categories' => [1], 'read_error' => null]]] as $section) {
            $this->sync($this->actor, $this->suspendedSnapshot($section));
            $this->assertSame(Task::STATUS_PENDING, $task->fresh()->status);
        }
        $this->assertSame(0, AuditEvent::where('action', 'activation.data_entry.superseded')->count());
    }

    // ---- 44: a matching reading leaves the workbook's work pending ----------------------

    /**
     * Was: any clean live sync closed the newest pending item, whatever its
     * operation. A sync never touches the Excel workbook, so a reading that
     * matches a stop proves LEVANT right and the workbook nothing: the item
     * stays Data Entry's.
     */
    public function test_a_reading_that_matches_leaves_the_follow_up_pending_for_data_entry(): void
    {
        $stop = $this->followUp('device_stop');
        $result = $this->sync($this->actor, $this->stoppedSnapshot());
        $this->assertSame(Task::STATUS_PENDING, $stop->fresh()->status);
        $this->assertSame(ProviderSyncResult::TASK_LEFT_PENDING, $result->task);

        $stop->forceFill(['status' => Task::STATUS_COMPLETED, 'completed_at' => now()])->save();
        $reactivation = $this->followUp('stopped_device_reactivation');
        $this->sync($this->actor, $this->snapshot());
        $this->assertSame(Task::STATUS_PENDING, $reactivation->fresh()->status);
        $this->assertSame(0, AuditEvent::where('action', 'activation.data_entry.superseded')->count());
    }

    // ---- 50: a new activation's item is the bridge's ---------------------------------------

    public function test_a_new_activation_s_item_is_never_superseded_and_a_clean_sync_still_completes_it(): void
    {
        $activation = $this->followUp('new_activation');
        $stop = $this->followUp('device_stop');

        $result = $this->sync($this->actor, $this->snapshot());

        $this->assertSame(Task::STATUS_COMPLETED, $activation->fresh()->status, 'the provider-details bridge');
        $this->assertSame(ProviderSyncResult::TASK_COMPLETED, $result->task);
        $this->assertSame(Task::STATUS_SUPERSEDED, $stop->fresh()->status);

        $suspendedActivation = $this->followUp('new_activation');
        $this->sync($this->actor, $this->stoppedSnapshot());
        $this->assertSame(Task::STATUS_COMPLETED, $suspendedActivation->fresh()->status, 'never superseded, whatever the line reads');
    }

    // ---- 45–46: no inference from a sync that cannot bear it -----------------------------

    public function test_a_failed_or_conflicting_sync_supersedes_nothing(): void
    {
        $task = $this->followUp('device_stop');
        $this->account('1301', ['serial_number' => self::SERIAL]);

        $this->sync($this->actor, $this->snapshot());

        $this->assertSame(Task::STATUS_PENDING, $task->fresh()->status);
    }

    public function test_a_partial_snapshot_supersedes_nothing(): void
    {
        $task = $this->followUp('device_stop');

        // The line's state could not be read: no status is written, nothing inferred.
        $this->sync($this->actor, $this->snapshot(['service_line' => ['subscription' => [
            'product_id' => self::UNLIMITED, 'product_description' => 'Roam - Unlimited',
            'active' => null, 'is_suspended' => null, 'is_paused' => null,
        ]]]));
        $this->assertSame(Task::STATUS_PENDING, $task->fresh()->status);

        // A line in Standby carries no status either.
        $this->sync($this->actor, $this->snapshot(['service_line' => ['subscription' => [
            'product_id' => 'cy-standby-mode', 'product_description' => 'Standby',
            'active' => true, 'is_suspended' => false, 'is_paused' => false, 'is_standby' => true, 'is_standby_pending' => false,
        ]]]));
        $this->assertSame(Task::STATUS_PENDING, $task->fresh()->status);

        // Shadow changes nothing.
        $this->sync($this->actor, $this->snapshot(), ProviderSyncMode::SHADOW);
        $this->assertSame(Task::STATUS_PENDING, $task->fresh()->status);

        // The control: a clean live reading of the same line does.
        $this->sync($this->actor, $this->snapshot());
        $this->assertSame(Task::STATUS_SUPERSEDED, $task->fresh()->status);
    }

    // ---- the guards: ordering, and a stop Starlink has not reached yet ---------------------

    public function test_a_reading_too_close_to_the_follow_up_supersedes_nothing(): void
    {
        // Filed at 08:30, read at 09:00: inside the grace, the Operator may
        // still be on their way to Starlink.
        $task = $this->followUp('device_stop', '2026-09-20 08:30:00');

        $this->sync($this->actor, $this->snapshot());

        $this->assertSame(Task::STATUS_PENDING, $task->fresh()->status);
    }

    public function test_a_client_cannot_claim_a_later_reading_than_levant_received(): void
    {
        $task = $this->followUp('device_stop', '2026-09-20 09:30:00');

        $this->sync($this->actor, $this->snapshot(['observed_at' => '2026-09-21T09:00:00Z']));

        $this->assertSame(Task::STATUS_PENDING, $task->fresh()->status, 'bounded by receipt at 10:00');
    }

    public function test_a_scheduled_pause_not_yet_in_effect_keeps_the_stop(): void
    {
        $task = $this->followUp('device_stop');
        $this->pause(isImmediate: false, effectiveAt: '2026-10-13T00:00:00Z', occurredAt: '2026-09-20 08:00:00');

        $this->sync($this->actor, $this->snapshot());
        $this->assertSame(Task::STATUS_PENDING, $task->fresh()->status, 'Starlink keeps the line active until the stop date');

        // The control: a later, immediate pause the line has since come back
        // from — the log is append-only, so the newer event decides.
        $this->pause(isImmediate: true, effectiveAt: '2026-09-20T08:30:00Z', occurredAt: '2026-09-20 08:30:00');
        $this->sync($this->actor, $this->snapshot());
        $this->assertSame(Task::STATUS_SUPERSEDED, $task->fresh()->status);
    }

    // ---- 47: the web queue and its history ---------------------------------------------------

    public function test_a_superseded_item_leaves_the_queue_and_reads_so_in_the_history(): void
    {
        $task = $this->followUp('device_stop');
        $this->sync($this->actor, $this->snapshot());
        $entry = $this->dataEntryPerson();

        $this->getJson('/api/accounts/activation-data-entry')->assertOk()->assertJsonCount(0, 'tasks');
        $row = $this->getJson('/api/accounts/activation-data-entry?status=completed')->assertOk()->json('tasks.0');

        $this->assertSame($task->id, $row['id']);
        $this->assertSame('superseded', $row['status']);
        $this->assertSame('provider_reports_active', $row['superseded']['reason']);
        $this->assertSame('المزامِن', $row['superseded']['by']);
        $this->assertSame(ProviderSyncRun::query()->sole()->client_operation_id, $row['superseded']['sync_operation_id']);
        $this->assertNotNull($row['superseded']['at']);
        $this->assertStringNotContainsString('SL-623000', json_encode($row), 'no provider payload');

        // 51 (in order): marking it done by hand now is refused, not recorded.
        $this->postJson("/api/accounts/activation-data-entry/{$task->id}/complete")
            ->assertStatus(409)->assertJsonPath('code', 'activation_data_entry_task_superseded');
        $this->assertSame(Task::STATUS_SUPERSEDED, $task->fresh()->status);
        $this->assertNull($task->fresh()->completed_by_user_id);
        $this->assertNotNull($entry);
    }

    /** 51, the other order: done by hand first, the sync finds nothing to supersede. */
    public function test_an_item_closed_by_hand_first_is_never_superseded(): void
    {
        $task = $this->followUp('device_stop');
        $entry = $this->dataEntryPerson();
        $this->postJson("/api/accounts/activation-data-entry/{$task->id}/complete")->assertOk();

        $this->sync($this->actor, $this->snapshot());

        $this->assertSame(Task::STATUS_COMPLETED, $task->fresh()->status);
        $this->assertSame((int) $entry->id, (int) $task->fresh()->completed_by_user_id);
        $this->assertNull($task->fresh()->superseded_at);
    }

    // ---- 48: a block written from the older reading is refused --------------------------------

    public function test_a_structured_block_for_a_superseded_item_writes_nothing(): void
    {
        $task = $this->followUp('device_stop');
        $this->sync($this->actor, $this->snapshot());
        $before = $this->account->fresh()->getAttributes();

        $result = app(ActivationDataEntryService::class)->apply($this->dataEntryPerson(), self::BLOCK);

        $this->assertSame(ActivationDataEntryService::RESULT_SUPERSEDED, $result['status']);
        $this->assertSame($before, $this->account->fresh()->getAttributes(), 'nothing on the account moved');
        $this->assertSame(Task::STATUS_SUPERSEDED, $task->fresh()->status);
        $this->assertSame(1, AuditEvent::where('action', 'activation.data_entry.superseded_refused')->count());
    }

    // ---- 49: no stale «استكمال بيانات» ----------------------------------------------------------

    public function test_a_superseded_item_s_notice_is_retired_and_none_is_sent_for_it(): void
    {
        (new IntakeBotSetting)->forceFill([
            'id' => IntakeBotSetting::SINGLETON_ID, 'activation_group_chat_id' => '-1001', 'data_entry_group_topic_id' => 30,
        ])->save();
        $task = $this->followUp('device_stop');
        $task->forceFill(['notice_chat_id' => '-1001', 'notice_message_id' => 4242])->saveQuietly();

        $this->sync($this->actor, $this->snapshot());

        $edit = $this->telegram->lastRendered('-1001');
        $this->assertNotNull($edit);
        $this->assertTrue($edit->isEdit());
        $this->assertStringContainsString('تم تجاوزه بسبب مزامنة أحدث من Starlink', $edit->text);
        $this->assertStringContainsString('1300', $edit->text);
    }

    /** A completion's notice whose item a sync superseded first is never sent. */
    public function test_no_notice_is_sent_for_an_item_no_longer_pending(): void
    {
        (new IntakeBotSetting)->forceFill([
            'id' => IntakeBotSetting::SINGLETON_ID, 'activation_group_chat_id' => '-1001', 'data_entry_group_topic_id' => 30,
        ])->save();
        $submission = IntakeSubmission::create([
            'reference' => 'REQD0001', 'command' => 'device_stop', 'identifier_type' => 'account_number',
            'identifier_value' => '1300', 'sender_telegram_id' => '500', 'priority' => 'normal', 'status' => 'done', 'approval_status' => 'not_required',
        ]);
        $task = $this->followUp('device_stop');
        $completed = new CompletedRequest($submission, $this->account, RequestLifecycleEffect::forCommand('device_stop'), $task, null, null);
        $task->forceFill(['status' => Task::STATUS_SUPERSEDED, 'superseded_at' => now(), 'superseded_reason' => Task::SUPERSEDED_PROVIDER_ACTIVE])->save();

        app(DataEntryNotifier::class)->notify($completed);
        $this->assertSame([], $this->telegram->renderedTexts('-1001'));

        // The control: a pending item's notice goes, and records where it landed.
        $pending = $this->followUp('device_stop');
        app(DataEntryNotifier::class)->notify(new CompletedRequest($submission, $this->account, RequestLifecycleEffect::forCommand('device_stop'), $pending, null, null));
        $this->assertStringContainsString('استكمال بيانات', (string) $this->telegram->lastRenderedText('-1001'));
        $this->assertSame('-1001', $pending->fresh()->notice_chat_id);
        $this->assertNotNull($pending->fresh()->notice_message_id);
    }

    // ---- helpers -------------------------------------------------------------------------------

    private function followUp(string $operation, string $createdAt = '2026-09-20 07:00:00'): Task
    {
        $task = new Task;
        $task->forceFill([
            'starlink_account_id' => $this->account->getKey(),
            'operation' => $operation,
            'status' => Task::STATUS_PENDING,
        ])->save();
        $task->forceFill(['created_at' => $createdAt])->saveQuietly();

        return $task->fresh();
    }

    /** Paused: a stop somebody made, read «إيقاف مؤقت». */
    private function stoppedSnapshot(): ProviderSnapshot
    {
        return $this->snapshot(['service_line' => ['subscription' => [
            'product_id' => self::UNLIMITED, 'product_description' => 'Roam - Unlimited',
            'active' => false, 'is_suspended' => false, 'is_paused' => true,
        ]]]);
    }

    /**
     * Suspended by Starlink, not paused: no status at all.
     *
     * @param  array<string,mixed>  $section  the `suspensions` section, if sent
     */
    private function suspendedSnapshot(array $section = []): ProviderSnapshot
    {
        return $this->snapshot(['service_line' => ['subscription' => [
            'product_id' => self::UNLIMITED, 'product_description' => 'Roam - Unlimited',
            'active' => false, 'is_suspended' => true, 'is_paused' => false,
        ]], ...$section]);
    }

    private function pause(bool $isImmediate, string $effectiveAt, string $occurredAt): StarlinkOperationEvent
    {
        $event = new StarlinkOperationEvent;
        $event->forceFill([
            'event_uuid' => (string) Str::uuid(),
            'operation' => StarlinkOperationEvent::OP_SERVICE_PAUSE,
            'source' => 'extension_action',
            'result' => StarlinkOperationEvent::RESULT_SUCCESS,
            'starlink_account_id' => $this->account->getKey(),
            'account_number' => '1300',
            'occurred_at' => $occurredAt,
            'occurred_at_source' => StarlinkOperationEvent::TIME_CLIENT,
            'details' => ['is_immediate' => $isImmediate, 'effective_at' => $effectiveAt],
        ])->save();

        return $event;
    }

    private function dataEntryPerson(): User
    {
        $user = User::query()->where('email', 'entry@example.test')->first();
        if ($user === null) {
            $user = User::factory()->create(['email' => 'entry@example.test']);
            $user->forceFill(['role' => User::ROLE_EMPLOYEE])->save();
            app(PlatformPermissionService::class)->bootstrapGrant($user->fresh(), PlatformPermissionService::ACTIVATION_DATA_ENTRY_MANAGE, new GrantExplicitPermissionCommand);
        }
        $user = $user->fresh();
        $this->signInVerified($user);
        $this->withSession(['2fa_verified_at' => time(), '2fa_fresh_at' => time()]);

        return $user;
    }
}
