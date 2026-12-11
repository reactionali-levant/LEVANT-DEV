<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkHelper;

use App\Models\User;
use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkIntake\Exceptions\SubmissionNotActionable;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeCompletionDraft;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePlanChangeExecution as Execution;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Lifecycle\DataEntryNotifier;
use App\Modules\StarlinkIntake\Services\Lifecycle\RequestCompletionService;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeDataEntryFollowUp;
use App\Modules\StarlinkIntake\Services\SubmissionStatusService;
use App\Platform\Auth\Services\PlatformPermissionService as P;
use App\Platform\Tokens\Services\PairingService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Platform\AccessControl\AccessControlTestCase;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;

/**
 * A «تغيير الباقة» owes Data Entry a follow-up when its Operator confirms
 * completion, as well as when Starlink verification arrives (2026-10-24).
 *
 * Both proofs count: the claimant's own report, and a later live sync under
 * the execution's correlation. One pending item per request, one Telegram
 * notice, whatever repeats. Manual completion is explicitly distinct from
 * provider proof; neither path borrows the account's mutable package, and
 * completing the request writes nothing to `service_status`.
 */
final class PlanChangeDataEntryTest extends AccessControlTestCase
{
    use InteractsWithIntakeTelegram;

    private const CLAIM = '/api/starlink/operations/plan-change/executions';

    private const CY_100 = 'cy-consumer-subscription-roam-100-0526';

    private const CY_UNLIMITED = 'cy-consumer-subscription-mini-mobile-regional-increased-0526';

    private const DATA_ENTRY_CHAT = '-1009001';

    private const DATA_ENTRY_TOPIC = 94;

    private User $employee;

    private IntakeSubmission $request;

    private FakeIntakeTelegramClient $telegram;

    protected function setUp(): void
    {
        parent::setUp();

        RateLimiter::clear('starlink-ops:1');
        Cache::flush();
        config(['starlink_helper.provider_sync.mode' => 'live', 'starlink_helper.provider_sync.alerts' => false]);
        // These cases claim a real execution; the automated-write kill-switch is on.
        config()->set('accounts.automated_plan_change_enabled', true);

        $this->n1->forceFill(['financial_value_amount' => '65', 'service_status' => 'فعال'])->saveQuietly();
        $this->employee = $this->northEmployee();
        $this->request = $this->planChange(['reference' => 'PLN0101']);
        (new IntakeBotSetting)->forceFill([
            'id' => IntakeBotSetting::SINGLETON_ID,
            'activation_group_chat_id' => self::DATA_ENTRY_CHAT,
            'data_entry_group_topic_id' => self::DATA_ENTRY_TOPIC,
        ])->save();
        $this->telegram = $this->fakeIntakeTelegram();
    }

    // ---- provider verification remains independent of manual completion -----------------

    public function test_a_refused_unknown_or_unreported_change_queues_nothing(): void
    {
        // Granted, never reported.
        $this->claim($this->employee)->assertCreated();
        $this->assertSame(0, ActivationDataEntryTask::query()->count());

        // Refused: released, nothing changed on Starlink.
        $id = Execution::query()->sole()->public_id;
        $this->report($this->employee, $id, 'refused')->assertOk();
        $this->assertSame(0, ActivationDataEntryTask::query()->count());

        // Unknown: a write may have landed; nothing proved it.
        $id = $this->claim($this->employee)->assertCreated()->json('execution.id');
        $this->report($this->employee, $id, 'verification_unknown', ['http_status' => 504])->assertOk();
        $this->assertSame(0, ActivationDataEntryTask::query()->count());
        $this->assertSame([], $this->dataEntryNotices());
    }

    public function test_the_claimants_verified_report_queues_one_item_and_one_notice(): void
    {
        $id = $this->claim($this->employee)->assertCreated()->json('execution.id');

        $this->report($this->employee, $id, 'verified', ['http_status' => 200])->assertOk();

        $execution = Execution::query()->sole();
        $task = ActivationDataEntryTask::query()->sole();
        $this->assertSame(ActivationDataEntryTask::OPERATION_PLAN_CHANGE, $task->operation);
        $this->assertSame(ActivationDataEntryTask::STATUS_PENDING, $task->status);
        $this->assertSame((int) $this->request->id, (int) $task->submission_id);
        $this->assertSame((int) $this->n1->id, (int) $task->starlink_account_id);
        $this->assertSame((int) $execution->id, (int) $task->plan_change_execution_id);
        $this->assertNull($task->activation_job_id);

        $notices = $this->dataEntryNotices();
        $this->assertCount(1, $notices);
        foreach (['العملية: تغيير الباقة', 'رقم الحساب: 101', 'رقم الطلب: PLN0101', 'الباقة: باقة 100 GB ← الباقة المفتوحة'] as $line) {
            $this->assertStringContainsString($line, $notices[0]);
        }
        foreach (['65', '130', 'cy-consumer', '$', 'شركة الشمال', 'فرع الشمال'] as $absent) {
            $this->assertStringNotContainsString($absent, $notices[0]);
        }
        $this->assertSame(self::DATA_ENTRY_CHAT, $task->fresh()->notice_chat_id);
        $this->assertNotNull($task->fresh()->notice_message_id);

        // A plan change moves the package; nothing pretends it changed the service.
        $this->assertSame('فعال', $this->n1->fresh()->service_status);
    }

    public function test_a_repeated_verified_report_adds_no_item_and_no_notice(): void
    {
        $id = $this->claim($this->employee)->assertCreated()->json('execution.id');
        $this->report($this->employee, $id, 'verified')->assertOk();
        $this->report($this->employee, $id, 'verified')->assertOk();
        $this->report($this->employee, $id, 'verification_unknown')->assertOk();

        $this->assertSame(1, ActivationDataEntryTask::query()->count());
        $this->assertCount(1, $this->dataEntryNotices());
    }

