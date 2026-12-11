<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\EntityPublicCodeService;
use App\Modules\Accounts\ValueObjects\InventoryServiceStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSubmissionConversionDecision;
use App\Modules\StarlinkIntake\Services\Approval\ApprovalCallback;
use App\Modules\StarlinkIntake\Services\IntakeApprovalService;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use App\Platform\Audit\AuditEvent;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * An approval decides the request the Supervisor was SHOWN.
 *
 * The defect: a Supervisor approved a stop, an Operator converted it to a
 * temporary stop, and the old stop card — `ap:ok:{id}`, no revision — approved
 * the temporary stop nobody had shown them. Every approval button now carries
 * `command_revision`, compared under the row lock; a mismatch changes nothing
 * and says the card is out of date rather than «ليس ضمن نطاق إشرافك».
 *
 * A revisionless button reads as revision 0 — the request as filed — which is
 * the Operator buttons' convention. Revision only grows, so it is honoured
 * exactly while the request has never been converted and refused from the
 * first conversion on.
 */
final class ApprovalCallbackRevisionTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private const SENDER = '790100';

    private const SUPERVISOR = '790200';

    private const OPERATOR = '790300';

    private Classification $classification;

    private Entity $entity;

    private DistributionPlace $place;

    private User $supervisorUser;

    private IntakePartySupervisor $supervisor;

    private FakeIntakeTelegramClient $telegram;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('starlink_intake.entity_bound.enabled', true);
        config()->set('starlink_intake.rate_limit.per_minute', 500);

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->entity = new Entity;
        $this->entity->forceFill(['classification_id' => $this->classification->id, 'name' => 'فرع الشمال'])->save();
        $this->place = new DistributionPlace;
        $this->place->forceFill(['entity_id' => $this->entity->id, 'name' => 'مدرسة الزهور'])->save();
        app(DistributionPlacePublicCodeService::class)->backfill(true);
        app(EntityPublicCodeService::class)->backfill(true);

        $account = StarlinkAccount::createWithNumber(['account_number' => '1300', 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => DeviceType::Standard,
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
            'allocation_status' => AllocationStatus::Activated,
            'service_status' => InventoryServiceStatus::ACTIVE,
            'inventory_service_status' => InventoryServiceStatus::ACTIVE,
            'activated_at' => now()->subDay(),
        ])->save();

        $sender = $this->platformUser(User::ROLE_SENDER, self::SENDER, ['entity_id' => $this->entity->id]);
        (new IntakeSender)->forceFill([
            'telegram_id' => self::SENDER,
            'label' => 'مرسل',
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'user_id' => $sender->id,
            'is_active' => true,
        ])->save();

        $this->supervisorUser = $this->platformUser(User::ROLE_CLASSIFICATION_SUPERVISOR, self::SUPERVISOR, ['classification_id' => $this->classification->id]);
        $this->supervisor = IntakePartySupervisor::create([
            'classification_id' => $this->classification->id,
            'name' => 'المشرف',
            'telegram_id' => self::SUPERVISOR,
            'is_active' => true,
        ]);
        $this->supervisor->forceFill(['user_id' => $this->supervisorUser->id])->save();

        $operatorUser = User::factory()->create(['telegram_chat_id' => self::OPERATOR]);
        $operator = IntakeOperator::create(['user_id' => $operatorUser->id, 'telegram_id' => self::OPERATOR, 'is_active' => true]);
        $operator->assignedClassifications()->sync([$this->classification->id]);

        $this->telegram = $this->fakeIntakeTelegram();
    }

    // ---- A–C, F: the card from before a conversion ------------------------------------

    public function test_the_old_stop_card_cannot_approve_the_temporary_stop_it_became(): void
    {
        [$submission, $oldApprove] = $this->stopApprovedThenConvertedToTemporaryStop();

        $this->press($oldApprove);

        $fresh = $submission->fresh();
        $this->assertSame('device_temporary_stop', $fresh->command);
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $fresh->approval_status, 'an old card approved a command nobody was shown');
        $this->assertNull($fresh->approved_by_supervisor_id);
        $this->assertStale();
        $this->assertStaleAudited($submission);
    }

    public function test_the_new_card_approves_the_temporary_stop(): void
    {
        [$submission] = $this->stopApprovedThenConvertedToTemporaryStop();

        $newApprove = $this->newestCard(ApprovalCallback::APPROVE, $submission);
        $this->assertSame('ap:ok:'.$submission->id.':1', $newApprove);
        $this->press($newApprove);

        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $submission->fresh()->approval_status);
        $this->assertSame($this->supervisor->id, $submission->fresh()->approved_by_supervisor_id);
    }

    public function test_the_old_reject_button_cannot_reject_the_converted_request(): void
    {
        [$submission, , $oldReject] = $this->stopApprovedThenConvertedToTemporaryStop();

        $this->press($oldReject);

        $fresh = $submission->fresh();
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $fresh->approval_status);
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $fresh->status);
        $this->assertNull($fresh->rejected_by_supervisor_id);
        $this->assertNull(IntakeConversation::query()->where('telegram_id', self::SUPERVISOR)->first(), 'a rejection-reason prompt opened for a stale press');
        $this->assertStale();
    }

    public function test_a_revisionless_card_cannot_decide_a_converted_request(): void
    {
        [$submission] = $this->stopApprovedThenConvertedToTemporaryStop();

        $this->press('ap:ok:'.$submission->id);
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
        $this->assertStale();

        $this->press('ap:no:'.$submission->id);
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
        $this->assertStale();
    }

    public function test_a_revisionless_card_still_decides_a_request_that_was_never_converted(): void
    {
        // The control for the test above: revision 0 is the request as filed,
        // so a card drawn before this release describes exactly what it
        // approves. Refusing it would strand every card already in a chat.
        $submission = $this->fileStop();

        $this->press('ap:ok:'.$submission->id);

        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $submission->fresh()->approval_status);
    }

    // ---- E: pressing the current card twice -------------------------------------------

    public function test_a_second_press_of_the_current_card_is_already_handled(): void
    {
        $submission = $this->fileStop();
        $card = $this->newestCard(ApprovalCallback::APPROVE, $submission);

        $this->press($card);
        $approvedAt = $submission->fresh()->approved_at;
        $this->press($card);

        $this->assertSame(app(IntakeMessageCatalog::class)->approvalAlreadyHandled(), $this->telegram->lastCallbackAcknowledgement()['text'] ?? null);
        $this->assertEquals($approvedAt, $submission->fresh()->approved_at);
    }

    // ---- D: the package step ----------------------------------------------------------

    public function test_a_stale_card_is_refused_before_the_package_keyboard_is_drawn(): void
    {
        $submission = $this->pendingNewActivation(revision: 1);

        $this->press('ap:ok:'.$submission->id.':0');

        $this->assertStale();
        foreach ($this->telegram->renderHistoryFor(self::SUPERVISOR) as $message) {
            foreach ($message->callbackData() as $callback) {
                $this->assertStringStartsNotWith('apkg:', $callback, 'a package keyboard was drawn from a stale card');
            }
        }
    }

    public function test_a_stale_package_button_cannot_approve(): void
    {
        config()->set('starlink_intake.activation_workflow.enabled', true);
        $submission = $this->pendingNewActivation(revision: 1);

        foreach (['apkg:select:'.$submission->id.':100gb:0', 'apkg:select:'.$submission->id.':100gb'] as $button) {
            $this->press($button);

            $this->assertStale();
            $fresh = $submission->fresh();
            $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $fresh->approval_status);
            $this->assertNull($fresh->package ?? null);
            $this->assertSame(0, IntakeActivationJob::query()->count(), 'a stale package press allocated inventory');
        }
    }

    public function test_the_package_keyboard_carries_the_cards_revision(): void
    {
        $submission = $this->pendingNewActivation(revision: 0);

        $this->press('ap:ok:'.$submission->id.':0');

        $this->assertSame(
            ['apkg:select:'.$submission->id.':100gb:0', 'apkg:select:'.$submission->id.':unlimited:0'],
            $this->telegram->lastRenderedCallbacks(self::SUPERVISOR),
        );
    }

    public function test_a_trusted_package_commit_is_revision_bound_too(): void
    {
        // Enabled, so the refusal below is the revision's and not the gate's.
        config()->set('starlink_intake.activation_workflow.enabled', true);
        $submission = $this->pendingNewActivation(revision: 1);
        $submission->forceFill([
            'created_by_user_id' => $this->supervisorUser->id,
            'sender_telegram_id' => self::SUPERVISOR,
        ])->save();

        $result = app(IntakeApprovalService::class)->approveTrustedWithPackage($this->supervisorUser, $submission->id, '100gb', 0);

        $this->assertSame('stale', $result->status);
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
    }

    // ---- the rejection-reason flow ----------------------------------------------------

    /**
     * Was: rejecting the converted card rejected the REQUEST and asked for a
     * reason for its requester. Since 2026-09-29 the current card of a
     * converted request is the CONVERSION's, and rejecting it puts the request
     * back — the approved stop, at a new revision — with no reason asked,
     * because the requester is told nothing about a type change.
     */
    public function test_rejecting_the_current_card_of_a_converted_request_rejects_the_conversion(): void
    {
        [$submission] = $this->stopApprovedThenConvertedToTemporaryStop();

        $this->press($this->newestCard(ApprovalCallback::REJECT, $submission));
        $this->message(self::SUPERVISOR, 'لا حاجة للإيقاف المؤقت');

        $fresh = $submission->fresh();
        $this->assertSame('device_stop', $fresh->command);
        $this->assertSame(2, (int) $fresh->command_revision);
        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $fresh->approval_status);
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $fresh->status);
        $this->assertNull($fresh->rejection_reason, 'a conversion rejection took the request-rejection path');
    }

    /**
     * The revision guard on a REQUEST's rejection reason. Revision 0 is the
     * only place a request itself is rejected now: a converted request's
     * pending card is always its conversion's.
     */
    public function test_a_rejection_reason_is_never_attached_to_another_revision(): void
    {
        $submission = $this->fileStop();
        $this->press($this->newestCard(ApprovalCallback::REJECT, $submission));
        $this->assertSame(IntakeSubmission::APPROVAL_REJECTED, $submission->fresh()->approval_status, 'control — the request was rejected');

        $saved = app(IntakeApprovalService::class)->saveRejectionReason($this->supervisor->fresh(), $submission->id, 'سبب لنسخة أخرى', 1);

        $this->assertFalse($saved);
        $this->assertNull($submission->fresh()->rejection_reason);
        // Control: the right revision attaches it.
        $this->assertTrue(app(IntakeApprovalService::class)->saveRejectionReason($this->supervisor->fresh(), $submission->id, 'السبب الصحيح', 0));
    }

    // ---- the web surfaces -------------------------------------------------------------

    public function test_the_request_center_refuses_a_decision_from_a_page_drawn_before_the_conversion(): void
    {
        [$submission] = $this->stopApprovedThenConvertedToTemporaryStop();
        $this->signInOnTheWeb($this->supervisorUser);

        $this->postJson("/api/platform/requests/{$submission->id}/approve", ['revision' => 0])
            ->assertStatus(409)->assertJsonPath('code', 'stale_action');
        $this->postJson("/api/platform/requests/{$submission->id}/reject", ['reason' => 'سبب الرفض', 'revision' => 0])
            ->assertStatus(409)->assertJsonPath('code', 'stale_action');
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);

        // The page shows the revision to send back, and that one works.
        $row = collect($this->getJson('/api/platform/requests?view=supervisor')->assertOk()->json('items'))
            ->firstWhere('id', $submission->id);
        $this->assertSame(1, $row['command_revision']);
        $this->postJson("/api/platform/requests/{$submission->id}/approve", ['revision' => 1])->assertOk();
        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $submission->fresh()->approval_status);
    }

    public function test_the_request_center_shows_the_type_change_and_a_web_rejection_restores_the_request(): void
    {
        [$submission] = $this->stopApprovedThenConvertedToTemporaryStop();
        $this->signInOnTheWeb($this->supervisorUser);

        // The row says it is a TYPE CHANGE — from, to, why, by whom.
        $row = collect($this->getJson('/api/platform/requests?view=supervisor')->assertOk()->json('items'))
            ->firstWhere('id', $submission->id);
        $this->assertSame([
            'from' => 'device_stop',
            'to' => 'device_temporary_stop',
            'reason' => 'إيقاف مؤقت بدل الإيقاف الكامل',
        ], collect($row['pending_conversion'])->only(['from', 'to', 'reason'])->all());
        $this->assertSame('بانتظار موافقة المشرف على تحويل النوع', $row['display_status']);
        $toRequester = count($this->telegram->renderHistoryFor(self::SENDER));

        $this->postJson("/api/platform/requests/{$submission->id}/reject", ['reason' => 'الإيقاف الكامل هو المطلوب', 'revision' => 1])
            ->assertOk()->assertJsonPath('result', 'conversion_rejected');

        $fresh = $submission->fresh();
        $this->assertSame('device_stop', $fresh->command);
        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $fresh->approval_status);
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $fresh->status);
        $this->assertNull($fresh->rejection_reason, 'the conversion reason was written as the request\'s');
        // The reason stays with the decision, for the Operators — and never reaches the requester.
        $this->assertSame('الإيقاف الكامل هو المطلوب', IntakeSubmissionConversionDecision::query()->sole()->reason);
        $this->assertStringContainsString('سبب الرفض: الإيقاف الكامل هو المطلوب', implode("\n", array_map(fn ($m) => $m->text, $this->telegram->renderHistoryFor(self::OPERATOR))));
        $this->assertCount($toRequester, $this->telegram->renderHistoryFor(self::SENDER), 'the requester heard about a conversion');
    }

    /**
     * The requester's «طلباتي» row describes the request they FILED while an
     * Operator's type change waits on the Supervisor — the plain «بانتظار
     * موافقة المشرف», the filed type, no conversion block — as `/استعلام`
     * does. It named the proposed type and «… على تحويل النوع» to a person who
     * is never told a conversion was proposed (WORKFLOWS § 9). The Supervisor's
     * row above, which still shows the conversion, is the control.
     */
    public function test_the_requester_row_keeps_the_filed_type_while_a_conversion_waits(): void
    {
        [$submission] = $this->stopApprovedThenConvertedToTemporaryStop();
        $this->signInOnTheWeb(User::query()->where('telegram_chat_id', self::SENDER)->sole());

        $response = $this->getJson('/api/platform/requests')->assertOk()->assertJsonPath('mode', 'sender');
        $row = collect($response->json('items'))->firstWhere('id', $submission->id);

        $this->assertNotNull($row, 'the requester sees their own request');
        $this->assertSame('device_stop', $row['type']);
        $this->assertSame('بانتظار موافقة المشرف', $row['display_status']);
        $this->assertNull($row['pending_conversion'] ?? null);
        $this->assertStringNotContainsString('تحويل', json_encode($row, JSON_UNESCAPED_UNICODE));
    }

    public function test_an_operator_cannot_close_a_request_waiting_on_its_conversion_from_the_web(): void
    {
        [$submission] = $this->stopApprovedThenConvertedToTemporaryStop();
        $operator = IntakeOperator::query()->where('telegram_id', self::OPERATOR)->sole();
        $submission->forceFill(['owner_operator_id' => $operator->id])->save();
        $this->signInOnTheWeb($operator->user);

        $row = collect($this->getJson('/api/platform/requests?view=assigned')->assertOk()->json('items'))->firstWhere('id', $submission->id);
        $this->assertFalse($row['capabilities']['can_set_status']);
        $this->assertSame('device_temporary_stop', $row['pending_conversion']['to']);

        $this->postJson("/api/platform/requests/{$submission->id}/assigned", ['status' => IntakeSubmission::STATUS_NOT_DONE])
            ->assertStatus(409)->assertJsonPath('code', 'state_conflict');
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $submission->fresh()->status);

        // Control: once the Supervisor decides, the Operator may.
        $this->press($this->newestCard(ApprovalCallback::APPROVE, $submission));
        $this->postJson("/api/platform/requests/{$submission->id}/assigned", ['status' => IntakeSubmission::STATUS_NOT_DONE])->assertOk();
        $this->assertSame(IntakeSubmission::STATUS_NOT_DONE, $submission->fresh()->status);
    }

    public function test_the_request_center_requires_a_revision(): void
    {
        $submission = $this->fileStop();
        $this->signInOnTheWeb($this->supervisorUser);

        $this->postJson("/api/platform/requests/{$submission->id}/approve")->assertStatus(422);
        $this->postJson("/api/platform/requests/{$submission->id}/reject", ['reason' => 'سبب الرفض'])->assertStatus(422);
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
    }

    public function test_the_approvals_api_refuses_a_stale_decision_the_same_way(): void
    {
        [$submission] = $this->stopApprovedThenConvertedToTemporaryStop();
        $this->signInOnTheWeb($this->supervisorUser);

        $this->postJson("/api/platform/intake/approvals/{$submission->id}/approve", ['revision' => 0])
            ->assertStatus(409)->assertJsonPath('code', 'stale_action');
        $this->assertSame(1, $this->getJson('/api/platform/intake/approvals')->json('submissions.0.command_revision'));
        $this->postJson("/api/platform/intake/approvals/{$submission->id}/approve", ['revision' => 1])->assertOk();
    }

    // ---- the codec --------------------------------------------------------------------

    public function test_a_malformed_revision_is_ignored_rather_than_read_as_zero(): void
    {
        $submission = $this->fileStop();
        $acknowledged = count($this->telegram->callbackAcknowledgements());

        foreach (['ap:ok:'.$submission->id.':x', 'ap:ok:'.$submission->id.':-1', 'ap:ok:'.$submission->id.':', 'ap:ok:'.$submission->id.':0:0'] as $forged) {
            $this->press($forged);
        }

        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
        $this->assertCount($acknowledged, $this->telegram->callbackAcknowledgements());
    }

    public function test_every_approval_button_fits_telegrams_limit(): void
    {
        foreach ([
            'ap:ok:999999999:999999999',
            'ap:no:999999999:999999999',
            ApprovalCallback::package(999999999, 'unlimited', 999999999),
        ] as $callback) {
            $this->assertLessThanOrEqual(64, strlen($callback), $callback);
        }
    }

    // ---- flows ------------------------------------------------------------------------

    /**
     * A Sender's stop, approved from its card, then converted by the Operator.
     *
     * @return array{0:IntakeSubmission,1:string,2:string} the request, and the old approve and reject buttons
     */
    private function stopApprovedThenConvertedToTemporaryStop(): array
    {
        $submission = $this->fileStop();
        $oldApprove = $this->newestCard(ApprovalCallback::APPROVE, $submission);
        $oldReject = $this->newestCard(ApprovalCallback::REJECT, $submission);
        $this->assertSame('ap:ok:'.$submission->id.':0', $oldApprove);

        $this->press($oldApprove);
        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $submission->fresh()->approval_status);

        $bot = app(IntakeBotService::class);
        $bot->handle($this->tap(self::OPERATOR, "cv:{$submission->id}:0"));
        $bot->handle($this->tap(self::OPERATOR, "cvt:{$submission->id}:0:t"));
        $this->message(self::OPERATOR, 'إيقاف مؤقت بدل الإيقاف الكامل');
        $this->resetConversations();

        $fresh = $submission->fresh();
        $this->assertSame('device_temporary_stop', $fresh->command);
        $this->assertSame(1, (int) $fresh->command_revision);
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $fresh->approval_status);

        return [$fresh, $oldApprove, $oldReject];
    }

    private function fileStop(): IntakeSubmission
    {
        $bot = app(IntakeBotService::class);
        $bot->handle($this->tap(self::SENDER, 'menu:stop'));
        $this->message(self::SENDER, '1300');
        $this->message(self::SENDER, 'الجهاز لم يعد مستخدماً');
        $bot->handle($this->tap(self::SENDER, 'nt:skip'));
        $bot->handle($this->tap(self::SENDER, 'rv:send'));
        $this->resetConversations();

        $submission = IntakeSubmission::query()->latest('id')->firstOrFail();
        $this->assertSame('device_stop', $submission->command);
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->approval_status);

        return $submission;
    }

    /**
     * A pending New Activation at a chosen revision. New Activation is never
     * converted, so a revision above 0 is a fixture — the only way to put a
     * package button in front of a request that moved on.
     */
    private function pendingNewActivation(int $revision): IntakeSubmission
    {
        $submission = new IntakeSubmission;
        $submission->forceFill([
            'reference' => 'NA'.random_int(100000, 999999),
            'command' => 'new_activation',
            'command_revision' => $revision,
            'identifier_type' => 'serial',
            'identifier_value' => '4PBA12345678',
            'sender_telegram_id' => self::SENDER,
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
            'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => IntakeSubmission::APPROVAL_PENDING,
            'approval_requested_at' => now(),
        ])->save();

        return $submission->fresh();
    }

    private function newestCard(string $action, IntakeSubmission $submission): string
    {
        $prefix = "ap:{$action}:{$submission->id}:";
        foreach (array_reverse($this->telegram->renderHistoryFor(self::SUPERVISOR)) as $message) {
            foreach ($message->callbackData() as $callback) {
                if (str_starts_with($callback, $prefix)) {
                    return $callback;
                }
            }
        }

        $this->fail("the supervisor was never sent an ap:{$action} button for request {$submission->id}");
    }

    private function press(string $callback): void
    {
        app(IntakeBotService::class)->handle(['callback_query' => [
            'id' => (string) random_int(1000, 99999),
            'from' => ['id' => self::SUPERVISOR],
            'message' => ['message_id' => 5000, 'chat' => ['id' => self::SUPERVISOR, 'type' => 'private']],
            'data' => $callback,
        ]]);
    }

    private function assertStale(): void
    {
        $this->assertSame(
            app(IntakeMessageCatalog::class)->approvalStale(),
            $this->telegram->lastCallbackAcknowledgement()['text'] ?? null,
            'a stale press was not told its card is out of date',
        );
    }

    private function assertStaleAudited(IntakeSubmission $submission): void
    {
        $this->assertTrue(
            AuditEvent::query()->where('action', 'intake.submission.approval_denied')->get()
                ->contains(fn (AuditEvent $e): bool => (int) ($e->metadata['submission_id'] ?? 0) === (int) $submission->id
                    && ($e->metadata['reason'] ?? null) === 'stale_revision'
                    && ($e->metadata['card_revision'] ?? null) === 0
                    && ($e->metadata['current_revision'] ?? null) === 1),
        );
    }

    // ---- fixtures ---------------------------------------------------------------------

    /** @param array<string,int> $grant */
    private function platformUser(string $role, string $chat, array $grant): User
    {
        $user = User::factory()->create(['email' => $role.'-'.$chat.'@revision.test', 'password' => 'CorrectHorse99']);
        $user->forceFill(['role' => $role, 'telegram_chat_id' => $chat, 'telegram_linked_at' => now()])->save();
        (new UserScopeGrant)->forceFill($grant + ['user_id' => $user->id, 'granted_at' => now()])->save();

        return $user->fresh();
    }

    private function signInOnTheWeb(User $user): void
    {
        $service = app(TwoFactorService::class);
        $payload = $service->beginSetup($user);
        $service->confirmSetup($user, $this->totpCodeFor($payload['secret']));

        $this->actingAs($user->fresh());
        $this->withSession(['2fa_verified_at' => time(), '2fa_fresh_at' => time()]);
        $this->withHeaders(['Referer' => 'http://localhost/']);
    }

    private function resetConversations(): void
    {
        IntakeConversation::query()->delete();
        foreach ([self::SENDER, self::SUPERVISOR, self::OPERATOR] as $chat) {
            RateLimiter::clear('intake:'.$chat);
            RateLimiter::clear('intake-bot:'.$chat);
        }
    }

    private function message(string $chatId, string $text): void
    {
        app(IntakeBotService::class)->handle(['message' => [
            'message_id' => random_int(1000, 99999),
            'chat' => ['id' => $chatId, 'type' => 'private'],
            'from' => ['id' => $chatId],
            'text' => $text,
        ]]);
    }

    /** @return array<string,mixed> */
    private function tap(string $chatId, string $data): array
    {
        return ['callback_query' => [
            'id' => (string) random_int(1000, 99999),
            'from' => ['id' => $chatId],
            'message' => [
                'message_id' => $this->customerCallbackMessageId($chatId),
                'chat' => ['id' => $chatId, 'type' => 'private'],
            ],
            'data' => $this->customerCallback($chatId, $data),
        ]];
    }

    private function totpCodeFor(string $secret): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $b32 = strtoupper((string) preg_replace('/[^A-Z2-7]/i', '', $secret));
        $out = '';
        $buf = 0;
        $bits = 0;
        for ($i = 0, $n = strlen($b32); $i < $n; $i++) {
            $buf = ($buf << 5) | strpos($alphabet, $b32[$i]);
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($buf >> $bits) & 0xFF);
            }
        }
        $h = hash_hmac('sha1', pack('N*', 0).pack('N*', (int) floor(time() / 30)), $out, true);
        $offset = ord($h[strlen($h) - 1]) & 0x0F;
        $code = ((ord($h[$offset]) & 0x7F) << 24)
            | ((ord($h[$offset + 1]) & 0xFF) << 16)
            | ((ord($h[$offset + 2]) & 0xFF) << 8)
            | (ord($h[$offset + 3]) & 0xFF);

        return str_pad((string) ($code % 1_000_000), 6, '0', STR_PAD_LEFT);
    }
}
