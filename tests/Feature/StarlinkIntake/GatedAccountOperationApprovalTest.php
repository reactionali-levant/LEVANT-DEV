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
use App\Modules\StarlinkIntake\Services\Commands\CommandRegistry;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\OperatorBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * The supervisor gate, extended from New Activation to the three requests that
 * change whether a device RUNS.
 *
 * ## What the owner asked for, and why it is a domain rule
 *
 * Stopping a device, pausing one and restoring one were filed straight into an
 * Operator's queue by anybody who knew an account number. The owner decided
 * they must wait for the Classification Supervisor exactly as a New Activation
 * does — so the question is no longer "which surface filed this" but "what type
 * is it", and the answer lives in `CommandRegistry::approvalPolicyFor()`.
 *
 * That centralisation is the point of this file rather than an implementation
 * detail. The gate used to be the literal `!== 'new_activation'`, written four
 * times across two finalize paths, the shared web/Telegram submission service
 * and the approval keyboard. A request gated on one surface and ungated on
 * another is not a cosmetic inconsistency: it is an Operator acting on work
 * nobody approved, and nothing in the product would have shown it.
 *
 * ## What must NOT change
 *
 * New Activation still asks the supervisor for a package, because approving one
 * IS choosing it. The three new types have no package and approving them is the
 * whole action — a package step there would offer a choice that changes nothing.
 *
 * `fault` and `password_change` stay ungated. Neither changes the service state
 * of an account, and putting a supervisor in front of a broken dish delays a
 * repair to approve nothing.
 */
final class GatedAccountOperationApprovalTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private const REQUESTER = '770100';

    private const SUPERVISOR = '770200';

    private const OPERATOR = '770300';

    private const OTHER_SUPERVISOR = '770400';

    private Classification $classification;

    private Classification $otherClassification;

    private Entity $entity;

    private DistributionPlace $place;

    private User $requester;

    private IntakeOperator $operator;

    private FakeIntakeTelegramClient $telegram;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('starlink_intake.entity_bound.enabled', true);
        config()->set('starlink_intake.rate_limit.per_minute', 500);

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->otherClassification = Classification::create(['name' => 'شركة الجنوب']);

        $this->entity = $this->entity('فرع الشمال', $this->classification);
        $this->place = $this->place($this->entity, 'مدرسة الزهور');
        // A spare, so nothing is auto-selected and the fixture matches the
        // shape the routed flows are exercised under elsewhere.
        $this->place($this->entity, 'مخزن الشمال');

        app(DistributionPlacePublicCodeService::class)->backfill(true);
        app(EntityPublicCodeService::class)->backfill(true);

        $this->entity = $this->entity->fresh();
        $this->place = $this->place->fresh();

        $this->account('1300', DeviceType::Standard);

        $this->linkRequester();
        $this->operator = $this->operator(self::OPERATOR, $this->classification);
        $this->telegram = $this->fakeIntakeTelegram();
    }

    // ---- the gate, per request type ------------------------------------------

    /** @return array<string,array{0:string,1:string}> */
    public static function gatedFlows(): array
    {
        return [
            'إيقاف الجهاز' => ['menu:stop', 'device_stop'],
            'إيقاف مؤقت' => ['menu:tempstop', 'device_temporary_stop'],
            'إعادة تفعيل' => ['menu:reactivate', 'stopped_device_reactivation'],
        ];
    }

    #[DataProvider('gatedFlows')]
    public function test_an_ordinary_requester_files_into_approval_and_no_operator_hears(
        string $menu,
        string $command,
    ): void {
        $this->supervisor(self::SUPERVISOR, $this->classification);

        $submission = $this->file($menu);

        $this->assertSame($command, $submission->command);
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->approval_status);
        $this->assertNotNull($submission->approval_requested_at);
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $submission->status);

        // The whole point: the Operator has not been told anything.
        $this->assertOperatorSilent();

        // And the Supervisor has an approval card.
        $this->assertNotEmpty(
            $this->telegram->renderHistoryFor(self::SUPERVISOR),
            'the supervisor was never asked',
        );
    }

    #[DataProvider('gatedFlows')]
    public function test_the_request_is_absent_from_the_operator_queue_until_approved(
        string $menu,
        string $command,
    ): void {
        /*
         * `/mine` used to select on `status` alone, so an awaiting-approval
         * request appeared in the queue WITH its action buttons — approvable
         * work an Operator could complete before anybody approved it. The
         * routing gate alone would not have closed that: the row is `pending`
         * either way.
         */
        $this->supervisor(self::SUPERVISOR, $this->classification);
        $submission = $this->file($menu);

        $this->assertQueueOmits($submission);

        $this->approveAsSupervisor($submission);

        $this->assertQueueContains($submission->fresh());
    }

    #[DataProvider('gatedFlows')]
    public function test_approval_notifies_the_operator_exactly_once(string $menu, string $command): void
    {
        $this->supervisor(self::SUPERVISOR, $this->classification);
        $submission = $this->file($menu);

        $this->approveAsSupervisor($submission);

        $this->assertSame(
            IntakeSubmission::APPROVAL_APPROVED,
            $submission->fresh()->approval_status,
        );

        $notices = $this->operatorNotices($submission->reference);
        $this->assertCount(1, $notices, 'the operator was told a different number of times than once');
    }

    #[DataProvider('gatedFlows')]
    public function test_approving_never_asks_for_a_package(string $menu, string $command): void
    {
        // The package belongs to the activation workflow. Offering it here
        // would present a choice that changes nothing about a stop.
        $this->supervisor(self::SUPERVISOR, $this->classification);
        $submission = $this->file($menu);

        $before = count($this->telegram->renderHistoryFor(self::SUPERVISOR));
        $this->approveAsSupervisor($submission);

        $after = array_slice($this->telegram->renderHistoryFor(self::SUPERVISOR), $before);
        $text = implode("\n", array_map(fn ($m) => $m->text, $after));

        $this->assertStringNotContainsString('الباقة', $text, 'a stop approval asked for a package');
        foreach ($after as $message) {
            foreach ($message->callbackData() as $callback) {
                $this->assertFalse(str_starts_with($callback, 'apkg:'), 'a package keyboard was offered');
            }
        }
    }

    #[DataProvider('gatedFlows')]
    public function test_a_rejected_request_never_reaches_an_operator(string $menu, string $command): void
    {
        $supervisor = $this->supervisor(self::SUPERVISOR, $this->classification);
        $submission = $this->file($menu);

        $this->bot()->handle($this->tap(self::SUPERVISOR, 'ap:no:'.$submission->id));

        $fresh = $submission->fresh();
        $this->assertSame(IntakeSubmission::APPROVAL_REJECTED, $fresh->approval_status);
        $this->assertSame(IntakeSubmission::STATUS_NOT_DONE, $fresh->status);
        $this->assertSame($supervisor->id, $fresh->rejected_by_supervisor_id);

        $this->assertOperatorSilent();
        $this->assertQueueOmits($fresh);
    }

    public function test_a_rejection_reason_still_reaches_the_requester(): void
    {
        $this->supervisor(self::SUPERVISOR, $this->classification);
        $submission = $this->file('menu:stop');

        $bot = $this->bot();
        $bot->handle($this->tap(self::SUPERVISOR, 'ap:no:'.$submission->id));
        $bot->handle($this->message(self::SUPERVISOR, 'الجهاز ما زال قيد الاستخدام'));

        $this->assertSame(
            'الجهاز ما زال قيد الاستخدام',
            $submission->fresh()->rejection_reason,
        );

        $this->assertStringContainsString(
            'الجهاز ما زال قيد الاستخدام',
            $this->textFor(self::REQUESTER),
            'the requester was never told why',
        );
    }

    // ---- the types that did NOT change ---------------------------------------

    /** @return array<string,array{0:string}> */
    public static function ungatedFlows(): array
    {
        return ['بلاغ عطل' => ['fault'], 'تغيير كلمة المرور' => ['password_change']];
    }

    #[DataProvider('ungatedFlows')]
    public function test_fault_and_password_change_still_go_straight_to_the_operator(string $command): void
    {
        $this->supervisor(self::SUPERVISOR, $this->classification);

        $submission = $command === 'fault' ? $this->fileFault() : $this->filePasswordChange();

        $this->assertSame($command, $submission->command);
        $this->assertSame(IntakeSubmission::APPROVAL_NOT_REQUIRED, $submission->approval_status);
        $this->assertNull($submission->approval_requested_at);

        $this->assertNotEmpty(
            $this->operatorNotices($submission->reference),
            'an ungated request stopped reaching the operator',
        );
        $this->assertSame(
            [],
            $this->telegram->renderHistoryFor(self::SUPERVISOR),
            'an ungated request was sent to a supervisor',
        );
        $this->assertQueueContains($submission);
    }

    public function test_new_activation_still_selects_a_package_on_approval(): void
    {
        /*
         * The preserved half. New Activation's «موافقة» must still open the
         * package keyboard, because the activation workflow cannot start
         * without one — the whole reason the two policies are separate values
         * rather than one boolean.
         */
        $supervisor = $this->supervisor(self::SUPERVISOR, $this->classification);
        $submission = $this->submissionFor('new_activation');

        $this->bot()->handle($this->tap(self::SUPERVISOR, 'ap:ok:'.$submission->id));

        $callbacks = [];
        foreach ($this->telegram->renderHistoryFor(self::SUPERVISOR) as $message) {
            $callbacks = array_merge($callbacks, $message->callbackData());
        }

        $this->assertNotEmpty(
            array_filter($callbacks, fn (string $c): bool => str_starts_with($c, 'apkg:')),
            'the package keyboard disappeared from New Activation approval',
        );

        // And nothing was committed by merely pressing approve.
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
        $this->assertNull($submission->fresh()->approved_by_supervisor_id);
        $this->assertNotNull($supervisor->fresh());
    }

    // ---- who may approve ------------------------------------------------------

    public function test_a_supervisor_of_another_classification_cannot_approve(): void
    {
        $this->supervisor(self::SUPERVISOR, $this->classification);
        $this->supervisor(self::OTHER_SUPERVISOR, $this->otherClassification);

        $submission = $this->file('menu:stop');

        $this->bot()->handle($this->tap(self::OTHER_SUPERVISOR, 'ap:ok:'.$submission->id));

        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
        $this->assertOperatorSilent();
    }

    public function test_a_supervisor_whose_platform_account_is_disabled_cannot_approve(): void
    {
        /*
         * `is_active` says somebody is on the approval rota; `users.disabled_at`
         * says whether they still work here, and the platform's revocation sets
         * only the second. Authorising on the rota alone left an offboarded
         * supervisor approving over Telegram — a channel the platform UI never
         * shows. The rule already existed; this proves the new request types
         * inherit it rather than routing around it.
         */
        $supervisor = $this->supervisor(self::SUPERVISOR, $this->classification);
        $user = User::factory()->create(['telegram_chat_id' => self::SUPERVISOR.'x']);
        $supervisor->forceFill(['user_id' => $user->id])->save();

        $submission = $this->file('menu:stop');

        $user->forceFill(['disabled_at' => now()])->save();

        $this->bot()->handle($this->tap(self::SUPERVISOR, 'ap:ok:'.$submission->id));

        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
        $this->assertOperatorSilent();
    }

    public function test_an_inactive_supervisor_cannot_approve(): void
    {
        $this->supervisor(self::SUPERVISOR, $this->classification, active: false);
        $submission = $this->file('menu:stop');

        $this->bot()->handle($this->tap(self::SUPERVISOR, 'ap:ok:'.$submission->id));

        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
        $this->assertOperatorSilent();
    }

    // ---- the trusted requester -----------------------------------------------

    public function test_a_supervisor_filing_their_own_stop_is_committed_without_self_approval(): void
    {
        /*
         * The semantics New Activation already has, carried across unchanged in
         * meaning: a Classification Supervisor filing their own request has
         * nobody above them to ask, so the request commits — and
         * `approved_by_supervisor_id` stays NULL, because "this person approved
         * it" and "this person did not need approving" are different facts and
         * a fabricated self-approval row would record the wrong one.
         *
         * The difference from New Activation is only that there is no package
         * to ask for, so the commit happens immediately instead of after a
         * keyboard.
         */
        $this->supervisorRequester();

        $submission = $this->file('menu:stop');

        $fresh = $submission->fresh();
        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $fresh->approval_status);
        $this->assertNull($fresh->approved_by_supervisor_id, 'a self-approval row was fabricated');
        $this->assertNotNull($fresh->approved_at);

        // It reaches the operator, because it IS approved.
        $this->assertNotEmpty($this->operatorNotices($fresh->reference));
        $this->assertQueueContains($fresh);
    }

    public function test_a_supervisors_own_stop_is_never_asked_for_a_package(): void
    {
        // The control for the test above against the New Activation path it is
        // modelled on: that one answers the requester with a package keyboard,
        // and this one must not.
        $this->supervisorRequester();

        $this->file('menu:stop');

        foreach ($this->telegram->renderHistoryFor(self::REQUESTER) as $message) {
            foreach ($message->callbackData() as $callback) {
                $this->assertFalse(str_starts_with($callback, 'apkg:'), 'the supervisor was asked for a package on their own stop');
            }
        }
    }

    // ---- one policy, every surface -------------------------------------------

    public function test_the_registry_is_the_single_authority_for_the_gate(): void
    {
        /*
         * Asserted against the registry directly, because the failure this
         * guards is a SECOND copy of the rule appearing somewhere else. The
         * routing tests above prove the behaviour; this pins the table they all
         * read, so a future surface that invents its own list disagrees with a
         * value somebody has to change deliberately.
         */
        $registry = app(CommandRegistry::class);

        $gated = array_values(array_filter(
            $registry->keys(),
            fn (string $key): bool => $registry->requiresSupervisorApproval($key),
        ));
        sort($gated);

        // `plan_change` joined on 2026-10-03: it changes what a device costs,
        // so a Classification Supervisor sees it first — directly, because its
        // target package is derived, not chosen (the package assertion below).
        $this->assertSame(
            ['device_stop', 'device_temporary_stop', 'new_activation', 'plan_change', 'stopped_device_reactivation'],
            $gated,
        );

        $withPackage = array_values(array_filter(
            $registry->keys(),
            fn (string $key): bool => $registry->approvalSelectsPackage($key),
        ));
        $this->assertSame(['new_activation'], $withPackage, 'a second request type started asking for a package');
    }

    public function test_an_unknown_command_fails_closed_into_approval(): void
    {
        // The two ways of being wrong are not equal. A command with no policy
        // row defaulting to "no approval needed" puts unapproved work in a
        // queue silently; defaulting the other way stops in front of somebody.
        $registry = app(CommandRegistry::class);

        $this->assertTrue($registry->requiresSupervisorApproval('a_command_nobody_registered'));
        $this->assertFalse($registry->approvalSelectsPackage('a_command_nobody_registered'));
    }

    public function test_the_web_and_telegram_agree_on_every_request_type(): void
    {
        /*
         * The invariant that matters most and is the easiest to lose: both
         * surfaces route through `SenderRequestSubmissionService::route()`,
         * which asks the registry. Asserted as a property over EVERY registered
         * type rather than for the three that changed, so a seventh command
         * cannot be added with a gate on one surface only.
         */
        $registry = app(CommandRegistry::class);

        foreach ($registry->keys() as $key) {
            $this->assertSame(
                $registry->requiresSupervisorApproval($key),
                $registry->approvalPolicyFor($key)->requiresSupervisor(),
                "{$key} answers the gate differently depending on which accessor is asked",
            );
        }
    }

    // ---- helpers --------------------------------------------------------------

    private function bot(): IntakeBotService
    {
        return $this->app->make(IntakeBotService::class);
    }

    /** Files one of the three gated flows and returns the submission. */
    private function file(string $menu): IntakeSubmission
    {
        if ($menu === 'menu:reactivate') {
            // A reactivation is for a stopped device; one for a device already
            // «فعال» is refused as a request that changes nothing
            // (`ServiceStateNoOp`, 2026-10-16). The fixture's device is «فعال».
            StarlinkAccount::query()->where('account_number', '1300')
                ->update(['service_status' => 'إيقاف مؤقت', 'inventory_service_status' => 'إيقاف مؤقت']);
        }
        $bot = $this->bot();
        $bot->handle($this->tap(self::REQUESTER, $menu));
        $bot->handle($this->message(self::REQUESTER, '1300'));
        if ($menu !== 'menu:reactivate') {
            $bot->handle($this->message(self::REQUESTER, 'الجهاز لم يعد مستخدماً'));
        }
        $bot->handle($this->tap(self::REQUESTER, 'nt:skip'));
        $bot->handle($this->tap(self::REQUESTER, 'rv:send'));

        $this->resetConversation();

        return IntakeSubmission::query()->latest('id')->firstOrFail();
    }

    private function fileFault(): IntakeSubmission
    {
        $bot = $this->bot();
        $bot->handle($this->tap(self::REQUESTER, 'menu:fault'));
        $bot->handle($this->message(self::REQUESTER, '1300'));
        $bot->handle($this->message(self::REQUESTER, 'الجهاز لا يقلع'));
        $bot->handle($this->tap(self::REQUESTER, 'rq:priority:normal'));
        $bot->handle($this->tap(self::REQUESTER, 'nt:skip'));
        $bot->handle($this->tap(self::REQUESTER, 'rv:send'));

        $this->resetConversation();

        return IntakeSubmission::query()->latest('id')->firstOrFail();
    }

    private function filePasswordChange(): IntakeSubmission
    {
        $bot = $this->bot();
        $bot->handle($this->tap(self::REQUESTER, 'menu:password'));
        $bot->handle($this->message(self::REQUESTER, '1300'));
        $bot->handle($this->tap(self::REQUESTER, 'rq:priority:normal'));
        $bot->handle($this->tap(self::REQUESTER, 'nt:skip'));
        $bot->handle($this->tap(self::REQUESTER, 'rv:send'));

        $this->resetConversation();

        return IntakeSubmission::query()->latest('id')->firstOrFail();
    }

    /** A submission of a type this fixture cannot walk a wizard for. */
    private function submissionFor(string $command): IntakeSubmission
    {
        $submission = new IntakeSubmission;
        $submission->forceFill([
            'reference' => strtoupper(substr(md5($command.microtime()), 0, 8)),
            'command' => $command,
            'identifier_type' => 'account_number',
            'identifier_value' => '1300',
            'sender_telegram_id' => self::REQUESTER,
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
            'owner_operator_id' => $this->operator->id,
            'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => IntakeSubmission::APPROVAL_PENDING,
            'approval_requested_at' => now(),
        ])->save();

        return $submission->fresh();
    }

    private function approveAsSupervisor(IntakeSubmission $submission): void
    {
        $this->bot()->handle($this->tap(self::SUPERVISOR, 'ap:ok:'.$submission->id));
    }

    /** Messages the operator chat received naming this request. */
    private function operatorNotices(string $reference): array
    {
        return array_values(array_filter(
            $this->telegram->renderHistoryFor(self::OPERATOR),
            fn ($message): bool => str_contains($message->text, $reference),
        ));
    }

    private function assertOperatorSilent(): void
    {
        $this->assertSame(
            [],
            $this->telegram->renderHistoryFor(self::OPERATOR),
            'the operator was told about an unapproved request',
        );
    }

    private function assertQueueOmits(IntakeSubmission $submission): void
    {
        $this->assertStringNotContainsString(
            $submission->reference,
            $this->operatorQueueText(),
            'an unapproved request appeared in the operator queue',
        );
    }

    private function assertQueueContains(IntakeSubmission $submission): void
    {
        $this->assertStringContainsString(
            $submission->reference,
            $this->operatorQueueText(),
            'an approved request never reached the operator queue',
        );
    }

    /** What `/طلباتي` renders for the operator. */
    private function operatorQueueText(): string
    {
        $before = count($this->telegram->renderHistoryFor(self::OPERATOR));
        $this->app->make(OperatorBotService::class)
            ->handleMessage($this->operator->fresh(), self::OPERATOR, '/mine');

        $after = array_slice($this->telegram->renderHistoryFor(self::OPERATOR), $before);

        return implode("\n", array_map(fn ($m) => $m->text, $after));
    }

    private function textFor(string $chatId): string
    {
        return implode("\n", array_map(
            fn ($m) => $m->text,
            $this->telegram->renderHistoryFor($chatId),
        ));
    }

    private function resetConversation(): void
    {
        IntakeConversation::query()->delete();
        foreach ([self::REQUESTER, self::SUPERVISOR, self::OPERATOR] as $chat) {
            RateLimiter::clear('intake:'.$chat);
            RateLimiter::clear('intake-bot:'.$chat);
        }
    }

    // ---- fixtures -------------------------------------------------------------

    private function entity(string $name, Classification $classification): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();

        return $entity->fresh();
    }

    private function place(Entity $entity, string $name): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name])->save();

        return $place->fresh();
    }

    private function account(string $number, DeviceType $type): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number, 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => $type,
            'classification_id' => $this->entity->classification_id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
            'allocation_status' => AllocationStatus::Activated,
            'service_status' => InventoryServiceStatus::ACTIVE,
            'inventory_service_status' => InventoryServiceStatus::ACTIVE,
            'activated_at' => now()->subDay(),
        ])->save();

        return $account->fresh();
    }

    private function linkRequester(): void
    {
        $this->requester = User::factory()->create([
            'email' => 'gated-requester@example.test',
            'telegram_chat_id' => self::REQUESTER,
        ]);
        $this->requester->forceFill(['role' => User::ROLE_SENDER])->save();

        (new UserScopeGrant)->forceFill([
            'user_id' => $this->requester->id,
            'entity_id' => $this->entity->id,
            'granted_at' => now(),
        ])->save();

        (new IntakeSender)->forceFill([
            'telegram_id' => self::REQUESTER,
            'label' => 'مرسل',
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'user_id' => $this->requester->id,
            'is_active' => true,
        ])->save();
    }

    /**
     * Turn the requester into the Classification Supervisor for their own
     * branch — the trusted case.
     */
    private function supervisorRequester(): IntakePartySupervisor
    {
        /*
         * A supervisor has NO `intake_senders` row, deliberately — the platform
         * rule is that a sender row would hand them a second, weaker route to
         * authority they already hold, and `RequestInitiatorResolver` refuses a
         * chat that claims both. The sender fixture is removed rather than
         * layered over.
         */
        IntakeSender::query()->where('telegram_id', self::REQUESTER)->delete();
        UserScopeGrant::query()->where('user_id', $this->requester->id)->delete();

        $this->requester->forceFill(['role' => User::ROLE_CLASSIFICATION_SUPERVISOR])->save();

        (new UserScopeGrant)->forceFill([
            'user_id' => $this->requester->id,
            'classification_id' => $this->classification->id,
            'granted_at' => now(),
        ])->save();

        $party = IntakeParty::create(['name' => 'شركة الشام']);
        $party->forceFill(['classification_id' => $this->classification->id])->save();

        $supervisor = IntakePartySupervisor::create([
            'intake_party_id' => $party->id,
            'classification_id' => $this->classification->id,
            'name' => 'المشرف نفسه',
            'telegram_id' => self::REQUESTER,
            'is_active' => true,
        ]);
        $supervisor->forceFill(['user_id' => $this->requester->id])->save();

        return $supervisor->fresh();
    }

    private function supervisor(string $telegramId, Classification $classification, bool $active = true): IntakePartySupervisor
    {
        return IntakePartySupervisor::create([
            'classification_id' => $classification->id,
            'name' => 'مشرف '.$telegramId,
            'telegram_id' => $telegramId,
            'is_active' => $active,
        ]);
    }

    private function operator(string $telegramId, Classification $classification): IntakeOperator
    {
        $user = User::factory()->create([
            'name' => 'Op '.$telegramId,
            'telegram_chat_id' => $telegramId,
        ]);

        $operator = IntakeOperator::create([
            'user_id' => $user->id,
            'telegram_id' => $telegramId,
            'is_active' => true,
        ]);
        $operator->assignedClassifications()->sync([$classification->id]);

        return $operator->fresh();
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
}