    public function test_an_unknown_result_a_later_report_proves_queues_once(): void
    {
        $id = $this->claim($this->employee)->assertCreated()->json('execution.id');
        $this->report($this->employee, $id, 'verification_unknown')->assertOk();
        $this->assertSame(0, ActivationDataEntryTask::query()->count());

        $this->report($this->employee, $id, 'verified')->assertOk();

        $this->assertSame(1, ActivationDataEntryTask::query()->where('operation', 'plan_change')->count());
        $this->assertCount(1, $this->dataEntryNotices());
    }

    public function test_a_live_sync_that_proves_the_change_queues_once_and_a_second_sync_adds_nothing(): void
    {
        $response = $this->claim($this->employee)->assertCreated();
        $correlation = $response->json('execution.correlation_id');
        $this->report($this->employee, $response->json('execution.id'), 'verification_unknown')->assertOk();

        // A sync reading the OLD package proves nothing and queues nothing.
        $this->sync($this->employee, self::CY_100, $correlation)->assertOk();
        $this->assertSame(0, ActivationDataEntryTask::query()->count());

        $this->sync($this->employee, self::CY_UNLIMITED, $correlation)->assertOk();
        $this->assertSame('provider_sync', Execution::query()->sole()->verified_via);
        $task = ActivationDataEntryTask::query()->sole();
        $this->assertSame(ActivationDataEntryTask::OPERATION_PLAN_CHANGE, $task->operation);
        $this->assertSame((int) Execution::query()->sole()->id, (int) $task->plan_change_execution_id);
        $this->assertCount(1, $this->dataEntryNotices());

        // The same proof again, and a late report: still one of each.
        $this->sync($this->employee, self::CY_UNLIMITED, $correlation)->assertOk();
        $this->report($this->employee, $response->json('execution.id'), 'verified')->assertOk();
        $this->assertSame(1, ActivationDataEntryTask::query()->count());
        $this->assertCount(1, $this->dataEntryNotices());
    }

    /**
     * The reported defect: done, no execution and no work item. The Operator's
     * confirmed completion now owes follow-up without inventing provider proof.
     */
    public function test_completing_an_unverified_plan_change_queues_manual_follow_up(): void
    {
        $operator = $this->owningOperator();
        $before = $this->n1->fresh()->getAttributes();

        $this->assertNotNull(app(RequestCompletionService::class)->complete($operator, $this->request->fresh(), IntakeSubmission::STATUS_DONE));

        $this->assertSame(IntakeSubmission::STATUS_DONE, $this->request->fresh()->status);
        $task = ActivationDataEntryTask::query()->sole();
        $this->assertSame(ActivationDataEntryTask::OPERATION_PLAN_CHANGE, $task->operation);
        $this->assertSame(ActivationDataEntryTask::STATUS_PENDING, $task->status);
        $this->assertSame((int) $this->request->id, (int) $task->submission_id);
        $this->assertSame((int) $this->n1->id, (int) $task->starlink_account_id);
        $this->assertNull($task->activation_job_id);
        $this->assertNull($task->plan_change_execution_id);
        $snapshot = $task->plan_change_completion;
        $this->assertSame('manual_completion', $snapshot['source']);
        $this->assertSame(0, $snapshot['command_revision']);
        $this->assertSame('101', $snapshot['account_number']);
        $this->assertSame('PLN0101', $snapshot['submission_reference']);
        $this->assertSame('100gb', $snapshot['current_package']);
        $this->assertSame('unlimited', $snapshot['target_package']);
        $this->assertSame((int) $operator->user_id, $snapshot['completed_by_user_id']);
        $this->assertTrue(CarbonImmutable::parse($snapshot['completed_at'])->equalTo($this->request->fresh()->status_updated_at));

        $notices = $this->dataEntryNotices();
        $this->assertCount(1, $notices);
        foreach (['العملية: تغيير الباقة', 'رقم الحساب: 101', 'رقم الطلب: PLN0101', 'الباقة: باقة 100 GB ← الباقة المفتوحة', 'بإنهاء يدوي للطلب'] as $line) {
            $this->assertStringContainsString($line, $notices[0]);
        }
        foreach (['مؤكَّد من Starlink', 'مؤكّد من Starlink', 'مؤكَّد من Starlink', 'cy-consumer', 'شركة الشمال', 'فرع الشمال', '$'] as $absent) {
            $this->assertStringNotContainsString($absent, $notices[0]);
        }
        $this->assertSame(self::DATA_ENTRY_CHAT, $task->fresh()->notice_chat_id);
        $this->assertNotNull($task->fresh()->notice_message_id);
        $this->assertSame(0, Execution::query()->count(), 'manual completion invented a provider execution');
        $after = $this->n1->fresh()->getAttributes();
        foreach (['package', 'manual_package_confirmed_at', 'updated_at'] as $field) {
            unset($before[$field], $after[$field]);
        }
        $this->assertSame($before, $after, 'manual completion changed unrelated account fields');
        $this->assertSame('unlimited', $this->n1->fresh()->package);
        $this->assertNotNull($this->n1->fresh()->manual_package_confirmed_at);
    }

    public function test_the_web_done_action_also_queues_manual_follow_up(): void
    {
        $operator = $this->owningOperator();
        $this->login($operator->user);

        $this->postJson('/api/platform/requests/'.$this->request->id.'/assigned', ['status' => IntakeSubmission::STATUS_DONE])
            ->assertOk();

        $this->assertSame(IntakeSubmission::STATUS_DONE, $this->request->fresh()->status);
        $this->assertSame(1, ActivationDataEntryTask::query()->count());
        $this->assertCount(1, $this->dataEntryNotices());
        $this->assertSame(0, Execution::query()->count(), 'web completion invented a provider execution');
    }

