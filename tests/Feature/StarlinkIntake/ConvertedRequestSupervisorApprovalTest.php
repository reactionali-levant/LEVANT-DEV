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
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSubmissionConversion;
use App\Modules\StarlinkIntake\Services\Approval\SupervisorApprovalAuthority;
use App\Modules\StarlinkIntake\Services\Claim\RequestOwnershipReleaseService;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Platform\Audit\AuditEvent;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * Who may approve a request an Operator converted — the owner's rule.
 *
 * A Supervisor never approves their own decision. At revision 0 the decision
 * is the requester's, so a Supervisor who filed it may not approve it. After an
 * Operator converts the request, the CURRENT command is the Operator's
 * decision, recorded at exactly that revision in `intake_submission_conversions`,
 * and the Supervisor who filed the original may approve it — unless they made
 * the conversion themselves.
 *
 * The production symptom was a Supervisor's own fault, converted by an Operator
 * to a reactivation, arriving on the Supervisor's phone as a card whose every
 * press answered «ليس ضمن نطاق إشرافك». Everything here runs through the real
 * wizard, the real conversion taps and the card the Supervisor was actually
 * sent; nothing presses a button the bot did not draw unless the test says it
 * is forging one.
 */
final class ConvertedRequestSupervisorApprovalTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private const SENDER = '780100';

    private const SUPERVISOR = '780200';

    private const OPERATOR = '780300';

    private const OTHER_SUPERVISOR = '780400';

    private const SECOND_SUPERVISOR = '780500';

    private Classification $classification;

    private Entity $entity;

    private DistributionPlace $place;

    private User $supervisorUser;

    private IntakePartySupervisor $supervisor;

    private IntakeOperator $operator;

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
        $party = IntakeParty::create(['name' => 'شركة الشام']);
        $party->forceFill(['classification_id' => $this->classification->id])->save();
        $this->supervisor = IntakePartySupervisor::create([
            'intake_party_id' => $party->id,
            'classification_id' => $this->classification->id,
            'name' => 'المشرف',
            'telegram_id' => self::SUPERVISOR,
            'is_active' => true,
        ]);
        $this->supervisor->forceFill(['user_id' => $this->supervisorUser->id])->save();

        $otherClassification = Classification::create(['name' => 'شركة الجنوب']);
        IntakePartySupervisor::create([
            'classification_id' => $otherClassification->id,
            'name' => 'مشرف آخر',
            'telegram_id' => self::OTHER_SUPERVISOR,
            'is_active' => true,
        ]);

        $operatorUser = User::factory()->create(['telegram_chat_id' => self::OPERATOR]);
        $this->operator = IntakeOperator::create(['user_id' => $operatorUser->id, 'telegram_id' => self::OPERATOR, 'is_active' => true]);
        $this->operator->assignedClassifications()->sync([$this->classification->id]);

        $this->telegram = $this->fakeIntakeTelegram();
    }

    // ---- 1–3: a different, clean Sender ---------------------------------------------

    #[DataProvider('targets')]
    public function test_a_senders_converted_fault_is_approved_from_the_card_the_supervisor_received(string $code, string $target): void
    {
        $submission = $this->fileFaultAs(self::SENDER);
        $this->convert($submission, $code, $target, self::OPERATOR);

        $this->pressApprove(self::SUPERVISOR, $this->approvalCardFor(self::SUPERVISOR, $submission));

        $fresh = $submission->fresh();
        $this->assertSame($target, $fresh->command);
        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $fresh->approval_status);
        $this->assertSame($this->supervisor->id, $fresh->approved_by_supervisor_id);
    }

    // ---- 4–6: the Supervisor's own fault, converted by an independent Operator ------

    #[DataProvider('targets')]
    public function test_a_supervisors_own_fault_converted_by_an_operator_is_approvable_by_that_supervisor(string $code, string $target): void
    {
        $submission = $this->fileFaultAs(self::SUPERVISOR);
        $this->assertSame((int) $this->supervisorUser->id, (int) $submission->created_by_user_id);
        $this->assertSame(self::SUPERVISOR, (string) $submission->sender_telegram_id);

        $this->convert($submission, $code, $target, self::OPERATOR);

        // The card reaches them — and pressing it works.
        $this->pressApprove(self::SUPERVISOR, $this->approvalCardFor(self::SUPERVISOR, $submission));

        $fresh = $submission->fresh();
        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $fresh->approval_status);
        $this->assertSame($this->supervisor->id, $fresh->approved_by_supervisor_id);
        // Approval, not a bypass: the target's own gate still ran.
        $this->assertNotNull($fresh->approval_requested_at);
        $this->assertSame('✅', $this->telegram->lastCallbackAcknowledgement()['text'] ?? null);
    }

    public function test_the_same_rule_holds_for_an_original_filed_on_the_web(): void
    {
        $this->signInOnTheWeb($this->supervisorUser);
        $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'fault',
            'identifier_value' => '1300',
            'priority' => 'normal',
            'problem' => 'لا يوجد اتصال',
        ])->assertSuccessful();
        $submission = IntakeSubmission::query()->latest('id')->firstOrFail();

        $this->convert($submission, 'r', 'stopped_device_reactivation', self::OPERATOR);

        $this->pressApprove(self::SUPERVISOR, $this->approvalCardFor(self::SUPERVISOR, $submission));
        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $submission->fresh()->approval_status);
    }

    public function test_the_request_center_offers_and_honours_the_same_decision(): void
    {
        $submission = $this->fileFaultAs(self::SUPERVISOR);
        $this->convert($submission, 's', 'device_stop', self::OPERATOR);

        $this->signInOnTheWeb($this->supervisorUser);
        $row = collect($this->getJson('/api/platform/requests?view=supervisor')->assertOk()->json('items'))
            ->firstWhere('id', $submission->id);
        $this->assertNotNull($row, 'the converted request is missing from the supervisor view');
        $this->assertTrue($row['capabilities']['can_approve'], 'the page withheld a button the transaction accepts');

        $this->withSession(['2fa_verified_at' => time(), '2fa_fresh_at' => time()])
            ->postJson("/api/platform/requests/{$submission->id}/approve", ['revision' => $row['command_revision']])
            ->assertOk();
        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $submission->fresh()->approval_status);
    }

    public function test_the_request_center_offers_no_button_the_transaction_would_refuse(): void
    {
        $this->makeSupervisorAnOperator();
        $this->secondSupervisor();
        $submission = $this->fileFaultAs(self::SUPERVISOR);
        $this->convert($submission, 's', 'device_stop', self::SUPERVISOR);

        $this->signInOnTheWeb($this->supervisorUser);
        $row = collect($this->getJson('/api/platform/requests?view=supervisor')->assertOk()->json('items'))
            ->firstWhere('id', $submission->id);
        $this->assertNotNull($row);
        $this->assertFalse($row['capabilities']['can_approve']);
        $this->assertFalse($row['capabilities']['can_reject']);

        $this->withSession(['2fa_verified_at' => time(), '2fa_fresh_at' => time()])
            ->postJson("/api/platform/requests/{$submission->id}/approve", ['revision' => $row['command_revision']])
            ->assertForbidden();
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
    }

    // ---- 7–8: the Supervisor's own DIRECT gated request, on either surface ------------

    #[DataProvider('directMenus')]
    public function test_a_supervisors_own_direct_request_through_telegram_commits_without_a_card(string $menu, string $command): void
    {
        $submission = $this->fileDirectAs(self::SUPERVISOR, $menu);

        $this->assertSame($command, $submission->command);
        $this->assertTrustedCommit($submission);
    }

    #[DataProvider('directTypes')]
    public function test_a_supervisors_own_direct_request_through_the_web_commits_the_same_way(string $command): void
    {
        $this->stoppedIfReactivating($command);
        $this->signInOnTheWeb($this->supervisorUser);
        $this->postJson('/api/platform/intake/my-requests', array_filter([
            'type' => $command,
            'identifier_value' => '1300',
            'priority' => 'normal',
            'stop_reason' => $command === 'stopped_device_reactivation' ? null : 'الجهاز لم يعد مستخدماً',
        ]))->assertSuccessful();

        $this->assertTrustedCommit(IntakeSubmission::query()->latest('id')->firstOrFail());
    }

    public function test_an_operators_own_direct_request_through_the_web_also_matches_telegram(): void
    {
        // The other trusted initiator. Before, the web sent it to the rota
        // while the bot committed it.
        $operatorUser = $this->operator->user;
        $this->signInOnTheWeb($operatorUser);
        $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'device_stop',
            'identifier_value' => '1300',
            'priority' => 'normal',
            'stop_reason' => 'الجهاز لم يعد مستخدماً',
        ])->assertSuccessful();

        $submission = IntakeSubmission::query()->latest('id')->firstOrFail();
        $this->assertSame((int) $operatorUser->id, (int) $submission->created_by_user_id);
        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $submission->approval_status);
        $this->assertNull($submission->approved_by_supervisor_id);
    }

    public function test_a_senders_direct_request_through_the_web_still_goes_to_the_supervisor(): void
    {
        // The control for the three above: the trusted path must not swallow
        // an ordinary requester's request.
        $sender = User::query()->where('telegram_chat_id', self::SENDER)->firstOrFail();
        $this->signInOnTheWeb($sender);
        $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'device_stop',
            'identifier_value' => '1300',
            'priority' => 'normal',
            'stop_reason' => 'الجهاز لم يعد مستخدماً',
        ])->assertSuccessful();

        $submission = IntakeSubmission::query()->latest('id')->firstOrFail();
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->approval_status);
        $this->approvalCardFor(self::SUPERVISOR, $submission);
    }

    // ---- C: an unchanged original stays unapprovable by its author ------------------

    public function test_a_supervisor_cannot_approve_their_own_unchanged_request(): void
    {
        // A gated revision-0 request of theirs left pending — the state a
        // trusted commit refused and fell back from. They are sent no card,
        // and a forged press is refused.
        $submission = $this->fileDirectAs(self::SUPERVISOR, 'menu:stop');
        $submission->forceFill(['approval_status' => IntakeSubmission::APPROVAL_PENDING, 'approved_at' => null])->save();

        $this->pressApprove(self::SUPERVISOR, 'ap:ok:'.$submission->id);

        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
        $this->assertDenialReason($submission, SupervisorApprovalAuthority::SELF_ORIGINAL_REQUEST);
    }

    public function test_a_supervisors_own_unconverted_fault_cannot_be_approved_either(): void
    {
        $submission = $this->fileFaultAs(self::SUPERVISOR);
        $this->assertSame(0, (int) $submission->command_revision);

        $this->assertSame(
            SupervisorApprovalAuthority::SELF_ORIGINAL_REQUEST,
            app(SupervisorApprovalAuthority::class)->refusal($this->supervisor->fresh(), $submission->fresh()),
        );
    }

    // ---- the exception is bound to the CURRENT conversion, and to independence -------

    public function test_a_supervisor_who_converted_their_own_request_may_not_approve_it(): void
    {
        $this->makeSupervisorAnOperator();
        $second = $this->secondSupervisor();

        $submission = $this->fileFaultAs(self::SUPERVISOR);
        $this->convert($submission, 's', 'device_stop', self::SUPERVISOR);

        // Not sent a card they cannot use; a colleague is.
        $this->assertNoApprovalCardFor(self::SUPERVISOR, $submission);
        $this->approvalCardFor(self::SECOND_SUPERVISOR, $submission);

        // Forged at the CURRENT revision, so what refuses it is authorship.
        $this->pressApprove(self::SUPERVISOR, 'ap:ok:'.$submission->id.':1');
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
        $this->assertDenialReason($submission, SupervisorApprovalAuthority::SELF_CONVERSION);

        // The colleague's approval is untouched by any of this.
        $this->pressApprove(self::SECOND_SUPERVISOR, $this->approvalCardFor(self::SECOND_SUPERVISOR, $submission));
        $this->assertSame($second->id, $submission->fresh()->approved_by_supervisor_id);
    }

    public function test_an_older_independent_conversion_does_not_carry_the_exception_forward(): void
    {
        // Revision 1 was an independent Operator's — approvable. Revision 2 is
        // the Supervisor's own conversion, and history does not excuse it.
        // A colleague can decide it: a conversion nobody but its own author
        // could approve is refused before it is ever proposed (see
        // OperatorRequestConversionTest), so without one this would not get
        // as far as the authority.
        $this->makeSupervisorAnOperator();
        $this->secondSupervisor();

        $submission = $this->fileFaultAs(self::SUPERVISOR);
        $this->convert($submission, 's', 'device_stop', self::OPERATOR);
        $this->pressApprove(self::SUPERVISOR, $this->approvalCardFor(self::SUPERVISOR, $submission));
        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $submission->fresh()->approval_status);

        // The independent Operator claimed it to convert it. It passes to the
        // Supervisor's Operator row the way a request changes hands: released
        // (here as if that Operator were switched off), then claimed.
        app(RequestOwnershipReleaseService::class)->release($this->operator, null, RequestOwnershipReleaseService::REASON_OPERATOR_INACTIVE, null);
        $this->convert($submission, 't', 'device_temporary_stop', self::SUPERVISOR);
        $this->assertSame(2, (int) $submission->fresh()->command_revision);

        $this->pressApprove(self::SUPERVISOR, 'ap:ok:'.$submission->id.':2');
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
        $this->assertDenialReason($submission, SupervisorApprovalAuthority::SELF_CONVERSION);
    }

    public function test_a_stale_supervisor_row_pointing_at_the_sender_gets_no_exception(): void
    {
        // Drift the guard now prevents but production may still hold: a
        // Supervisor row linked to the Sender's own account and chat. By the
        // data the "Supervisor" filed the request — as a Sender. Decision 1
        // is for a Supervisor who filed as themselves, so this row stays the
        // requester and may not approve the converted request.
        $sender = User::query()->where('telegram_chat_id', self::SENDER)->firstOrFail();
        $stale = IntakePartySupervisor::create([
            'classification_id' => $this->classification->id,
            'name' => 'صف قديم',
            'telegram_id' => self::SENDER,
            'is_active' => true,
        ]);
        $stale->forceFill(['user_id' => $sender->id])->save();

        $submission = $this->fileFaultAs(self::SENDER);
        $this->convert($submission, 'r', 'stopped_device_reactivation', self::OPERATOR);

        $this->assertNoApprovalCardFor(self::SENDER, $submission);
        $this->pressApprove(self::SENDER, 'ap:ok:'.$submission->id.':1');

        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
        $this->assertSame(
            SupervisorApprovalAuthority::SELF_ORIGINAL_REQUEST,
            app(SupervisorApprovalAuthority::class)->refusal($stale->fresh(), $submission->fresh()),
        );
        // The real Supervisor is unaffected.
        $this->pressApprove(self::SUPERVISOR, $this->approvalCardFor(self::SUPERVISOR, $submission));
        $this->assertSame($this->supervisor->id, $submission->fresh()->approved_by_supervisor_id);
    }

    public function test_a_legacy_supervisor_row_sharing_the_filers_chat_gets_no_exception(): void
    {
        // An unlinked Telegram-era row answering to the Sender's chat: the same
        // person by chat, never a Supervisor by platform identity.
        $legacy = IntakePartySupervisor::create([
            'classification_id' => $this->classification->id,
            'name' => 'صف تلغرام قديم',
            'telegram_id' => self::SENDER,
            'is_active' => true,
        ]);

        $submission = $this->fileFaultAs(self::SENDER);
        $this->convert($submission, 's', 'device_stop', self::OPERATOR);

        $this->assertSame(
            SupervisorApprovalAuthority::SELF_ORIGINAL_REQUEST,
            app(SupervisorApprovalAuthority::class)->refusal($legacy->fresh(), $submission->fresh()),
        );
    }

    public function test_a_revision_without_its_own_conversion_record_fails_closed(): void
    {
        $submission = $this->fileFaultAs(self::SUPERVISOR);
        $this->convert($submission, 'r', 'stopped_device_reactivation', self::OPERATOR);

        // A revision nothing recorded — the older conversion must not answer
        // for it.
        $submission->forceFill(['command_revision' => 2])->save();

        $this->assertSame(
            SupervisorApprovalAuthority::CONVERSION_UNVERIFIABLE,
            app(SupervisorApprovalAuthority::class)->refusal($this->supervisor->fresh(), $submission->fresh()),
        );
    }

    public function test_a_conversion_record_for_another_command_fails_closed(): void
    {
        $submission = $this->fileFaultAs(self::SUPERVISOR);
        $this->convert($submission, 'r', 'stopped_device_reactivation', self::OPERATOR);
        $submission->forceFill(['command' => 'device_stop'])->save();

        $this->assertSame(
            SupervisorApprovalAuthority::CONVERSION_UNVERIFIABLE,
            app(SupervisorApprovalAuthority::class)->refusal($this->supervisor->fresh(), $submission->fresh()),
        );
    }

    public function test_a_conversion_whose_author_is_gone_fails_closed(): void
    {
        $submission = $this->fileFaultAs(self::SUPERVISOR);
        $this->convert($submission, 'r', 'stopped_device_reactivation', self::OPERATOR);
        // What `nullOnDelete` leaves when the Operator and their account are
        // removed: a decision nobody can be shown to be independent of.
        IntakeSubmissionConversion::query()->where('submission_id', $submission->id)
            ->toBase()->update(['converted_by_user_id' => null, 'converted_by_operator_id' => null]);

        $this->assertSame(
            SupervisorApprovalAuthority::CONVERSION_UNVERIFIABLE,
            app(SupervisorApprovalAuthority::class)->refusal($this->supervisor->fresh(), $submission->fresh()),
        );
    }

    // ---- 9–10: the ordinary refusals are unchanged -----------------------------------

    public function test_a_supervisor_of_another_classification_is_denied(): void
    {
        $submission = $this->fileFaultAs(self::SENDER);
        $this->convert($submission, 'r', 'stopped_device_reactivation', self::OPERATOR);

        $this->pressApprove(self::OTHER_SUPERVISOR, 'ap:ok:'.$submission->id.':1');

        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
        $this->assertDenialReason($submission, 'supervisor_not_found');
    }

    public function test_an_inactive_supervisor_is_denied(): void
    {
        $submission = $this->fileFaultAs(self::SENDER);
        $this->convert($submission, 'r', 'stopped_device_reactivation', self::OPERATOR);
        $card = $this->approvalCardFor(self::SUPERVISOR, $submission);

        $this->supervisor->forceFill(['is_active' => false])->save();
        $this->pressApprove(self::SUPERVISOR, $card);

        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
        $this->assertSame(
            SupervisorApprovalAuthority::SUPERVISOR_INACTIVE,
            app(SupervisorApprovalAuthority::class)->refusal($this->supervisor->fresh(), $submission->fresh()),
        );
    }

    public function test_a_supervisor_whose_platform_account_is_disabled_is_denied(): void
    {
        $submission = $this->fileFaultAs(self::SUPERVISOR);
        $this->convert($submission, 'r', 'stopped_device_reactivation', self::OPERATOR);
        $card = $this->approvalCardFor(self::SUPERVISOR, $submission);

        $this->supervisorUser->forceFill(['disabled_at' => now()])->save();
        $this->pressApprove(self::SUPERVISOR, $card);

        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
        $this->assertSame(
            SupervisorApprovalAuthority::LINKED_USER_DISABLED,
            app(SupervisorApprovalAuthority::class)->refusal($this->supervisor->fresh(), $submission->fresh()),
        );
    }

    // ---- providers --------------------------------------------------------------------

    /** @return array<string,array{0:string,1:string}> */
    public static function targets(): array
    {
        return [
            'fault -> reactivation' => ['r', 'stopped_device_reactivation'],
            'fault -> stop' => ['s', 'device_stop'],
            'fault -> temporary stop' => ['t', 'device_temporary_stop'],
        ];
    }

    /** @return array<string,array{0:string,1:string}> */
    public static function directMenus(): array
    {
        return [
            'stop' => ['menu:stop', 'device_stop'],
            'temporary stop' => ['menu:tempstop', 'device_temporary_stop'],
            'reactivation' => ['menu:reactivate', 'stopped_device_reactivation'],
        ];
    }

    /** @return array<string,array{0:string}> */
    public static function directTypes(): array
    {
        return [
            'stop' => ['device_stop'],
            'temporary stop' => ['device_temporary_stop'],
            'reactivation' => ['stopped_device_reactivation'],
        ];
    }

    // ---- assertions -------------------------------------------------------------------

    private function assertTrustedCommit(IntakeSubmission $submission): void
    {
        $fresh = $submission->fresh();
        $this->assertSame((int) $this->supervisorUser->id, (int) $fresh->created_by_user_id);
        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $fresh->approval_status);
        $this->assertNull($fresh->approved_by_supervisor_id, 'a self-approval row was fabricated');
        $this->assertNoApprovalCardFor(self::SUPERVISOR, $fresh);
        $this->assertNotEmpty(
            array_filter($this->telegram->renderHistoryFor(self::OPERATOR), fn ($m): bool => str_contains($m->text, (string) $fresh->reference)),
            'a committed request never reached the operator',
        );
    }

    private function assertNoApprovalCardFor(string $chatId, IntakeSubmission $submission): void
    {
        foreach ($this->telegram->renderHistoryFor($chatId) as $message) {
            foreach ($message->callbackData() as $callback) {
                $this->assertFalse(
                    str_starts_with($callback, 'ap:ok:'.$submission->id),
                    "chat {$chatId} was sent an approval card it cannot use",
                );
            }
        }
    }

    private function assertDenialReason(IntakeSubmission $submission, string $reason): void
    {
        $this->assertTrue(
            AuditEvent::query()
                ->where('action', 'intake.submission.approval_denied')
                ->get()
                ->contains(fn (AuditEvent $e): bool => (int) ($e->metadata['submission_id'] ?? 0) === (int) $submission->id
                    && ($e->metadata['reason'] ?? null) === $reason),
            "no approval_denied audit carrying reason {$reason}",
        );
    }

    // ---- flows ------------------------------------------------------------------------

    private function fileFaultAs(string $chat): IntakeSubmission
    {
        $bot = app(IntakeBotService::class);
        $bot->handle($this->tap($chat, 'menu:fault'));
        $bot->handle($this->message($chat, '1300'));
        $bot->handle($this->message($chat, 'الجهاز لا يقلع'));
        $bot->handle($this->tap($chat, 'rq:priority:normal'));
        $bot->handle($this->tap($chat, 'nt:skip'));
        $bot->handle($this->tap($chat, 'rv:send'));
        $this->resetConversations();

        $submission = IntakeSubmission::query()->latest('id')->firstOrFail();
        $this->assertSame('fault', $submission->command);

        return $submission;
    }

    private function fileDirectAs(string $chat, string $menu): IntakeSubmission
    {
        $this->stoppedIfReactivating($menu === 'menu:reactivate' ? 'stopped_device_reactivation' : $menu);
        $bot = app(IntakeBotService::class);
        $bot->handle($this->tap($chat, $menu));
        $bot->handle($this->message($chat, '1300'));
        if ($menu !== 'menu:reactivate') {
            $bot->handle($this->message($chat, 'الجهاز لم يعد مستخدماً'));
        }
        $bot->handle($this->tap($chat, 'nt:skip'));
        $bot->handle($this->tap($chat, 'rv:send'));
        $this->resetConversations();

        return IntakeSubmission::query()->latest('id')->firstOrFail();
    }

    private function convert(IntakeSubmission $submission, string $code, string $target, string $operatorChat): void
    {
        $this->stoppedIfReactivating($target);
        $revision = (int) $submission->fresh()->command_revision;
        $bot = app(IntakeBotService::class);
        // Only the request's owner converts it (2026-10-22). Where the
        // Supervisor is also an Operator the Classification has two, so the
        // request was filed unowned and the converting Operator claims it.
        if ($submission->fresh()->owner_operator_id === null) {
            $bot->handle($this->tap($operatorChat, "cl:{$submission->id}"));
        }
        $bot->handle($this->tap($operatorChat, "cv:{$submission->id}:{$revision}"));
        $bot->handle($this->tap($operatorChat, "cvt:{$submission->id}:{$revision}:{$code}"));
        $bot->handle($this->message($operatorChat, 'التشخيص الفعلي بعد فحص الجهاز'));
        $this->resetConversations();

        $this->assertSame($target, $submission->fresh()->command, 'the conversion did not happen');
    }

    /** The approve button on the newest card this chat was sent for the request. */
    /**
     * A reactivation is for a stopped device. The fixture's device is «فعال»,
     * and since 2026-10-16 a reactivation of an active device is refused as a
     * request that changes nothing (`ServiceStateNoOp`), so the device is
     * stopped first — as it is when an Operator finds a «fault» is a stop.
     */
    private function stoppedIfReactivating(string $command): void
    {
        if ($command === 'stopped_device_reactivation') {
            StarlinkAccount::query()->where('account_number', '1300')
                ->update(['service_status' => 'إيقاف مؤقت', 'inventory_service_status' => 'إيقاف مؤقت']);
        }
    }

    private function approvalCardFor(string $chatId, IntakeSubmission $submission): string
    {
        foreach (array_reverse($this->telegram->renderHistoryFor($chatId)) as $message) {
            foreach ($message->callbackData() as $callback) {
                if (str_starts_with($callback, 'ap:ok:'.$submission->id)) {
                    return $callback;
                }
            }
        }

        $this->fail("chat {$chatId} was never sent an approval card for request {$submission->id}");
    }

    private function pressApprove(string $chatId, string $callback): void
    {
        app(IntakeBotService::class)->handle(['callback_query' => [
            'id' => (string) random_int(1000, 99999),
            'from' => ['id' => $chatId],
            'message' => ['message_id' => 5000, 'chat' => ['id' => $chatId, 'type' => 'private']],
            'data' => $callback,
        ]]);
    }

    // ---- fixtures ---------------------------------------------------------------------

    /** The Supervisor also holds an Operator identity — additive, and legal. */
    private function makeSupervisorAnOperator(): void
    {
        $operator = IntakeOperator::create(['user_id' => $this->supervisorUser->id, 'telegram_id' => self::SUPERVISOR, 'is_active' => true]);
        $operator->assignedClassifications()->sync([$this->classification->id]);
    }

    private function secondSupervisor(): IntakePartySupervisor
    {
        $user = $this->platformUser(User::ROLE_CLASSIFICATION_SUPERVISOR, self::SECOND_SUPERVISOR, ['classification_id' => $this->classification->id]);
        $row = IntakePartySupervisor::create([
            'classification_id' => $this->classification->id,
            'name' => 'مشرف ثان',
            'telegram_id' => self::SECOND_SUPERVISOR,
            'is_active' => true,
        ]);
        $row->forceFill(['user_id' => $user->id])->save();

        return $row->fresh();
    }

    /** @param array<string,int> $grant */
    private function platformUser(string $role, string $chat, array $grant): User
    {
        $user = User::factory()->create(['email' => $role.'-'.$chat.'@convert.test', 'password' => 'CorrectHorse99']);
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
        foreach ([self::SENDER, self::SUPERVISOR, self::OPERATOR, self::OTHER_SUPERVISOR, self::SECOND_SUPERVISOR] as $chat) {
            RateLimiter::clear('intake:'.$chat);
            RateLimiter::clear('intake-bot:'.$chat);
        }
    }

    /** @return array<string,mixed> */
    private function message(string $chatId, string $text): array
    {
        return ['message' => [
            'message_id' => random_int(1000, 99999),
            'chat' => ['id' => $chatId, 'type' => 'private'],
            'from' => ['id' => $chatId],
            'text' => $text,
        ]];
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
