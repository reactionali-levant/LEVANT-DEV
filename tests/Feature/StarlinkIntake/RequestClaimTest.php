<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeRequestOffer;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Claim\RequestClaimService;
use App\Modules\StarlinkIntake\Services\Claim\RequestOwnershipReleaseService;
use App\Modules\StarlinkIntake\Services\Conversion\RequestConversionService;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\IntakeRoutingService;
use App\Modules\StarlinkIntake\Services\Lifecycle\CompletionCardService;
use App\Modules\StarlinkIntake\Services\Lifecycle\RequestCompletionService;
use App\Modules\StarlinkIntake\Services\OperatorBotService;
use App\Modules\StarlinkIntake\Services\SubmissionStatusService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use App\Platform\Audit\AuditEvent;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\Support\Telegram\RenderedTelegramMessage;
use Tests\TestCase;

/**
 * «📌 حجز الطلب» (owner, 2026-10-22): where several Operators serve a request's
 * Classification it is filed with no owner, offered to each of them, and the
 * first to claim it owns it — on Telegram or on the web, which race through
 * the one `RequestClaimService`. Until then nobody works it; after, only the
 * claimant does, and the other Operators' cards leave their phones.
 *
 * The two-process race itself is `MySqlRequestClaimConcurrencyTest`; this file
 * is the rule on SQLite, one press at a time.
 */
final class RequestClaimTest extends TestCase
{
    use EnrolsTwoFactor;
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private const FIRST = '7101';

    private const SECOND = '7102';

    private const OUTSIDER = '7103';

    private Classification $alpha;

    private IntakeOperator $first;

    private IntakeOperator $second;

    private IntakeOperator $outsider;

    private FakeIntakeTelegramClient $telegram;

    protected function setUp(): void
    {
        parent::setUp();

        $this->alpha = Classification::create(['name' => 'ألفا']);
        $beta = Classification::create(['name' => 'بيتا']);
        $this->first = $this->operator(self::FIRST, $this->alpha);
        $this->second = $this->operator(self::SECOND, $this->alpha);
        $this->outsider = $this->operator(self::OUTSIDER, $beta);
        $this->telegram = $this->fakeIntakeTelegram();
    }

    // ---- offered, and nobody's work until claimed ----------------------------------

    public function test_an_unowned_request_is_offered_to_each_operator_with_only_the_claim_button(): void
    {
        $request = $this->offered();

        foreach ([self::FIRST, self::SECOND] as $chat) {
            $card = $this->telegram->lastRendered($chat);
            $this->assertNotNull($card, "chat {$chat} was not offered the request");
            $this->assertStringContainsString($request->reference, $card->text);
            $this->assertSame(["cl:{$request->id}"], $this->actionCallbacks($card), 'a work button before ownership');
        }
        $this->assertSame([], $this->telegram->renderHistoryFor(self::OUTSIDER), 'offered outside its Classification');
        $this->assertSame(
            [(int) $this->first->id, (int) $this->second->id],
            IntakeRequestOffer::query()->where('submission_id', $request->id)->where('state', IntakeRequestOffer::STATE_OPEN)
                ->orderBy('operator_id')->pluck('operator_id')->map(fn ($id): int => (int) $id)->all(),
        );
    }

    /** @return array<string,array{0:string}> */
    public static function workButtons(): array
    {
        return [
            'status' => ['st:done:%d:0'],
            'completion' => ['cf:done:%d'],
            'conversion' => ['cv:%d:0'],
            'supplier handoff' => ['oh:m:%d:0'],
        ];
    }

    #[DataProvider('workButtons')]
    public function test_no_work_button_acts_on_an_unclaimed_request(string $button): void
    {
        $request = $this->offered();
        $drawn = count($this->telegram->renderHistoryFor(self::FIRST));

        $this->press(self::FIRST, sprintf($button, $request->id));

        // Nothing opened either — no target list, no handoff reasons, no card.
        $this->assertCount($drawn, $this->telegram->renderHistoryFor(self::FIRST), 'a work step opened before the claim');
        $fresh = $request->fresh();
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $fresh->status);
        $this->assertNull($fresh->owner_operator_id);
        $this->assertSame(0, (int) $fresh->command_revision);
        $this->assertDatabaseMissing('intake_completion_drafts', ['submission_id' => $request->id]);
        $this->assertDatabaseMissing('intake_supplier_handoffs', ['submission_id' => $request->id]);