    public function test_an_admin_status_completion_uses_the_same_manual_follow_up(): void
    {
        $administrator = $this->user(User::ROLE_ADMIN);
        $this->login($administrator);

        $this->patchJson('/api/platform/admin/intake/submissions/'.$this->request->id, ['status' => IntakeSubmission::STATUS_DONE])
            ->assertOk();

        $task = ActivationDataEntryTask::query()->sole();
        $this->assertSame((int) $administrator->id, $task->plan_change_completion['completed_by_user_id']);
        $this->assertNull($task->plan_change_execution_id);
        $this->assertSame(0, Execution::query()->count());
        $this->assertCount(1, $this->dataEntryNotices());
    }

    public function test_manual_completion_preserves_an_unknown_execution_and_later_verification_adds_nothing(): void
    {
        $id = $this->claim($this->employee)->assertCreated()->json('execution.id');
        $this->report($this->employee, $id, 'verification_unknown')->assertOk();
        $before = Execution::query()->sole()->getAttributes();
        $operator = $this->owningOperator();

        $this->assertNotNull(app(RequestCompletionService::class)->complete($operator, $this->request->fresh()));
        $task = ActivationDataEntryTask::query()->sole();
        $snapshot = $task->plan_change_completion;
        $this->assertSame($before, Execution::query()->sole()->getAttributes(), 'manual completion changed provider evidence or released the active claim');
        $this->assertNull($task->plan_change_execution_id);
        $this->assertCount(1, $this->dataEntryNotices());

        $this->report($this->employee, $id, 'verified')->assertOk();
        $this->sync($this->employee, self::CY_UNLIMITED, Execution::query()->sole()->correlation_id)->assertOk();

        $this->assertSame(Execution::STATE_VERIFIED, Execution::query()->sole()->state);
        $this->assertSame((int) $task->id, (int) ActivationDataEntryTask::query()->sole()->id);
        $this->assertSame($snapshot, $task->fresh()->plan_change_completion, 'verification rewrote the manual history');
        $this->assertNull($task->fresh()->plan_change_execution_id);
        $this->assertCount(1, $this->dataEntryNotices());
    }

    public function test_repeated_completion_and_note_edits_do_not_reopen_or_reannounce_manual_work(): void
    {
        $operator = $this->owningOperator();
        $service = app(RequestCompletionService::class);
        $this->assertNotNull($service->complete($operator, $this->request->fresh()));
        $task = ActivationDataEntryTask::query()->sole();
        $task->forceFill(['status' => ActivationDataEntryTask::STATUS_COMPLETED, 'completed_at' => now()])->save();
        $before = $task->fresh()->getAttributes();

        $this->assertNull($service->complete($operator, $this->request->fresh()));
        app(SubmissionStatusService::class)->change($operator->user, $this->request->fresh(), null, 'متابعة لاحقة', true);
        $administrator = $this->user(User::ROLE_ADMIN);
        app(SubmissionStatusService::class)->change($administrator, $this->request->fresh(), IntakeSubmission::STATUS_DONE, null, false);

        $this->assertSame($before, ActivationDataEntryTask::query()->sole()->getAttributes());
        $this->assertCount(1, $this->dataEntryNotices());
        $this->assertSame(0, Execution::query()->count());
    }

    public function test_an_unacknowledged_existing_task_is_not_retried_by_completion_or_later_verification(): void
    {
        $id = $this->claim($this->employee)->assertCreated()->json('execution.id');
        $this->report($this->employee, $id, 'verification_unknown')->assertOk();
        $operator = $this->owningOperator();
        $this->telegram->failSendsAsUncertain();
        $this->assertNotNull(app(RequestCompletionService::class)->complete($operator, $this->request->fresh()));
        $task = ActivationDataEntryTask::query()->sole();
        $this->assertNull($task->notice_message_id);
        $this->assertCount(1, $this->dataEntryNotices());
        $this->assertFalse($this->telegram->renderHistoryFor(self::DATA_ENTRY_CHAT)[0]->ok);

        $this->assertNull(app(RequestCompletionService::class)->complete($operator, $this->request->fresh()));
        $this->report($this->employee, $id, 'verified')->assertOk();

        $this->assertSame(1, ActivationDataEntryTask::query()->count());
        $this->assertNull($task->fresh()->notice_message_id);
        $this->assertCount(1, $this->dataEntryNotices(), 'an existing task with an unconfirmed notice was automatically replayed');
    }

    public function test_an_unexpected_notice_error_does_not_undo_or_replay_a_manual_completion(): void
    {
        $operator = $this->owningOperator();
        $attempts = 0;
        $this->telegram->throwOnSendWhen(function (string $chat) use (&$attempts): bool {
            if ($chat !== self::DATA_ENTRY_CHAT) {
                return false;
            }
            $attempts++;

            return true;
        }, new RuntimeException('unexpected notification transport error'));

        $this->assertNotNull(app(RequestCompletionService::class)->complete($operator, $this->request->fresh()));
        $this->assertSame(IntakeSubmission::STATUS_DONE, $this->request->fresh()->status);
        $task = ActivationDataEntryTask::query()->sole();
        $this->assertSame(ActivationDataEntryTask::STATUS_PENDING, $task->status);
        $this->assertNull($task->notice_message_id);
        $this->assertSame(1, $attempts);

        $this->assertNull(app(RequestCompletionService::class)->complete($operator, $this->request->fresh()));
        app(SubmissionStatusService::class)->change($this->user(User::ROLE_ADMIN), $this->request->fresh(), IntakeSubmission::STATUS_DONE, null, false);
        $this->assertSame(1, ActivationDataEntryTask::query()->count());
        $this->assertSame(1, $attempts);
    }

