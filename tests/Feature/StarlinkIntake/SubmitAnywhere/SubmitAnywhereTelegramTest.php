<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake\SubmitAnywhere;

use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Models\IntakeCompletionDraft;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Approval\ApprovalCallback;
use App\Modules\StarlinkIntake\Services\EntityBound\ClassificationChoice;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestInitiatorResolver;
use App\Modules\StarlinkIntake\Services\EntityBound\SenderRequestSubmissionService;
use App\Modules\StarlinkIntake\Services\IntakeApprovalService;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\Telegram\CustomerCallback;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use App\Platform\Audit\AuditEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Intake\SubmitAnywhereFixture;
use Tests\TestCase;

/**
 * `starlink-intake.requests.submit-anywhere` through the real bot: what a
 * holder may file, and what happens to the request afterwards.
 *
 * The request belongs to the Classification it was filed into. Its approval,
 * its Operators and its group are that Classification's; the filer keeps the
 * authorship and gains no authority over it — a Supervisor does not approve
 * it, an Operator does not work it, and neither settles it as their own.
 */
final class SubmitAnywhereTelegramTest extends TestCase
{
    use RefreshDatabase;
    use SubmitAnywhereFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSubmitAnywhere();
    }

    // ---- J. downstream, everything is the destination's -------------------------------------

    public function test_a_senders_request_into_another_classification_is_that_classifications(): void
    {
        $this->assertNull($this->fileForAccount(self::SENDER, 'menu:fault', '2400'), 'filed without the permission');

        $this->grantAnywhere($this->sender);
        $request = $this->fileForAccount(self::SENDER, 'menu:fault', '2400');

        $this->assertNotNull($request);
        $this->assertSame(
            [$this->b->id, $this->eb->id, $this->pb1->id, $this->operatorRowB->id],
            [(int) $request->classification_id, (int) $request->entity_id, (int) $request->distribution_place_id, (int) $request->owner_operator_id],
        );
        // Filed by the actual person.
        $this->assertSame([$this->sender->id, self::SENDER], [(int) $request->created_by_user_id, (string) $request->sender_telegram_id]);

        // B's Operator, B's group; nothing actionable reaches A.
        $this->assertNotSame([], $this->messagesAbout(self::OPERATOR_B, $request));
        $this->assertContains("st:done:{$request->id}:0", $this->callbacksTo(self::OPERATOR_B));
        // The group's copy names the device, not the reference.
        $this->assertNotSame([], array_filter($this->telegram->renderedTexts(self::GROUP_B), fn (string $text): bool => str_contains($text, 'رقم الجهاز/المعرّف: 2400')));
        $this->assertSame([], $this->telegram->renderedTexts(self::GROUP_A));
        $this->assertSame([], $this->telegram->renderedTexts(self::OPERATOR_A));
        $this->assertSame([], $this->telegram->renderedTexts(self::SUPERVISOR_A));

        // Why they could: on the request's own audit row.
        $created = AuditEvent::query()->where('action', 'intake.request.created')->latest('id')->firstOrFail()->metadata;
        $this->assertSame(['explicit_anywhere', $this->b->id], [$created['submission_scope'] ?? null, $created['classification_id'] ?? null]);
    }

    public function test_a_gated_request_asks_the_destinations_supervisor_and_only_them(): void
    {
        $this->grantAnywhere($this->sender);
        $request = $this->fileForAccount(self::SENDER, 'menu:stop', '2400');

        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $request->approval_status);
        $this->assertContains(ApprovalCallback::approve($request), $this->callbacksTo(self::SUPERVISOR_B));
        $this->assertSame([], $this->messagesAbout(self::SUPERVISOR_A, $request));

        // A's Supervisor pressing B's card decides nothing.
        $this->pressAs(self::SUPERVISOR_A, ApprovalCallback::approve($request));
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $request->fresh()->approval_status);
        $this->assertSame([], $this->messagesAbout(self::OPERATOR_B, $request), 'Operator work before its approval');

        $this->pressAs(self::SUPERVISOR_B, ApprovalCallback::approve($request));
        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $request->fresh()->approval_status);
        $this->assertContains("st:done:{$request->id}:0", $this->callbacksTo(self::OPERATOR_B));
        $this->assertNotContains("st:done:{$request->id}:0", $this->callbacksTo(self::OPERATOR_A));
    }

    // ---- D. a Supervisor files there, and does not approve there ----------------------------

    public function test_a_supervisors_request_elsewhere_is_not_settled_as_their_own(): void
    {
        $this->grantAnywhere($this->supervisorA);
        $request = $this->fileForAccount(self::SUPERVISOR_A, 'menu:stop', '2400');

        $this->assertNotNull($request);
        $this->assertSame($this->b->id, (int) $request->classification_id);
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $request->approval_status, 'a Supervisor approved their own request in another Classification');
        $this->assertContains(ApprovalCallback::approve($request), $this->callbacksTo(self::SUPERVISOR_B));
        $this->assertNotContains(ApprovalCallback::approve($request), $this->callbacksTo(self::SUPERVISOR_A));

        $this->pressAs(self::SUPERVISOR_A, ApprovalCallback::approve($request));
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $request->fresh()->approval_status);

        // The control: their own Classification's stop still settles as theirs.
        $own = $this->fileForAccount(self::SUPERVISOR_A, 'menu:stop', '1300');
        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $own->approval_status);
        $this->assertNull($own->approved_by_supervisor_id);
    }

    /**
     * The commit itself, under the request lock, asks the same policy — not
     * only the routing in front of it. Reached directly, it refuses a request
     * the Supervisor filed elsewhere and commits one they filed at home.
     */
    public function test_the_direct_commit_refuses_a_request_outside_the_initiators_own_scope(): void
    {
        $this->grantAnywhere($this->supervisorA);
        $elsewhere = $this->fileForAccount(self::SUPERVISOR_A, 'menu:stop', '2400');
        $identity = app(RequestInitiatorResolver::class)->fromUser($this->supervisorA)['identity'];
        $home = app(SenderRequestSubmissionService::class)->submit(
            $identity,
            'device_stop',
            ['identifier_type' => 'account_number', 'identifier_value' => '1300', 'payload' => ['stop_reason' => 'لم يعد مستخدماً']],
            null,
            null,
            SenderRequestSubmissionService::SOURCE_TELEGRAM,
            deferApprovalRequest: true,
        )['submission'];

        $this->assertSame('denied', app(IntakeApprovalService::class)->approveTrustedDirect($this->supervisorA, $elsewhere->id)->status);
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $elsewhere->fresh()->approval_status);
        $this->assertSame('approved', app(IntakeApprovalService::class)->approveTrustedDirect($this->supervisorA, $home->id)->status);
    }

    public function test_a_supervisors_new_activation_elsewhere_is_not_theirs_to_package(): void
    {
        $this->grantAnywhere($this->supervisorA);
        $this->startNewActivation(self::SUPERVISOR_A);
        $this->say(self::SUPERVISOR_A, (string) $this->eb->public_code);
        $this->say(self::SUPERVISOR_A, (string) $this->pb1->public_code);
        $request = $this->finishNewActivation(self::SUPERVISOR_A);

        $this->assertNotNull($request);
        $this->assertSame([$this->b->id, IntakeSubmission::APPROVAL_PENDING], [(int) $request->classification_id, $request->approval_status]);
        $package = ApprovalCallback::package($request->id, 'unlimited', 0);
        $this->assertNotContains($package, $this->callbacksTo(self::SUPERVISOR_A), 'the filer was asked for the package');
        $this->assertNotSame([], array_filter($this->callbacksTo(self::SUPERVISOR_B), fn (string $data): bool => str_contains($data, ':'.$request->id.':')));

        // A forged package press from the filer commits nothing.
        $this->pressAs(self::SUPERVISOR_A, $package);
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $request->fresh()->approval_status);
        $this->assertSame(0, AuditEvent::query()->where('action', 'intake.activation.approval_committed')->count());
        // Refused at the button, by the same policy the commit asks (the web
        // test presses the commit itself): not their Classification's
        // Supervisor, and not their own request to settle.
        $denied = AuditEvent::query()->where('action', 'intake.submission.approval_denied')->latest('id')->firstOrFail()->metadata;
        $this->assertSame(['supervisor_not_found', $request->id], [$denied['reason'] ?? null, $denied['submission_id'] ?? null]);
    }

    public function test_a_supervisors_own_new_activation_still_asks_them_for_the_package(): void
    {
        $this->grantAnywhere($this->supervisorA);
        $this->startNewActivation(self::SUPERVISOR_A);
        $this->say(self::SUPERVISOR_A, (string) $this->ea->public_code);
        $request = $this->finishNewActivation(self::SUPERVISOR_A);

        $this->assertSame($this->a->id, (int) $request->classification_id);
        $this->assertContains(ApprovalCallback::package($request->id, 'unlimited', 0), $this->callbacksTo(self::SUPERVISOR_A));
        $this->assertSame([], $this->messagesAbout(self::SUPERVISOR_B, $request));
    }

    /**
     * A Sender whose own chat is also a Supervisor of their party — the bot's
     * "they are their own approver" path. It holds for their party's
     * Classification only: a New Activation filed elsewhere goes to that
     * Classification's Supervisor, and the filer is not asked for its package.
     */
    public function test_a_sender_who_supervises_their_own_party_does_not_package_a_request_elsewhere(): void
    {
        IntakeSender::query()->where('user_id', $this->sender->id)->update(['party_id' => $this->supervisorRowA->intake_party_id]);
        IntakePartySupervisor::create([
            'intake_party_id' => $this->supervisorRowA->intake_party_id,
            'classification_id' => $this->a->id,
            'name' => 'المرسل مشرفاً',
            'telegram_id' => self::SENDER,
            'is_active' => true,
        ]);
        $this->grantAnywhere($this->sender);

        $this->startNewActivation(self::SENDER);
        $this->say(self::SENDER, (string) $this->eb->public_code);
        $this->say(self::SENDER, (string) $this->pb1->public_code);
        $elsewhere = $this->finishNewActivation(self::SENDER);

        $this->assertSame($this->b->id, (int) $elsewhere->classification_id);
        $this->assertNotContains(ApprovalCallback::package($elsewhere->id, 'unlimited', 0), $this->callbacksTo(self::SENDER));
        $this->assertNotSame([], array_filter($this->callbacksTo(self::SUPERVISOR_B), fn (string $data): bool => str_contains($data, ':'.$elsewhere->id.':')));

        // The control: in their own party's Classification the bot still asks them.
        $this->startNewActivation(self::SENDER, 'M1HT87654321');
        $this->say(self::SENDER, (string) $this->ea->public_code);
        $home = $this->finishNewActivation(self::SENDER);
        $this->assertContains(ApprovalCallback::package($home->id, 'unlimited', 0), $this->callbacksTo(self::SENDER));
    }

    // ---- E. an Operator files there, and does not work there --------------------------------

    public function test_an_operators_request_elsewhere_is_not_theirs_to_manage(): void
    {
        $this->grantAnywhere($this->operatorA);
        $request = $this->fileForAccount(self::OPERATOR_A, 'menu:fault', '2400');

        $this->assertNotNull($request);
        $this->assertSame([$this->b->id, $this->operatorRowB->id], [(int) $request->classification_id, (int) $request->owner_operator_id]);
        $this->assertNotContains("st:done:{$request->id}:0", $this->callbacksTo(self::OPERATOR_A));

        $this->pressAs(self::OPERATOR_A, "st:done:{$request->id}:0");
        $this->assertSame(0, IntakeCompletionDraft::query()->count(), 'the filing Operator opened a completion on a request they do not serve');

        // The control: B's Operator can.
        $this->pressAs(self::OPERATOR_B, "st:done:{$request->id}:0");
        $this->assertSame(1, IntakeCompletionDraft::query()->count());
    }

    public function test_an_operators_gated_request_elsewhere_goes_to_that_supervisor(): void
    {
        $this->grantAnywhere($this->operatorA);
        $request = $this->fileForAccount(self::OPERATOR_A, 'menu:stop', '2400');

        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $request->approval_status, 'an Operator settled their own request in a Classification they do not serve');
        $this->assertContains(ApprovalCallback::approve($request), $this->callbacksTo(self::SUPERVISOR_B));

        $own = $this->fileForAccount(self::OPERATOR_A, 'menu:stop', '1300');
        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $own->approval_status);
    }

    // ---- H. routed requests -----------------------------------------------------------------

    public function test_a_new_activation_offers_every_active_branch_each_drawn_by_its_own_policy(): void
    {
        $this->b->forceFill(['telegram_show_entity_names' => true])->save();
        $this->grantAnywhere($this->sender);

        $this->startNewActivation(self::SENDER);

        $prompt = (string) $this->telegram->lastRenderedText(self::SENDER);
        $buttons = $this->telegram->lastRenderedKeyboard(self::SENDER) ?? [];
        $labels = array_map(fn (array $row): string => (string) $row[0]['text'], $buttons);
        // A did not opt in: its branch by code, in the text, never by name.
        $this->assertStringContainsString((string) $this->ea->public_code, $prompt);
        $this->assertStringNotContainsString($this->ea->name, $prompt);
        // B did: its two active branches on buttons, by name.
        $this->assertSame([$this->eb->name, $this->eb2->name], $labels);
        // No Classification step, no Classification name, nothing inactive.
        foreach ([$this->a->name, $this->b->name, (string) $this->ebDead->public_code, (string) $this->ec->public_code, $this->ebDead->name, $this->ec->name] as $absent) {
            $this->assertStringNotContainsString($absent, $prompt.implode("\n", $labels));
        }
    }

    public function test_a_new_activation_into_another_branch_routes_inside_the_chosen_entity(): void
    {
        $this->grantAnywhere($this->sender);
        $this->startNewActivation(self::SENDER);
        $this->say(self::SENDER, (string) $this->eb->public_code);

        $places = (string) $this->telegram->lastRenderedText(self::SENDER);
        $this->assertStringContainsString((string) $this->pb1->public_code, $places);
        $this->assertStringContainsString((string) $this->pb2->public_code, $places);
        foreach ([$this->pb3, $this->pbDead, $this->pbUnlinked] as $absent) {
            $this->assertStringNotContainsString((string) $absent->public_code, $places);
        }

        // Another Entity's Place is refused as this Entity's.
        $this->say(self::SENDER, (string) $this->pb3->public_code);
        $this->say(self::SENDER, (string) $this->pb1->public_code);
        $request = $this->finishNewActivation(self::SENDER);

        $this->assertNotNull($request);
        $this->assertSame(
            [$this->b->id, $this->eb->id, $this->pb1->id],
            [(int) $request->classification_id, (int) $request->entity_id, (int) $request->distribution_place_id],
        );
        $this->assertNotSame([], array_filter($this->callbacksTo(self::SUPERVISOR_B), fn (string $data): bool => str_contains($data, ':'.$request->id.':')));
        $this->assertSame([], $this->messagesAbout(self::SUPERVISOR_A, $request));
    }

    // ---- H2. an Operator chooses the Classification first (owner, 2026-10-21) -----------------

    /**
     * The permission reaches every active Classification, and an Operator is
     * asked which one before the branch — so for an Operator holding it the
     * question offers exactly that reach, their own Classification first.
     * Only their own is named (owner, 2026-10-21): one the permission alone
     * reaches is not theirs, so its name stays off Telegram and it is drawn by
     * its branches. What the request is afterwards is unchanged: the branch
     * decides its Classification, its `submission_scope`, its approval and its
     * relay.
     */
    public function test_an_operators_new_activation_is_asked_every_classification_the_permission_reaches(): void
    {
        // Without it, Operator A serves A alone: no question at all.
        $this->startNewActivation(self::OPERATOR_A);
        $this->assertSame([], $this->classificationButtonsTo(self::OPERATOR_A));
        $this->resetConversations();

        $this->grantAnywhere($this->operatorA);
        $this->startNewActivation(self::OPERATOR_A, 'M1HT87654321');

        // A, then B — never the inactive C. A is theirs and is named; B is
        // reached by the permission alone and is drawn by its branches.
        $this->assertSame(
            [ClassificationChoice::CALLBACK_PREFIX.$this->a->id, ClassificationChoice::CALLBACK_PREFIX.$this->b->id],
            $this->classificationButtonsTo(self::OPERATOR_A),
        );
        $captions = array_values($this->classificationCaptionsTo(self::OPERATOR_A));
        $this->assertSame($this->a->name, $captions[0]);
        $this->assertStringContainsString((string) $this->eb->public_code, $captions[1]);
        foreach ([$this->b->name, $this->c->name, (string) $this->ec->public_code] as $absent) {
            $this->assertStringNotContainsString($absent, $this->everythingTo(self::OPERATOR_A));
        }

        // B chosen: B's active branches only, then B's places inside EB.
        $this->chooseClassification(self::OPERATOR_A, $this->b);
        $branches = (string) $this->telegram->lastRenderedText(self::OPERATOR_A);
        $this->assertStringContainsString((string) $this->eb->public_code, $branches);
        $this->assertStringContainsString((string) $this->eb2->public_code, $branches);
        $this->assertStringNotContainsString((string) $this->ea->public_code, $branches);
        $this->say(self::OPERATOR_A, (string) $this->eb->public_code);
        $this->say(self::OPERATOR_A, (string) $this->pb1->public_code);
        $request = $this->finishNewActivation(self::OPERATOR_A);

        $this->assertNotNull($request);
        $this->assertSame([$this->b->id, $this->eb->id, $this->pb1->id], [(int) $request->classification_id, (int) $request->entity_id, (int) $request->distribution_place_id]);
        // Filed by the named exception, so not settled as their own: B's
        // Supervisor is asked, and Operator A is not asked for a package.
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $request->approval_status);
        $this->assertNotContains(ApprovalCallback::package($request->id, 'unlimited', 0), $this->callbacksTo(self::OPERATOR_A));
        $this->assertNotSame([], array_filter($this->callbacksTo(self::SUPERVISOR_B), fn (string $data): bool => str_contains($data, ':'.$request->id.':')));
        $created = AuditEvent::query()->where('action', 'intake.request.created')->latest('id')->firstOrFail()->metadata;
        $this->assertSame(['explicit_anywhere', $this->b->id], [$created['submission_scope'] ?? null, $created['classification_id'] ?? null]);
    }

    public function test_an_operator_who_chooses_their_own_classification_still_settles_it_as_their_own(): void
    {
        // The control for the trusted own-request rule: choosing A — which
        // they serve — is their own request, exactly as before.
        $this->grantAnywhere($this->operatorA);
        $this->startNewActivation(self::OPERATOR_A);
        $this->chooseClassification(self::OPERATOR_A, $this->a);
        $request = $this->finishNewActivation(self::OPERATOR_A);

        $this->assertSame([$this->a->id, $this->ea->id], [(int) $request->classification_id, (int) $request->entity_id]);
        $this->assertContains(ApprovalCallback::package($request->id, 'unlimited', 0), $this->callbacksTo(self::OPERATOR_A));
        $created = AuditEvent::query()->where('action', 'intake.request.created')->latest('id')->firstOrFail()->metadata;
        $this->assertSame('assigned', $created['submission_scope'] ?? null);
    }

    public function test_an_operator_who_chose_another_classification_files_nothing_once_the_permission_is_revoked(): void
    {
        $this->grantAnywhere($this->operatorA);
        $this->startNewActivation(self::OPERATOR_A);
        $this->chooseClassification(self::OPERATOR_A, $this->b);
        $this->say(self::OPERATOR_A, (string) $this->eb->public_code);
        $this->say(self::OPERATOR_A, (string) $this->pb1->public_code);

        $this->revokeAnywhere($this->operatorA);

        $this->assertNull($this->finishNewActivation(self::OPERATOR_A));
        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    /** The Classification button, tapped on the screen that drew it. */
    private function chooseClassification(string $chat, Classification $classification): void
    {
        app(IntakeBotService::class)->handle($this->tap($chat, ClassificationChoice::CALLBACK_PREFIX.$classification->id));
    }

    /** @return list<string> the Classification buttons on the last keyboard this chat was shown, bare */
    private function classificationButtonsTo(string $chat): array
    {
        $bare = [];
        foreach ($this->telegram->lastRenderedKeyboard($chat) ?? [] as $row) {
            foreach ($row as $button) {
                $data = CustomerCallback::parse((string) $button['callback_data'])[0];
                if (str_starts_with($data, ClassificationChoice::CALLBACK_PREFIX)) {
                    $bare[] = $data;
                }
            }
        }

        return $bare;
    }

    /** @return array<string,string> bare callback => caption, for the Classification buttons last shown */
    private function classificationCaptionsTo(string $chat): array
    {
        $captions = [];
        foreach ($this->telegram->lastRenderedKeyboard($chat) ?? [] as $row) {
            foreach ($row as $button) {
                $data = CustomerCallback::parse((string) $button['callback_data'])[0];
                if (str_starts_with($data, ClassificationChoice::CALLBACK_PREFIX)) {
                    $captions[$data] = (string) $button['text'];
                }
            }
        }

        return $captions;
    }

    /** Every text and caption this chat was shown. */
    private function everythingTo(string $chat): string
    {
        $seen = [];
        foreach ($this->telegram->renderHistoryFor($chat) as $message) {
            $seen[] = (string) $message->text;
            foreach ($message->keyboard ?? [] as $row) {
                foreach ($row as $button) {
                    $seen[] = (string) ($button['text'] ?? '');
                }
            }
        }

        return implode("\n", $seen);
    }

    // ---- I. revoked mid-flow ----------------------------------------------------------------

    public function test_revoked_while_choosing_the_place_the_request_is_never_filed(): void
    {
        $this->grantAnywhere($this->sender);
        $this->startNewActivation(self::SENDER);
        $this->say(self::SENDER, (string) $this->eb->public_code);

        $this->revokeAnywhere($this->sender);
        $this->say(self::SENDER, (string) $this->pb1->public_code);
        $request = $this->finishNewActivation(self::SENDER);

        $this->assertNull($request);
        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_revoked_after_the_place_was_chosen_the_last_check_refuses(): void
    {
        $this->grantAnywhere($this->sender);
        $this->startNewActivation(self::SENDER);
        $this->say(self::SENDER, (string) $this->eb->public_code);
        $this->say(self::SENDER, (string) $this->pb1->public_code);

        $this->revokeAnywhere($this->sender);
        $request = $this->finishNewActivation(self::SENDER);

        $this->assertNull($request);
        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_revoked_before_an_existing_account_request_is_sent_nothing_is_filed(): void
    {
        $this->grantAnywhere($this->sender);
        $bot = app(IntakeBotService::class);
        $bot->handle($this->tap(self::SENDER, 'menu:stop'));
        $bot->handle($this->message(self::SENDER, '2400'));
        $bot->handle($this->message(self::SENDER, 'الجهاز لم يعد مستخدماً'));
        $bot->handle($this->tap(self::SENDER, 'nt:skip'));

        $this->revokeAnywhere($this->sender);
        $bot->handle($this->tap(self::SENDER, 'rv:send'));

        $this->assertSame(0, IntakeSubmission::query()->count());
        // The same refusal as any account they may not use.
        $this->assertSame(
            app(IntakeMessageCatalog::class)->accountNumberUnavailable(),
            $this->telegram->lastRenderedText(self::SENDER),
        );
    }
}