        // The control: the same button, once the request is theirs, acts.
        $this->press(self::FIRST, "cl:{$request->id}");
        $this->press(self::FIRST, sprintf('st:done:%d:0', $request->id));
        $this->assertDatabaseHas('intake_completion_drafts', ['submission_id' => $request->id]);
    }

    public function test_a_note_waits_for_the_claim_too(): void
    {
        $request = $this->offered();

        $this->say(self::FIRST, '/note '.$request->reference);
        $this->assertDatabaseMissing('intake_conversations', ['telegram_id' => self::FIRST, 'command' => 'operator_note']);

        $this->press(self::FIRST, "cl:{$request->id}");
        $this->say(self::FIRST, '/note '.$request->reference);
        $this->assertDatabaseHas('intake_conversations', ['telegram_id' => self::FIRST, 'command' => 'operator_note']);
    }

    // ---- the first claim wins --------------------------------------------------------

    public function test_the_first_claim_owns_it_and_the_other_card_is_deleted(): void
    {
        $request = $this->offered();
        $firstCard = $this->telegram->lastRendered(self::FIRST);
        $secondCard = $this->telegram->lastRendered(self::SECOND);

        $this->press(self::FIRST, "cl:{$request->id}", $firstCard->messageId);

        $this->assertSame((int) $this->first->id, (int) $request->fresh()->owner_operator_id);
        $claimed = AuditEvent::where('action', 'intake.request.claimed')->sole();
        $this->assertSame((int) $request->id, (int) $claimed->metadata['submission_id']);
        $this->assertSame((int) $this->first->id, (int) $claimed->metadata['operator_id']);
        $this->assertSame(app(IntakeMessageCatalog::class)->claimSucceeded(), $this->telegram->lastCallbackAcknowledgement()['text'] ?? null);

        // The claimant's card is now their working card…
        $working = $this->telegram->lastRendered(self::FIRST);
        $this->assertTrue($working->isEdit());
        $this->assertSame($firstCard->messageId, $working->messageId);
        $this->assertContains("st:done:{$request->id}:0", $working->callbackData());
        $this->assertNotContains("cl:{$request->id}", $working->callbackData());

        // …and the other Operator's is gone from their phone.
        $this->assertContains([self::SECOND, $secondCard->messageId], $this->telegram->deletedMessages());
        $this->assertSame(IntakeRequestOffer::STATE_CLAIMED, $this->offerOf($this->first, $request)->state);
        $this->assertSame(IntakeRequestOffer::STATE_RETIRED, $this->offerOf($this->second, $request)->state);
    }

    public function test_a_stale_press_is_told_another_operator_has_it_and_changes_nothing(): void
    {
        $request = $this->offered();
        $secondCard = $this->telegram->lastRendered(self::SECOND);
        $this->press(self::FIRST, "cl:{$request->id}");

        $this->press(self::SECOND, "cl:{$request->id}", $secondCard->messageId);

        $this->assertSame((int) $this->first->id, (int) $request->fresh()->owner_operator_id, 'the loser overwrote the winner');
        $this->assertSame('تم حجز الطلب من مشغّل آخر.', $this->telegram->lastCallbackAcknowledgement()['text'] ?? null);
        $refused = AuditEvent::where('action', 'intake.request.claim_refused')->sole();
        $this->assertSame('already_claimed', $refused->metadata['reason']);
        $this->assertSame((int) $this->second->id, (int) $refused->metadata['operator_id']);
        $this->assertSame(1, AuditEvent::where('action', 'intake.request.claimed')->count());

        // The pressed card is a tombstone: no details, no buttons.
        $tombstone = $this->telegram->lastRendered(self::SECOND);
        $this->assertSame('تم حجز الطلب من مشغّل آخر.', $tombstone->text);
        $this->assertSame([], $tombstone->callbackData());
    }

    public function test_a_card_telegram_will_not_delete_becomes_a_tombstone_without_details(): void
    {
        $request = $this->offered();
        $secondCard = $this->telegram->lastRendered(self::SECOND);
        $this->telegram->failDeletes();

        $this->press(self::FIRST, "cl:{$request->id}");

        $this->assertSame([], $this->telegram->deletedMessages());
        $tombstone = $this->telegram->lastRendered(self::SECOND);
        $this->assertTrue($tombstone->isEdit());
        $this->assertSame($secondCard->messageId, $tombstone->messageId);
        $this->assertSame(app(IntakeMessageCatalog::class)->claimTakenByAnother(), $tombstone->text);
        $this->assertStringNotContainsString($request->reference, $tombstone->text);
        $this->assertSame([], $tombstone->callbackData());
        $this->assertSame(IntakeRequestOffer::STATE_RETIRED, $this->offerOf($this->second, $request)->state);
    }

    /**
     * A card that could be neither deleted nor edited stays on the phone, and
     * is recorded so. It is inert: the claim is decided under the lock, not by
     * the card.
     */
    public function test_a_card_that_could_not_be_retired_is_recorded_and_still_refused(): void
    {
        $request = $this->offered();
        $this->telegram->failDeletes();
        $this->telegram->failEditsAsUneditable();

        $this->press(self::FIRST, "cl:{$request->id}");

        $this->assertSame(IntakeRequestOffer::STATE_RETIRE_FAILED, $this->offerOf($this->second, $request)->state);
        $this->press(self::SECOND, "cl:{$request->id}");
        $this->assertSame((int) $this->first->id, (int) $request->fresh()->owner_operator_id);
        $this->press(self::SECOND, "st:done:{$request->id}:0");
        $this->assertDatabaseMissing('intake_completion_drafts', ['submission_id' => $request->id]);
    }

    public function test_after_the_claim_only_the_claimant_works_it(): void
    {
        $request = $this->offered();
        $this->press(self::FIRST, "cl:{$request->id}");

        $this->press(self::SECOND, "st:done:{$request->id}:0");
        $this->assertDatabaseMissing('intake_completion_drafts', ['submission_id' => $request->id]);
        $this->assertSame('claimed_by_another', AuditEvent::where('action', 'intake.submission.callback_denied')->latest('id')->first()?->metadata['reason']);

        $this->press(self::FIRST, "st:done:{$request->id}:0");
        $this->press(self::FIRST, "cf:done:{$request->id}");
        $this->assertSame(IntakeSubmission::STATUS_DONE, $request->fresh()->status);
    }

    /**
     * Each work service decides ownership itself — not only the bot's or the
     * web's guard in front of it, which a new caller would not pass through.
     * Called directly, each refuses the Classification's other Operator and,
     * as the control, acts for the owner.
     */
    public function test_every_work_service_refuses_an_operator_who_does_not_own_the_request(): void
    {
        $request = $this->unowned(['owner_operator_id' => $this->first->id]);

        $this->assertSame('forbidden', app(RequestConversionService::class)->refusalFor($this->second, $request->fresh(), 0));
        $this->assertNotSame('forbidden', app(RequestConversionService::class)->refusalFor($this->first, $request->fresh(), 0));

        $this->assertFalse(app(CompletionCardService::class)->capture($this->second, self::SECOND, CompletionCardService::STEP_CUSTOMER, $request->id, 'تم'));
        $this->assertDatabaseMissing('intake_completion_drafts', ['submission_id' => $request->id]);
        $this->assertTrue(app(CompletionCardService::class)->capture($this->first, self::FIRST, CompletionCardService::STEP_CUSTOMER, $request->id, 'تم'));

        try {
            app(SubmissionStatusService::class)->change($this->second->user, $request->fresh(), null, 'ليست ملاحظته', true);
            $this->fail('another Operator wrote the note');
        } catch (AuthorizationException) {
        }
        $this->assertNull($request->fresh()->note);
        app(SubmissionStatusService::class)->change($this->first->user, $request->fresh(), null, 'ملاحظة المالك', true);
        $this->assertSame('ملاحظة المالك', $request->fresh()->note);

        $this->assertNull(app(RequestCompletionService::class)->complete($this->second, $request->fresh(), IntakeSubmission::STATUS_NOT_DONE));
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $request->fresh()->status);
        $this->assertNotNull(app(RequestCompletionService::class)->complete($this->first, $request->fresh(), IntakeSubmission::STATUS_NOT_DONE));
        $this->assertSame(IntakeSubmission::STATUS_NOT_DONE, $request->fresh()->status);
    }

    /**
     * «رجوع» on the conversion picker redraws the request's card before any
     * service is asked, so the flow's own owner check is what keeps another
     * Operator's request out of a chat it was pressed from.
     */
    public function test_a_forged_conversion_back_button_draws_nothing_of_another_operators_request(): void
    {
        $request = $this->unowned(['owner_operator_id' => $this->first->id]);

        $this->press(self::SECOND, "cvx:{$request->id}:0");

        $this->assertSame([], $this->telegram->renderHistoryFor(self::SECOND));

        // The control: the owner's own «رجوع» redraws their card.
        $this->press(self::FIRST, "cvx:{$request->id}:0");
        $this->assertStringContainsString($request->reference, (string) $this->telegram->lastRendered(self::FIRST)?->text);
    }

    public function test_pressing_ones_own_claim_again_changes_nothing(): void
    {
        $request = $this->offered();
        $this->press(self::FIRST, "cl:{$request->id}");
        $this->press(self::FIRST, "cl:{$request->id}");

        $this->assertSame((int) $this->first->id, (int) $request->fresh()->owner_operator_id);
        $this->assertSame(1, AuditEvent::where('action', 'intake.request.claimed')->count());
        $this->assertSame(0, AuditEvent::where('action', 'intake.request.claim_refused')->count());
    }

    // ---- who may claim, and what --------------------------------------------------

    public function test_an_operator_outside_the_classification_cannot_claim(): void
    {
        $request = $this->offered();

        $this->press(self::OUTSIDER, "cl:{$request->id}");

        $this->assertNull($request->fresh()->owner_operator_id);
        $this->assertSame('claim_forbidden', AuditEvent::where('action', 'intake.submission.callback_denied')->sole()->metadata['reason']);
        $this->assertSame([], $this->telegram->renderHistoryFor(self::OUTSIDER), 'the request was drawn into their chat');
    }

    public function test_a_switched_off_operator_or_a_disabled_user_cannot_claim(): void
    {
        $request = $this->offered();
        $claims = app(RequestClaimService::class);

        $this->first->forceFill(['is_active' => false])->save();
        $this->assertSame(RequestClaimService::FORBIDDEN, $claims->claim($this->first->fresh(), $request->id)['outcome']);

        $this->second->user->forceFill(['disabled_at' => now()])->save();
        $this->assertSame(RequestClaimService::FORBIDDEN, $claims->claim($this->second->fresh(), $request->id)['outcome']);

        // An administrator's Operator row holds every Classification, and
        // switched off it still claims nothing.
        $admin = $this->operator('7104', $this->alpha);
        $admin->user->forceFill(['is_admin' => true, 'role' => User::ROLE_ADMIN])->save();
        $admin->forceFill(['is_active' => false])->save();
        $this->assertSame(RequestClaimService::FORBIDDEN, $claims->claim($admin->fresh(), $request->id)['outcome']);

        $this->assertNull($request->fresh()->owner_operator_id);
        $this->assertSame(0, AuditEvent::where('action', 'intake.request.claimed')->count());
    }

    /** @return array<string,array{0:array<string,mixed>}> */
    public static function unclaimable(): array
    {
        return [
            'New Activation' => [['command' => 'new_activation']],
            'awaiting its Supervisor' => [['approval_status' => IntakeSubmission::APPROVAL_PENDING]],
            'refused by its Supervisor' => [['approval_status' => IntakeSubmission::APPROVAL_REJECTED]],
            'finished' => [['status' => IntakeSubmission::STATUS_DONE]],
            'not done' => [['status' => IntakeSubmission::STATUS_NOT_DONE]],
        ];
    }

    /** @param array<string,mixed> $state */
    #[DataProvider('unclaimable')]
    public function test_only_actionable_operator_work_is_claimed(array $state): void
    {
        $request = $this->unowned();
        $request->forceFill($state)->save();

        $this->press(self::FIRST, "cl:{$request->id}", 4242);

        $this->assertNull($request->fresh()->owner_operator_id);
        $this->assertSame(0, AuditEvent::where('action', 'intake.request.claimed')->count());
        $this->assertSame(
            app(IntakeMessageCatalog::class)->claimNoLongerAvailable(),
            $this->telegram->lastCallbackAcknowledgement()['text'] ?? null,
        );
        $tombstone = $this->telegram->lastRendered(self::FIRST);
        $this->assertSame(4242, $tombstone->messageId);
        $this->assertSame([], $tombstone->callbackData());

        // The control: the same request, actionable, is claimed.
        $actionable = $this->unowned();
        $this->press(self::FIRST, "cl:{$actionable->id}");
        $this->assertSame((int) $this->first->id, (int) $actionable->fresh()->owner_operator_id);
    }

    public function test_an_operator_whose_classification_was_revoked_cannot_claim(): void
    {
        $request = $this->offered();
        $this->first->assignedClassifications()->detach($this->alpha->id);

        $this->press(self::FIRST, "cl:{$request->id}");

        $this->assertNull($request->fresh()->owner_operator_id);
        $this->assertSame(0, AuditEvent::where('action', 'intake.request.claimed')->count());

        // The control: the Operator still assigned claims it.
        $this->press(self::SECOND, "cl:{$request->id}");
        $this->assertSame((int) $this->second->id, (int) $request->fresh()->owner_operator_id);
    }

    public function test_a_request_awaiting_its_supervisor_is_claimed_once_approved(): void
    {
        $request = $this->unowned(['command' => 'device_stop', 'approval_status' => IntakeSubmission::APPROVAL_PENDING]);
        $claims = app(RequestClaimService::class);

        $this->assertSame(RequestClaimService::NOT_CLAIMABLE, $claims->claim($this->first, $request->id)['outcome']);

        $request->forceFill(['approval_status' => IntakeSubmission::APPROVAL_APPROVED])->save();
        $this->assertSame(RequestClaimService::CLAIMED, $claims->claim($this->first, $request->id)['outcome']);
        $this->assertSame((int) $this->first->id, (int) $request->fresh()->owner_operator_id);
    }

    public function test_a_request_with_the_supplier_is_not_claimed(): void
    {
        $request = $this->unowned();
        $this->activeHandoffOn($request);

        $this->assertSame(RequestClaimService::NOT_CLAIMABLE, app(RequestClaimService::class)->claim($this->first, $request->id)['outcome']);
        $this->assertNull($request->fresh()->owner_operator_id);
    }

    public function test_claiming_does_not_move_the_relay(): void
    {
        $this->first->forceFill(['relay_chat_id' => '-1007101', 'relay_enabled' => true])->save();
        $this->second->forceFill(['relay_chat_id' => '-1007102', 'relay_enabled' => true])->save();
        $routing = app(IntakeRoutingService::class);
        $before = array_column($routing->relayDestinationsFor($this->alpha->fresh()), 'chat_id');

        $request = $this->offered();
        $this->press(self::FIRST, "cl:{$request->id}");

        $this->assertSame(['-1007101', '-1007102'], $before);
        $this->assertSame($before, array_column($routing->relayDestinationsFor($this->alpha->fresh()), 'chat_id'));
    }

    // ---- /طلباتي ------------------------------------------------------------------

    public function test_mine_shows_owned_and_claimable_and_drops_what_another_claimed(): void
    {
        $owned = $this->unowned(['owner_operator_id' => $this->second->id]);
        $claimable = $this->unowned();
        $elsewhere = $this->unowned(['classification_id' => $this->outsider->assignedClassifications()->value('classifications.id')]);

        $this->say(self::SECOND, '/طلباتي');
        $texts = implode("\n", $this->telegram->renderedTexts(self::SECOND));
        $this->assertStringContainsString($owned->reference, $texts);
        $this->assertStringContainsString($claimable->reference, $texts);
        $this->assertStringNotContainsString($elsewhere->reference, $texts, 'another Classification\'s request offered');

        $this->press(self::FIRST, "cl:{$claimable->id}");
        $this->telegram->reset();
        $this->say(self::SECOND, '/طلباتي');
        $texts = implode("\n", $this->telegram->renderedTexts(self::SECOND));
        $this->assertStringContainsString($owned->reference, $texts);
        $this->assertStringNotContainsString($claimable->reference, $texts);
    }

    public function test_asking_for_another_operators_open_request_shows_nothing_of_it(): void
    {
        $open = $this->unowned(['owner_operator_id' => $this->first->id]);
        $finished = $this->unowned(['owner_operator_id' => $this->first->id, 'status' => IntakeSubmission::STATUS_DONE]);

        $this->say(self::SECOND, '/طلب '.$open->reference);
        $reply = $this->telegram->lastRendered(self::SECOND);
        $this->assertSame(app(IntakeMessageCatalog::class)->claimTakenByAnother(), $reply->text);
        $this->assertSame([], $reply->callbackData());

        // History is not a claim: a finished request of their Classification
        // still reads as it did, and acts on nothing.
        $this->say(self::SECOND, '/طلب '.$finished->reference);
        $card = $this->telegram->lastRendered(self::SECOND);
        $this->assertStringContainsString($finished->reference, $card->text);
        $this->assertSame([], $this->actionCallbacks($card));
    }

    // ---- release -------------------------------------------------------------------

    /** @return array<string,array{0:string,1:string}> */
    public static function releases(): array
    {
        return [
            'switched off' => ['switch_off', RequestOwnershipReleaseService::REASON_OPERATOR_INACTIVE],
            'removed' => ['remove', RequestOwnershipReleaseService::REASON_OPERATOR_REMOVED],
            'Classification taken away (Operators page)' => ['revoke_on_operator', RequestOwnershipReleaseService::REASON_ASSIGNMENT_REVOKED],
            'Classification taken away (Classification page)' => ['revoke_on_classification', RequestOwnershipReleaseService::REASON_ASSIGNMENT_REVOKED],
            'user disabled' => ['disable_user', RequestOwnershipReleaseService::REASON_USER_DISABLED],
        ];
    }

    /**
     * An owner who can no longer work it stops owning it — audited, offered to
     * the Classification's remaining Operator to claim, and never handed to
     * them: one Operator left still claims. A finished request keeps its owner.
     */
    #[DataProvider('releases')]
    public function test_losing_the_owner_releases_the_request_unowned(string $how, string $reason): void
    {
        $pending = $this->unowned(['owner_operator_id' => $this->first->id]);
        $finished = $this->unowned(['owner_operator_id' => $this->first->id, 'status' => IntakeSubmission::STATUS_DONE]);
        $admin = $this->freshAdminUser();
        // The Classification page's Operator detach is the EXPLICIT_ONLY
        // classifications key, which not even the admin role confers.
        DB::table('platform_user_permissions')->insert([
            'user_id' => $admin->id,
            'permission_id' => DB::table('platform_permissions')->where('key', PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE)->value('id'),
            'granted_by_user_id' => $admin->id, 'granted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->signInVerified($admin);
        match ($how) {
            'switch_off' => $this->patchJson("/api/platform/admin/intake/operators/{$this->first->id}", ['is_active' => false])->assertOk(),
            'remove' => $this->deleteJson("/api/platform/admin/intake/operators/{$this->first->id}")->assertOk(),
            'revoke_on_operator' => $this->putJson("/api/platform/admin/intake/operators/{$this->first->id}/classifications", ['classification_ids' => []])->assertOk(),
            'revoke_on_classification' => $this->deleteJson("/api/accounts/master-data/admin/classifications/{$this->alpha->id}/operators/{$this->first->id}")->assertOk(),
            'disable_user' => $this->postJson("/api/platform/admin/users/{$this->first->user_id}/disable")->assertOk(),
        };

        $this->assertNull($pending->fresh()->owner_operator_id, 'the request stayed with somebody who cannot work it');
        // A removed Operator row takes its id off history through the FK; every
        // other way keeps who finished it.
        if ($how !== 'remove') {
            $this->assertNotNull($finished->fresh()->owner_operator_id, 'a finished request lost its history');
        }
        // Only the pending request is released — never the finished one.
        $released = AuditEvent::where('action', 'intake.request.ownership_released')->sole();
        $this->assertSame((int) $pending->id, (int) $released->metadata['submission_id']);
        $this->assertSame($reason, $released->metadata['reason']);
        $this->assertSame((int) $admin->id, (int) $released->actor_user_id);

        // Offered to the one Operator left — to claim, not assigned.
        $this->assertSame(["cl:{$pending->id}"], $this->actionCallbacks($this->telegram->lastRendered(self::SECOND)));
        $this->press(self::SECOND, "cl:{$pending->id}");
        $this->assertSame((int) $this->second->id, (int) $pending->fresh()->owner_operator_id);
    }

    // ---- the web ----------------------------------------------------------------------

    public function test_the_web_lists_an_unclaimed_request_as_claimable_only(): void
    {
        $request = $this->unowned();

        $this->signInVerified($this->first->user);
        $row = $this->assignedRow($request);

        $this->assertNotNull($row, 'an unclaimed request of their Classification is missing');
        $this->assertTrue($row['capabilities']['can_claim']);
        foreach (['can_set_status', 'can_add_note', 'can_hand_off_to_supplier', 'can_withdraw_supplier_handoff'] as $capability) {
            $this->assertFalse($row['capabilities'][$capability], "{$capability} before ownership");
        }
        $this->assertSame([], $row['available_actions']);

        // And the server refuses the work anyway: not theirs is not found.
        $this->postJson("/api/platform/requests/{$request->id}/assigned", ['status' => IntakeSubmission::STATUS_NOT_DONE])->assertNotFound();
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $request->fresh()->status);
    }

    public function test_a_web_claim_wins_and_retires_the_telegram_cards(): void
    {
        $request = $this->offered();
        $secondCard = $this->telegram->lastRendered(self::SECOND);

        $this->signInVerified($this->first->user);
        $response = $this->postJson("/api/platform/requests/{$request->id}/claim")->assertOk();

        $this->assertSame((int) $request->id, $response->json('request.id'));
        $this->assertFalse($response->json('request.capabilities.can_claim'));
        $this->assertTrue($response->json('request.capabilities.can_set_status'));
        $this->assertSame((int) $this->first->id, (int) $request->fresh()->owner_operator_id);
        $this->assertContains([self::SECOND, $secondCard->messageId], $this->telegram->deletedMessages());

        // It leaves the other Operator's list, and their claim is refused.
        $this->signInVerified($this->second->user);
        $this->assertNull($this->assignedRow($request), 'still listed after somebody else claimed it');
        $this->postJson("/api/platform/requests/{$request->id}/claim")
            ->assertStatus(409)
            ->assertJsonPath('code', 'request_already_claimed');
        $this->postJson("/api/platform/requests/{$request->id}/assigned", ['status' => IntakeSubmission::STATUS_NOT_DONE])->assertNotFound();
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $request->fresh()->status);
        $this->assertSame((int) $this->first->id, (int) $request->fresh()->owner_operator_id);
    }

    public function test_the_web_refuses_what_is_not_claimable_and_hides_what_is_not_theirs(): void
    {
        $waiting = $this->unowned(['approval_status' => IntakeSubmission::APPROVAL_PENDING]);
        $open = $this->unowned();

        $this->signInVerified($this->first->user);
        $this->assertNull($this->assignedRow($waiting), 'a request awaiting its Supervisor is listed to claim');
        $this->assertNotNull($this->assignedRow($open));
        $this->postJson("/api/platform/requests/{$waiting->id}/claim")
            ->assertStatus(409)
            ->assertJsonPath('code', 'request_not_claimable');

        // Outside their Classifications it does not exist, and neither does a
        // request id nobody has.
        $this->signInVerified($this->outsider->user);
        $this->postJson("/api/platform/requests/{$open->id}/claim")->assertNotFound()->assertJsonPath('code', 'request_not_found');
        $this->postJson('/api/platform/requests/999999/claim')->assertNotFound()->assertJsonPath('code', 'request_not_found');
        $this->assertNull($this->assignedRow($open));
        $this->assertNull($open->fresh()->owner_operator_id);
        $this->assertNull($waiting->fresh()->owner_operator_id);
    }

    // ---- fixtures ---------------------------------------------------------------------

    private function operator(string $chat, Classification $classification): IntakeOperator
    {
        $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $user->forceFill(['telegram_chat_id' => $chat, 'telegram_linked_at' => now()])->save();
        $operator = IntakeOperator::create(['user_id' => $user->id, 'telegram_id' => $chat, 'is_active' => true]);
        $operator->assignedClassifications()->attach($classification->id);

        return $operator->fresh();
    }

    private function freshAdminUser(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
    }

    /** @param array<string,mixed> $attributes */
    private function unowned(array $attributes = []): IntakeSubmission
    {
        static $sequence = 0;
        $submission = new IntakeSubmission;
        $submission->forceFill(array_merge([
            'reference' => 'CLM'.str_pad((string) ++$sequence, 5, '0', STR_PAD_LEFT),
            'command' => 'fault',
            'identifier_type' => 'account_number',
            'identifier_value' => '1300',
            'sender_telegram_id' => '500',
            'classification_id' => $this->alpha->id,
            'owner_operator_id' => null,
            'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => IntakeSubmission::APPROVAL_NOT_REQUIRED,
            'payload' => ['problem' => 'الجهاز لا يقلع'],
        ], $attributes))->save();

        return $submission->fresh();
    }

    /** Filed unowned, and announced the way a filed request is. */
    private function offered(): IntakeSubmission
    {
        $request = $this->unowned();
        app(OperatorBotService::class)->notifyNewSubmission($request);

        return $request->fresh();
    }

    private function activeHandoffOn(IntakeSubmission $request): void
    {
        DB::table('intake_supplier_handoffs')->insert([
            'submission_id' => $request->id,
            'command_revision' => 0,
            'reason_code' => 'payment',
            'status' => 'active',
            'active_slot' => 1,
            'requested_by_user_id' => $this->first->user_id,
            'requested_by_operator_id' => $this->first->id,
            'action_token_hash' => str_repeat('a', 64),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function offerOf(IntakeOperator $operator, IntakeSubmission $request): IntakeRequestOffer
    {
        return IntakeRequestOffer::query()->where('submission_id', $request->id)->where('operator_id', $operator->id)->sole();
    }

    /** @return array<string,mixed>|null */
    private function assignedRow(IntakeSubmission $request): ?array
    {
        return collect($this->getJson('/api/platform/requests?view=assigned')->assertOk()->json('items'))
            ->firstWhere('id', $request->id);
    }

    /**
     * The buttons that act — everything but the copy buttons.
     *
     * @return list<string>
     */
    private function actionCallbacks(?RenderedTelegramMessage $card): array
    {
        return array_values(array_filter(
            $card?->callbackData() ?? [],
            static fn (string $data): bool => ! str_starts_with($data, 'cp:'),
        ));
    }

    private function press(string $chat, string $data, int $messageId = 555): void
    {
        app(IntakeBotService::class)->handle(['callback_query' => [
            'id' => 'cb'.random_int(1000, 999999),
            'from' => ['id' => (int) $chat],
            'message' => ['message_id' => $messageId, 'chat' => ['id' => (int) $chat]],
            'data' => $data,
        ]]);
    }

    private function say(string $chat, string $text): void
    {
        app(IntakeBotService::class)->handle(['message' => [
            'message_id' => random_int(1, 99999),
            'from' => ['id' => (int) $chat],
            'chat' => ['id' => (int) $chat, 'type' => 'private'],
            'text' => $text,
        ]]);
    }
}