    public function test_noncompletion_actions_create_no_manual_follow_up(): void
    {
        $operator = $this->owningOperator();
        $statuses = app(SubmissionStatusService::class);
        $statuses->change($operator->user, $this->request->fresh(), null, 'قيد المتابعة', true);
        $statuses->change($operator->user, $this->request->fresh(), IntakeSubmission::STATUS_PENDING, null, false);

        $this->assertSame(IntakeSubmission::STATUS_PENDING, $this->request->fresh()->status);
        $this->assertSame(0, ActivationDataEntryTask::query()->count());
        $this->assertNotNull(app(RequestCompletionService::class)->complete($operator, $this->request->fresh(), IntakeSubmission::STATUS_NOT_DONE));
        $this->assertSame(IntakeSubmission::STATUS_NOT_DONE, $this->request->fresh()->status);
        $this->assertSame(0, ActivationDataEntryTask::query()->count());
        $this->assertSame([], $this->dataEntryNotices());
    }

    /** @return array<string,array{0:string}> */
    public static function revokedCompletionAuthority(): array
    {
        return [
            'disabled user' => ['disabled'],
            'inactive operator' => ['inactive'],
            'classification revoked' => ['classification'],
            'another owner' => ['ownership'],
        ];
    }

    #[DataProvider('revokedCompletionAuthority')]
    public function test_manual_follow_up_stays_behind_both_service_authorization_gates(string $revocation): void
    {
        $operator = $this->owningOperator();
        if ($revocation === 'disabled') {
            // Telegram already loaded this relation before waiting for an
            // account lock. Update another instance while ownership release
            // has not run, so neither the cached user nor a lost owner masks
            // whether completion rechecks the live user.
            $operator->load('user');
            DB::table('users')->where('id', $operator->user_id)->update(['disabled_at' => now()]);
            $this->assertNull($operator->user->disabled_at, 'the fixture did not retain the cached active user');
            $this->assertSame((int) $operator->id, (int) $this->request->fresh()->owner_operator_id);
        } elseif ($revocation === 'inactive') {
            $operator->forceFill(['is_active' => false])->save();
        } elseif ($revocation === 'classification') {
            $operator->assignedClassifications()->detach();
        } else {
            $otherUser = $this->user(User::ROLE_EMPLOYEE);
            $otherUser->forceFill(['telegram_chat_id' => '880201', 'telegram_linked_at' => now()])->save();
            $other = IntakeOperator::create(['user_id' => $otherUser->id, 'telegram_id' => '880201', 'is_active' => true]);
            $other->assignedClassifications()->sync([$this->north->id]);
            $this->request->forceFill(['owner_operator_id' => $other->id])->save();
        }

        $this->assertNull(app(RequestCompletionService::class)->complete($operator, $this->request->fresh()));
        try {
            app(SubmissionStatusService::class)->change($operator->user, $this->request->fresh(), IntakeSubmission::STATUS_DONE, null, false);
            $this->fail('a revoked actor completed the request through the direct status service');
        } catch (AuthorizationException) {
        }

        $this->assertSame(IntakeSubmission::STATUS_PENDING, $this->request->fresh()->status);
        $this->assertSame(0, ActivationDataEntryTask::query()->count());
        $this->assertSame(0, Execution::query()->count());
        $this->assertSame([], $this->dataEntryNotices());

        if ($revocation === 'disabled') {
            DB::table('users')->where('id', $operator->user_id)->update(['disabled_at' => null]);
            $this->assertNotNull(app(RequestCompletionService::class)->complete($operator->fresh(['user']), $this->request->fresh()));
            $this->assertSame(1, ActivationDataEntryTask::query()->count());
            $this->assertCount(1, $this->dataEntryNotices());
        }
    }

    public function test_a_cached_operator_cannot_borrow_a_rebound_users_completion_authority(): void
    {
        $operator = $this->owningOperator()->load('user');
        $originalUserId = (int) $operator->user_id;
        $replacement = $this->user(User::ROLE_EMPLOYEE);
        $replacement->forceFill(['telegram_chat_id' => '880202', 'telegram_linked_at' => now()])->save();
        DB::table('intake_operators')->where('id', $operator->id)->update([
            'user_id' => $replacement->id,
            'telegram_id' => '880202',
        ]);
        $this->assertSame($originalUserId, (int) $operator->user->id, 'the stale caller already became the replacement');

        $this->assertNull(app(RequestCompletionService::class)->complete($operator, $this->request->fresh()));
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $this->request->fresh()->status);
        $this->assertSame(0, ActivationDataEntryTask::query()->count());
        $this->assertSame([], $this->dataEntryNotices());

        // A fresh call by the actual current identity is still legitimate.
        $this->assertNotNull(app(RequestCompletionService::class)->complete($operator->fresh(['user']), $this->request->fresh()));
        $this->assertSame((int) $replacement->id, ActivationDataEntryTask::query()->sole()->plan_change_completion['completed_by_user_id']);
        $this->assertCount(1, $this->dataEntryNotices());
    }

    public function test_a_telegram_completion_loaded_before_chat_relinking_cannot_finish_from_the_old_chat(): void
    {
        $operator = $this->owningOperator()->load('user');
        (new IntakeCompletionDraft)->forceFill([
            'submission_id' => $this->request->id,
            'operator_telegram_id' => '880200',
            'target_status' => IntakeSubmission::STATUS_DONE,
        ])->save();
        DB::table('users')->where('id', $operator->user_id)->update(['telegram_chat_id' => '880203']);
        DB::table('intake_operators')->where('id', $operator->id)->update(['telegram_id' => '880203']);

        $this->assertNull(app(RequestCompletionService::class)->finish($operator, '880200', $this->request->fresh()));
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $this->request->fresh()->status);
        $this->assertSame(0, ActivationDataEntryTask::query()->count());
        $this->assertSame([], $this->dataEntryNotices());

        $this->assertNotNull(app(RequestCompletionService::class)->finish($operator->fresh(['user']), '880203', $this->request->fresh()));
        $this->assertSame(IntakeSubmission::STATUS_DONE, $this->request->fresh()->status);
        $this->assertSame(1, ActivationDataEntryTask::query()->count());
        $this->assertCount(1, $this->dataEntryNotices());
    }

    public function test_manual_follow_up_does_not_bypass_supervisor_approval(): void
    {
        $operator = $this->owningOperator();
        $this->request->forceFill(['approval_status' => IntakeSubmission::APPROVAL_PENDING])->save();

        $this->assertNull(app(RequestCompletionService::class)->complete($operator, $this->request->fresh()));
        try {
            app(SubmissionStatusService::class)->change($operator->user, $this->request->fresh(), IntakeSubmission::STATUS_DONE, null, false);
            $this->fail('an unapproved request was completed through the direct status service');
        } catch (SubmissionNotActionable) {
        }

        $this->assertSame(IntakeSubmission::STATUS_PENDING, $this->request->fresh()->status);
        $this->assertSame(0, ActivationDataEntryTask::query()->count());
        $this->assertSame([], $this->dataEntryNotices());
    }

    public function test_manual_work_and_its_notice_commit_together(): void
    {
        $operator = $this->owningOperator();

        DB::transaction(function () use ($operator): void {
            app(SubmissionStatusService::class)->change($operator->user, $this->request->fresh(), IntakeSubmission::STATUS_DONE, null, false);
            $this->assertSame(1, ActivationDataEntryTask::query()->count());
            $this->assertSame([], $this->dataEntryNotices(), 'the notice escaped before its transaction committed');
        });

        $this->assertCount(1, $this->dataEntryNotices());
    }

    public function test_a_rolled_back_manual_completion_leaves_no_task_or_notice(): void
    {
        $operator = $this->owningOperator();

        try {
            DB::transaction(function () use ($operator): void {
                app(SubmissionStatusService::class)->change($operator->user, $this->request->fresh(), IntakeSubmission::STATUS_DONE, null, false);
                $this->assertSame(1, ActivationDataEntryTask::query()->count());
                $this->assertSame([], $this->dataEntryNotices());
                throw new RuntimeException('force rollback after the completion was written');
            });
            $this->fail('the rollback fixture did not throw');
        } catch (RuntimeException $error) {
            $this->assertSame('force rollback after the completion was written', $error->getMessage());
        }

        $this->assertSame(IntakeSubmission::STATUS_PENDING, $this->request->fresh()->status);
        $this->assertSame(0, ActivationDataEntryTask::query()->count());
        $this->assertSame([], $this->dataEntryNotices());

        // A real completion afterwards still works; rollback did not retain a notice callback.
        app(SubmissionStatusService::class)->change($operator->user, $this->request->fresh(), IntakeSubmission::STATUS_DONE, null, false);
        $this->assertSame(1, ActivationDataEntryTask::query()->count());
        $this->assertCount(1, $this->dataEntryNotices());
    }

    /** @return array<string,array{0:string,1:bool}> */
    public static function unresolvedManualCompletions(): array
    {
        return [
            'operator missing account' => ['account', false],
            'admin missing account' => ['account', true],
            'operator invalid package pair' => ['pair', false],
            'admin invalid package pair' => ['pair', true],
        ];
    }

    #[DataProvider('unresolvedManualCompletions')]
    public function test_an_unresolvable_manual_follow_up_refuses_the_entire_web_completion(string $problem, bool $admin): void
    {
        $operator = $this->owningOperator();
        $this->request->forceFill($problem === 'account'
            ? ['identifier_value' => '999999']
            : ['payload' => ['current_package' => '100gb', 'target_package' => '100gb']])->save();
        $before = $this->n1->fresh()->getAttributes();
        $actor = $admin ? $this->user(User::ROLE_ADMIN) : $operator->user;
        $this->login($actor);

        $response = $admin
            ? $this->patchJson('/api/platform/admin/intake/submissions/'.$this->request->id, ['status' => IntakeSubmission::STATUS_DONE, 'note' => 'must roll back'])
            : $this->postJson('/api/platform/requests/'.$this->request->id.'/assigned', ['status' => IntakeSubmission::STATUS_DONE, 'note' => 'must roll back']);
        $response->assertStatus($problem === 'account' ? 404 : 422)
            ->assertJsonPath('code', $problem === 'account' ? 'account_not_matched' : 'validation_error');
        if ($admin || $problem === 'pair') {
            $this->assertMatchesRegularExpression('/[\x{0600}-\x{06FF}]/u', (string) $response->json('message'));
        }
        if ($problem === 'pair') {
            $response->assertJsonValidationErrors('status');
        }

        $this->assertSame(IntakeSubmission::STATUS_PENDING, $this->request->fresh()->status);
        $this->assertNull($this->request->fresh()->note);
        $this->assertSame(0, ActivationDataEntryTask::query()->count());
        $this->assertSame(0, Execution::query()->count());
        $this->assertSame([], $this->telegram->renderedTexts());
        $this->assertSame($before, $this->n1->fresh()->getAttributes());
    }

    /** @return array<string,array{0:bool}> */
    public static function manualCompletionWriters(): array
    {
        return ['completion service' => [false], 'status service' => [true]];
    }

    #[DataProvider('manualCompletionWriters')]
    public function test_a_revision_moved_between_account_and_request_reads_is_not_completed(bool $directStatus): void
    {
        $operator = $this->owningOperator();
        $interleaved = false;
        // Simulate the request changing after its account was selected but
        // before its locked authoritative read. The prepared identity must not
        // authorize a different revision, even when the account number stayed.
        DB::listen(function (QueryExecuted $query) use (&$interleaved): void {
            if ($interleaved || ! str_starts_with(strtolower(ltrim($query->sql)), 'select')
                || ! str_contains($query->sql, 'starlink_accounts') || ! in_array('101', $query->bindings, true)) {
                return;
            }
            $interleaved = true;
            DB::table('intake_submissions')->where('id', $this->request->id)->update(['command_revision' => 1]);
        });
        $complete = function () use ($operator, $directStatus): void {
            if ($directStatus) {
                app(SubmissionStatusService::class)->change($operator->user, $this->request->fresh(), IntakeSubmission::STATUS_DONE, null, false);
            } else {
                app(RequestCompletionService::class)->complete($operator, $this->request->fresh());
            }
        };

        try {
            $complete();
            $this->fail('a completion accepted a different revision than the account-preparation read');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('status', $error->errors());
        }
        $this->assertTrue($interleaved, 'the interleaving fixture never ran');
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $this->request->fresh()->status);
        $this->assertSame(0, ActivationDataEntryTask::query()->count());
        $this->assertSame([], $this->dataEntryNotices());

        // The now-stable request remains completable, with one follow-up.
        $complete();
        $this->assertSame(IntakeSubmission::STATUS_DONE, $this->request->fresh()->status);
        $this->assertSame(1, ActivationDataEntryTask::query()->count());
        $this->assertCount(1, $this->dataEntryNotices());
    }

    public function test_a_done_request_from_before_the_fix_is_not_backfilled_by_a_note_or_repeated_done(): void
    {
        $operator = $this->owningOperator();
        $this->request->forceFill(['status' => IntakeSubmission::STATUS_DONE])->save();
        $statuses = app(SubmissionStatusService::class);

        $statuses->change($operator->user, $this->request->fresh(), null, 'ملاحظة لاحقة', true);
        $statuses->change($this->user(User::ROLE_ADMIN), $this->request->fresh(), IntakeSubmission::STATUS_DONE, null, false);

        $this->assertSame(0, ActivationDataEntryTask::query()->count());
        $this->assertSame([], $this->dataEntryNotices(), 'ordinary edits silently replayed historical completed requests');
    }

    /** Verified, then finished by its Operator: still the one item and the one notice. */
    public function test_completing_a_verified_plan_change_adds_no_second_item(): void
    {
        $id = $this->claim($this->employee)->assertCreated()->json('execution.id');
        $this->report($this->employee, $id, 'verified')->assertOk();
        $operator = $this->owningOperator();

        $this->assertNotNull(app(RequestCompletionService::class)->complete($operator, $this->request->fresh(), IntakeSubmission::STATUS_DONE));

        $this->assertSame(IntakeSubmission::STATUS_DONE, $this->request->fresh()->status);
        $this->assertSame(1, ActivationDataEntryTask::query()->count());
        $this->assertCount(1, $this->dataEntryNotices());
        $this->assertSame('فعال', $this->n1->fresh()->service_status);
    }

    public function test_with_no_data_entry_topic_the_item_still_exists_and_nothing_is_posted_elsewhere(): void
    {
        Log::spy();
        IntakeBotSetting::query()->whereKey(IntakeBotSetting::SINGLETON_ID)->update(['data_entry_group_topic_id' => null]);
        $id = $this->claim($this->employee)->assertCreated()->json('execution.id');

        $this->report($this->employee, $id, 'verified')->assertOk();

        $this->assertSame(1, ActivationDataEntryTask::query()->count());
        $this->assertSame([], $this->telegram->renderedTexts(self::DATA_ENTRY_CHAT));
        // Said as a configuration fault, not as a failed delivery.
        Log::shouldHaveReceived('warning')->withArgs(fn (string $event, array $context): bool => $event === 'intake.data_entry.destination_unconfigured'
            && $context['operation'] === 'plan_change' && $context['has_topic'] === false)->once();
    }

    /**
     * An item the request already has is not announced again: only the call
     * that created the item sends its notice. (The shape a lost insert race
     * leaves: the item is there, written by the other transaction.)
     */
    public function test_a_request_that_already_has_its_item_is_not_announced_again(): void
    {
        $id = $this->claim($this->employee)->assertCreated()->json('execution.id');
        $existing = new ActivationDataEntryTask;
        $existing->forceFill([
            'submission_id' => $this->request->id,
            'plan_change_execution_id' => Execution::query()->where('public_id', $id)->value('id'),
            'operation' => ActivationDataEntryTask::OPERATION_PLAN_CHANGE,
            'starlink_account_id' => $this->n1->id,
            'status' => ActivationDataEntryTask::STATUS_PENDING,
        ])->save();

        $this->report($this->employee, $id, 'verified')->assertOk();

        $this->assertSame([(int) $existing->id], ActivationDataEntryTask::query()->pluck('id')->map(fn ($v): int => (int) $v)->all());
        $this->assertSame([], $this->dataEntryNotices());
    }

    /** The notifier itself never re-sends an announced item, nor one that left the queue. */
    public function test_the_notifier_sends_an_item_once_and_only_while_it_is_pending(): void
    {
        $id = $this->claim($this->employee)->assertCreated()->json('execution.id');
        $this->report($this->employee, $id, 'verified')->assertOk();
        $task = ActivationDataEntryTask::query()->sole();
        $this->assertCount(1, $this->dataEntryNotices());

        app(DataEntryNotifier::class)->notifyPlanChange((int) $task->id);
        $this->assertCount(1, $this->dataEntryNotices(), 'an announced item was announced again');

        $task->forceFill(['notice_chat_id' => null, 'notice_message_id' => null, 'status' => ActivationDataEntryTask::STATUS_COMPLETED])->save();
        app(DataEntryNotifier::class)->notifyPlanChange((int) $task->id);
        $this->assertCount(1, $this->dataEntryNotices(), 'an item no longer owed was announced');

        // The control: pending and never announced, it is sent.
        $task->forceFill(['status' => ActivationDataEntryTask::STATUS_PENDING])->save();
        app(DataEntryNotifier::class)->notifyPlanChange((int) $task->id);
        $this->assertCount(2, $this->dataEntryNotices());
    }

    /** The provider-proof entry point still refuses an unverified execution; manual completion is separate. */
    public function test_the_follow_up_refuses_an_unverified_change(): void
    {
        $id = $this->claim($this->employee)->assertCreated()->json('execution.id');
        $claimed = Execution::query()->where('public_id', $id)->sole();

        try {
            DB::transaction(fn () => app(PlanChangeDataEntryFollowUp::class)->queue($claimed));
            $this->fail('an unverified change was queued');
        } catch (LogicException) {
        }
        $this->assertSame(0, ActivationDataEntryTask::query()->count());

        // The control: verified, it is queued.
        $this->report($this->employee, $id, 'verified')->assertOk();
        $this->assertSame(1, ActivationDataEntryTask::query()->count());
    }

    // ---- the page ------------------------------------------------------------------------

    public function test_the_page_names_the_operation_and_the_verified_move_not_the_accounts_package(): void
    {
        $id = $this->claim($this->employee)->assertCreated()->json('execution.id');
        $this->report($this->employee, $id, 'verified')->assertOk();
        // The account's package moves on afterwards; the item still shows
        // the change Starlink proved.
        $this->n1->forceFill(['financial_value_amount' => '65', 'package' => '100gb'])->saveQuietly();

        $clerk = $this->user(User::ROLE_EMPLOYEE);
        $this->grantNamed($clerk, P::ACTIVATION_DATA_ENTRY_MANAGE);
        $this->login($clerk);
        $row = collect($this->getJson('/api/accounts/activation-data-entry')->assertOk()->json('tasks'))->sole();

        $this->assertSame('plan_change', $row['operation']);
        $this->assertSame('PLN0101', $row['reference']);
        $this->assertSame('101', $row['account']['number']);
        $this->assertSame(['current_package' => '100gb', 'target_package' => 'unlimited', 'source' => 'provider_verification'], $row['plan_change']);

        // «مكتمل» closes it like any other item.
        $this->postJson('/api/accounts/activation-data-entry/'.$row['id'].'/complete')->assertOk()->assertJsonPath('task.status', 'completed');
        $history = collect($this->getJson('/api/accounts/activation-data-entry?status=completed')->assertOk()->json('tasks'))->sole();
        $this->assertSame(['current_package' => '100gb', 'target_package' => 'unlimited', 'source' => 'provider_verification'], $history['plan_change']);
    }

    public function test_manual_history_and_delayed_notice_use_the_completion_snapshot(): void
    {
        $operator = $this->owningOperator();
        $this->request->forceFill([
            'note' => 'private customer completion note',
            'payload' => ['current_package' => '100gb', 'target_package' => 'unlimited', 'private' => 'do not copy this payload'],
        ])->save();
        IntakeBotSetting::query()->whereKey(IntakeBotSetting::SINGLETON_ID)->update(['data_entry_group_topic_id' => null]);
        $this->assertNotNull(app(RequestCompletionService::class)->complete($operator, $this->request->fresh()));
        $task = ActivationDataEntryTask::query()->sole();
        $snapshot = $task->plan_change_completion;
        $this->assertArrayNotHasKey('private', $snapshot);

        // The work describes what was completed then, even after mutable rows move on.
        $this->request->forceFill([
            'reference' => 'LATER0101',
            'command_revision' => 1,
            'payload' => ['current_package' => 'unlimited', 'target_package' => '100gb'],
        ])->save();
        $this->n1->forceFill(['account_number' => '109', 'financial_value_amount' => '130', 'package' => 'unlimited'])->saveQuietly();
        $clerk = $this->user(User::ROLE_EMPLOYEE);
        $this->grantNamed($clerk, P::ACTIVATION_DATA_ENTRY_MANAGE);
        $this->login($clerk);
        $row = collect($this->getJson('/api/accounts/activation-data-entry')->assertOk()->json('tasks'))->sole();
        $this->assertSame(['current_package' => '100gb', 'target_package' => 'unlimited', 'source' => 'manual_completion'], $row['plan_change']);
        $this->assertSame($snapshot, $task->fresh()->plan_change_completion);

        IntakeBotSetting::query()->whereKey(IntakeBotSetting::SINGLETON_ID)->update(['data_entry_group_topic_id' => self::DATA_ENTRY_TOPIC]);
        app(DataEntryNotifier::class)->notifyPlanChange((int) $task->id);
        $notice = $this->dataEntryNotices()[0];
        foreach (['رقم الحساب: 101', 'رقم الطلب: PLN0101', 'الباقة: باقة 100 GB ← الباقة المفتوحة', 'بإنهاء يدوي للطلب'] as $line) {
            $this->assertStringContainsString($line, $notice);
        }
        foreach (['109', 'LATER0101', 'private customer', 'do not copy', 'شركة الشمال', 'فرع الشمال'] as $absent) {
            $this->assertStringNotContainsString($absent, $notice);
        }

        $this->postJson('/api/accounts/activation-data-entry/'.$row['id'].'/complete')->assertOk()->assertJsonPath('task.status', 'completed');
        $history = collect($this->getJson('/api/accounts/activation-data-entry?status=completed')->assertOk()->json('tasks'))->sole();
        $this->assertSame($row['plan_change'], $history['plan_change']);
        $this->assertSame($snapshot, $task->fresh()->plan_change_completion);
    }

    public function test_every_other_items_plan_change_is_null(): void
    {
        $stop = new ActivationDataEntryTask;
        $stop->forceFill([
            'submission_id' => $this->planChange(['reference' => 'STP0101', 'command' => 'device_stop', 'payload' => []])->id,
            'operation' => 'device_stop',
            'starlink_account_id' => $this->n1->id,
            'status' => ActivationDataEntryTask::STATUS_PENDING,
        ])->save();

        $clerk = $this->user(User::ROLE_EMPLOYEE);
        $this->grantNamed($clerk, P::ACTIVATION_DATA_ENTRY_MANAGE);
        $this->login($clerk);
        $row = collect($this->getJson('/api/accounts/activation-data-entry')->assertOk()->json('tasks'))->sole();

        $this->assertSame('device_stop', $row['operation']);
        $this->assertNull($row['plan_change']);
    }

    // ---- helpers ---------------------------------------------------------------------------

    /** An Operator of the request's Classification who owns it. */
    private function owningOperator(): IntakeOperator
    {
        $operatorUser = $this->user(User::ROLE_EMPLOYEE);
        $operatorUser->forceFill(['telegram_chat_id' => '880200', 'telegram_linked_at' => now()])->save();
        $operator = IntakeOperator::create(['user_id' => $operatorUser->id, 'telegram_id' => '880200', 'is_active' => true]);
        $operator->assignedClassifications()->sync([$this->north->id]);
        $this->request->forceFill(['classification_id' => $this->north->id, 'owner_operator_id' => $operator->id])->save();

        return $operator->fresh();
    }

    /** @return list<string> */
    private function dataEntryNotices(): array
    {
        return array_values(array_map(
            static fn ($message): string => $message->text,
            array_filter(
                $this->telegram->renderHistoryFor(self::DATA_ENTRY_CHAT),
                static fn ($message): bool => $message->threadId === self::DATA_ENTRY_TOPIC && str_contains($message->text, 'تغيير الباقة'),
            ),
        ));
    }

    private function northEmployee(): User
    {
        $user = $this->user(User::ROLE_EMPLOYEE);
        $user->forceFill(['account_scope_mode' => 'restricted'])->save();
        (new UserScopeGrant)->forceFill(['user_id' => $user->id, 'classification_id' => $this->north->id, 'granted_at' => now()])->save();

        return $user->fresh();
    }

    /** @param array<string,mixed> $columns */
    private function planChange(array $columns): IntakeSubmission
    {
        return IntakeSubmission::create($columns + [
            'command' => 'plan_change',
            'identifier_type' => 'account_number',
            'identifier_value' => '101',
            'sender_telegram_id' => '880100',
            'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => IntakeSubmission::APPROVAL_APPROVED,
            'priority' => 'normal',
            'payload' => ['current_package' => '100gb', 'target_package' => 'unlimited'],
        ]);
    }

    private function claim(User $user): TestResponse
    {
        return $this->withToken($this->token($user))->postJson(self::CLAIM, [
            'alias_evidence' => [['source' => 'auth_user', 'email' => 'ahmadsyria101@shamstar.site']],
            'request_reference' => 'PLN0101',
            'command_revision' => 0,
            'current_package' => '100gb',
            'target_package' => 'unlimited',
            'current_product_id' => self::CY_100,
            'target_product_id' => self::CY_UNLIMITED,
            'service_line_id' => 'SL-101-1',
            'subscription_reference_id' => 'SUB-101-1',
        ]);
    }

    /** @param array<string,mixed>|null $details */
    private function report(User $user, string $id, string $outcome, ?array $details = null): TestResponse
    {
        return $this->withToken($this->token($user))->postJson(self::CLAIM.'/'.$id.'/result', array_filter(['outcome' => $outcome, 'details' => $details], static fn ($v) => $v !== null));
    }

    private function sync(User $user, string $productId, ?string $correlation): TestResponse
    {
        $payload = [
            'snapshot_version' => 1,
            'client_operation_id' => (string) Str::uuid(),
            'extension_version' => '0.10.5',
            'observed_at' => now()->toIso8601String(),
            'account' => ['provider_account_reference' => 'ACC-101-1', 'account_name' => 'NORTH', 'account_name_source' => 'provider_account'],
            'alias_evidence' => [['source' => 'auth_user', 'email' => 'ahmadsyria101@shamstar.site']],
            'service_line' => [
                'service_line_id' => 'SL-101-1', 'account_reference_id' => 'ACC-101-1', 'terminal_status' => 'selected',
                'terminal' => ['dish_serial_number' => '4PBA00000101', 'kit_number' => null, 'user_terminal_id' => null],
                'subscription' => ['product_id' => $productId, 'product_description' => 'Roam', 'subscription_reference_id' => 'SUB-101-1', 'active' => true, 'is_suspended' => false, 'is_paused' => false],
            ],
            'billing' => null,
            'billing_contacts' => null,
            'read_errors' => [],
        ] + ($correlation === null ? [] : ['correlation_id' => $correlation]);

        return $this->withToken($this->token($user))->postJson('/api/starlink/operations/provider-sync', $payload);
    }

    private function token(User $user): string
    {
        $this->app['auth']->forgetGuards();

        return $user->createToken('ops', [PairingService::OPERATIONS_ABILITY], now()->addDay())->plainTextToken;
    }
}
