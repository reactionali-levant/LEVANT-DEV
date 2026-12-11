<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\EntityPublicCodeService;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\NewActivationNotice;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * A New Activation is approved by choosing its package — on the web as in the
 * bot, and for a Supervisor's own request as for anybody else's.
 *
 * Two defects closed together, because they are one rule seen from two sides:
 *
 *  - A Supervisor's OWN New Activation filed on the web went to the approval
 *    rota, where the Telegram flow asks the Supervisor for the package and
 *    commits it through `approveTrustedWithPackage()`. Now the web files it,
 *    waits for THEIR package decision and commits it through that same call —
 *    no card to anybody, no fabricated self-approval, no package guessed.
 *
 *  - The web approve buttons called the generic approval with no package, which
 *    marked somebody else's New Activation approved without the serial decision
 *    table, the stock binding or an activation job. The service now refuses
 *    that, so a web approval is a package choice through `approveWithPackage()`.
 *
 * Runs with the activation workflow on, against real stock.
 */
final class WebNewActivationParityTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private const SUPERVISOR = '830200';

    private const SECOND_SUPERVISOR = '830300';

    private const SENDER = '830100';

    private const FOREIGN_SUPERVISOR = '830400';

    private const SERIAL = 'M1HT12345678';

    /** An account's internal note nobody could produce by accident. */
    private const INTERNAL_NOTE = 'INTERNAL-SECRET-DO-NOT-LEAK';

    private Classification $classification;

    private Entity $north;

    private DistributionPlace $northPlace;

    private User $supervisorUser;

    private IntakePartySupervisor $supervisor;

    private User $secondSupervisorUser;

    private IntakePartySupervisor $secondSupervisor;

    private User $senderUser;

    private User $foreignSupervisorUser;

    private FakeIntakeTelegramClient $telegram;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('starlink_intake.activation_workflow.enabled', true);
        config()->set('starlink_intake.entity_bound.enabled', true);
        config()->set('starlink_intake.threads.new_activation', '42');
        config()->set('starlink_intake.rate_limit.per_minute', 500);

        $settings = new IntakeBotSetting;
        $settings->forceFill([
            'id' => IntakeBotSetting::SINGLETON_ID,
            'activation_group_chat_id' => '-1001',
            'activation_group_topic_id' => 10,
            'billing_group_chat_id' => '-1002',
            'billing_group_topic_id' => 20,
        ])->save();

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->north = $this->entity($this->classification, 'فرع الشمال');
        $south = $this->entity($this->classification, 'فرع الجنوب');
        $this->northPlace = $this->place($this->north, 'مدرسة الزهور');
        $this->place($this->north, 'مخزن الشمال');
        $this->place($south, 'مدرسة النور');
        app(DistributionPlacePublicCodeService::class)->backfill(true);
        app(EntityPublicCodeService::class)->backfill(true);
        $this->north = $this->north->fresh();
        $this->northPlace = $this->northPlace->fresh();

        $this->supervisorUser = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR, self::SUPERVISOR, ['classification_id' => $this->classification->id]);
        $this->supervisor = $this->supervisorRow($this->classification, $this->supervisorUser, self::SUPERVISOR);
        $this->secondSupervisorUser = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR, self::SECOND_SUPERVISOR, ['classification_id' => $this->classification->id]);
        $this->secondSupervisor = $this->supervisorRow($this->classification, $this->secondSupervisorUser, self::SECOND_SUPERVISOR);

        $this->senderUser = $this->user(User::ROLE_SENDER, self::SENDER, ['entity_id' => $this->north->id]);
        (new IntakeSender)->forceFill([
            'telegram_id' => self::SENDER, 'label' => 'مرسل', 'classification_id' => $this->classification->id,
            'entity_id' => $this->north->id, 'user_id' => $this->senderUser->id, 'is_active' => true,
        ])->save();

        $foreign = Classification::create(['name' => 'شركة الجنوب']);
        $this->foreignSupervisorUser = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR, self::FOREIGN_SUPERVISOR, ['classification_id' => $foreign->id]);
        $this->supervisorRow($foreign, $this->foreignSupervisorUser, self::FOREIGN_SUPERVISOR);

        $this->telegram = $this->fakeIntakeTelegram();
    }

    // ---- 1. Telegram: the trusted package flow ----------------------------------------

    public function test_a_supervisors_own_activation_in_telegram_asks_them_for_the_package_and_nobody_else(): void
    {
        $this->readyStock();
        $submission = $this->fileInTelegram();

        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->approval_status);
        $this->assertContains('apkg:select:'.$submission->id.':unlimited:0', $this->callbacksFor(self::SUPERVISOR));
        $this->assertNoApprovalCardAnywhere($submission);

        $this->tapAs(self::SUPERVISOR, 'apkg:select:'.$submission->id.':unlimited:0');

        $this->assertTrustedCommit($submission->fresh(), 'unlimited');
    }

    // ---- 2. Web: the same trusted commit ------------------------------------------------

    public function test_a_supervisors_own_activation_on_the_web_waits_for_their_package_and_commits_trusted(): void
    {
        $this->readyStock();
        $this->signInOnTheWeb($this->supervisorUser);

        $created = $this->fileOnTheWeb()->assertCreated()
            ->assertJsonPath('request.awaits_package_decision', true)
            ->assertJsonPath('request.command_revision', 0)
            ->json('request');
        $submission = IntakeSubmission::query()->findOrFail($created['id']);

        // Filed, not decided: no package guessed, no job, no card anywhere.
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->approval_status);
        $this->assertSame(0, IntakeActivationJob::query()->count());
        $this->assertNoApprovalCardAnywhere($submission);

        $this->commit($submission, 'unlimited')->assertOk()->assertJsonPath('result', 'approved');

        $this->assertTrustedCommit($submission->fresh(), 'unlimited');
    }

    public function test_the_forms_free_text_package_is_not_taken_as_the_decision(): void
    {
        // The form's «الباقة» box is request information any filer may type.
        // It is never read as the trusted package decision.
        $this->readyStock();
        $this->signInOnTheWeb($this->supervisorUser);

        $id = $this->fileOnTheWeb(['package' => 'unlimited'])->assertCreated()
            ->assertJsonPath('request.awaits_package_decision', true)->json('request.id');

        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, IntakeSubmission::query()->findOrFail($id)->approval_status);
        $this->assertSame(0, IntakeActivationJob::query()->count());
    }

    public function test_the_request_center_offers_the_supervisor_the_way_back_to_their_own_activation(): void
    {
        $this->readyStock();
        $this->signInOnTheWeb($this->supervisorUser);
        $id = $this->fileOnTheWeb()->json('request.id');

        $row = collect($this->getJson('/api/platform/requests?view=supervisor')->assertOk()->json('items'))->firstWhere('id', $id);

        $this->assertTrue($row['capabilities']['can_choose_activation_package']);
        $this->assertFalse($row['capabilities']['can_approve'], 'they were offered a self-approval');
        $this->assertTrue($row['approval_selects_package']);
    }

    // ---- 3. A Sender's New Activation still needs a Supervisor's package approval -------

    public function test_a_senders_web_activation_needs_the_supervisor_to_choose_the_package(): void
    {
        $this->readyStock();
        $this->signInOnTheWeb($this->senderUser);
        $id = $this->fileOnTheWeb()->assertCreated()
            ->assertJsonPath('request.awaits_package_decision', false)->json('request.id');
        $submission = IntakeSubmission::query()->findOrFail($id);

        // A Sender is not a trusted initiator: the commit is not theirs to make.
        $this->commit($submission, 'unlimited')->assertNotFound()->assertJsonPath('code', 'request_not_found');
        $this->assertContains('ap:ok:'.$id.':0', $this->callbacksFor(self::SUPERVISOR), 'the Supervisor was never asked');

        $this->signInOnTheWeb($this->supervisorUser);
        // A bare approve would have marked it approved with no serial checked,
        // no stock bound and no job. Refused, and nothing moved.
        $this->postJson("/api/platform/requests/{$id}/approve", ['revision' => 0])
            ->assertStatus(422)->assertJsonPath('code', 'package_required');
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
        $this->assertSame(0, IntakeActivationJob::query()->count());

        $this->postJson("/api/platform/requests/{$id}/approve", ['revision' => 0, 'package' => '100gb'])
            ->assertOk()->assertJsonPath('result', 'approved');

        $fresh = $submission->fresh();
        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $fresh->approval_status);
        $this->assertSame($this->supervisor->id, (int) $fresh->approved_by_supervisor_id);
        $this->assertSame(1, IntakeActivationJob::query()->where('submission_id', $id)->count());
    }

    public function test_the_approvals_api_follows_the_same_rule(): void
    {
        $this->readyStock();
        $this->signInOnTheWeb($this->senderUser);
        $id = $this->fileOnTheWeb()->json('request.id');

        $this->signInOnTheWeb($this->supervisorUser);
        $this->postJson("/api/platform/intake/approvals/{$id}/approve", ['revision' => 0])
            ->assertStatus(422)->assertJsonPath('code', 'package_required');
        $this->postJson("/api/platform/intake/approvals/{$id}/approve", ['revision' => 0, 'package' => 'unlimited'])
            ->assertOk()->assertJsonPath('result', 'approved');
        $this->assertSame(1, IntakeActivationJob::query()->where('submission_id', $id)->count());
    }

    public function test_a_package_is_refused_for_a_request_that_has_none(): void
    {
        $submission = $this->pendingStop();
        $this->signInOnTheWeb($this->supervisorUser);

        $this->postJson("/api/platform/requests/{$submission->id}/approve", ['revision' => 0, 'package' => '100gb'])
            ->assertStatus(422)->assertJsonPath('code', 'package_not_accepted');
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);

        // The control: the same stop approves without one.
        $this->postJson("/api/platform/requests/{$submission->id}/approve", ['revision' => 0])->assertOk();
    }

    // ---- 3b. A commercial request is approved as filed (2026-10-31 review) ----------------

    /**
     * Both web surfaces: a New Activation filed with a commercial selection is
     * approved as `commercial` when no package is named, and a legacy package
     * on it is refused by name — it activated on the legacy package and dropped
     * the frozen price until the review.
     */
    public function test_a_commercial_activation_is_approved_as_filed_and_never_on_a_legacy_package(): void
    {
        $this->readyStock();
        $this->signInOnTheWeb($this->senderUser);
        $submission = IntakeSubmission::query()->findOrFail($this->fileOnTheWeb()->assertCreated()->json('request.id'));
        $price = $this->withCommercialSelection($submission);

        $this->signInOnTheWeb($this->supervisorUser);
        $this->postJson("/api/platform/requests/{$submission->id}/approve", ['revision' => 0, 'package' => '100gb'])
            ->assertStatus(422)->assertJsonPath('code', 'package_not_accepted');
        $this->postJson("/api/platform/intake/approvals/{$submission->id}/approve", ['revision' => 0, 'package' => 'unlimited'])
            ->assertStatus(422)->assertJsonPath('code', 'package_not_accepted');
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
        $this->assertSame(0, IntakeActivationJob::query()->count());

        $this->postJson("/api/platform/requests/{$submission->id}/approve", ['revision' => 0])
            ->assertOk()->assertJsonPath('result', 'approved');
        $job = IntakeActivationJob::query()->where('submission_id', $submission->id)->sole();
        $this->assertSame('commercial', $job->package->value);
        $this->assertSame($price->id, (int) $job->commercial_plan_price_id);
    }

    public function test_a_trusted_commit_that_contradicts_the_commercial_selection_is_refused_by_name(): void
    {
        $this->readyStock();
        $this->signInOnTheWeb($this->supervisorUser);
        $submission = IntakeSubmission::query()->findOrFail($this->fileOnTheWeb()->assertCreated()->json('request.id'));
        $this->withCommercialSelection($submission);

        $this->commit($submission, '100gb')->assertStatus(422)->assertJsonPath('code', 'package_not_accepted');
        $this->assertSame(0, IntakeActivationJob::query()->count());
        $this->commit($submission, 'commercial')->assertOk()->assertJsonPath('result', 'approved');
    }

    /**
     * A dynamic Plan Change carries a commercial selection too, and approves
     * with no package. Both web surfaces sent it as a `commercial` package
     * approval, refused for a request that has none, until the review.
     */
    public function test_a_plan_change_with_a_commercial_selection_is_approved_on_both_web_surfaces(): void
    {
        $this->signInOnTheWeb($this->supervisorUser);
        foreach (['/api/platform/requests/%d/approve', '/api/platform/intake/approvals/%d/approve'] as $route) {
            $submission = $this->pendingStop();
            $submission->forceFill(['command' => 'plan_change', 'payload' => [
                'current_plan_id' => 1, 'target_plan_id' => 2, 'current_plan_name' => 'باقة 100', 'target_plan_name' => 'باقة 200',
                'commercial_selection' => ['plan_id' => 2, 'price_id' => 1, 'currency' => 'USD', 'sell_price_minor' => 11500, 'plan_change_timing' => 'immediate'],
            ]])->save();

            $this->postJson(sprintf($route, $submission->id), ['revision' => 0])->assertOk();
            $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $submission->fresh()->approval_status, $route);
        }
    }

    /** The legacy path (activation workflow off) holds the same rule. */
    public function test_with_the_workflow_off_a_legacy_package_on_a_commercial_activation_is_refused(): void
    {
        $this->readyStock();
        $this->signInOnTheWeb($this->senderUser);
        $submission = IntakeSubmission::query()->findOrFail($this->fileOnTheWeb()->assertCreated()->json('request.id'));
        $this->withCommercialSelection($submission);
        config()->set('starlink_intake.activation_workflow.enabled', false);

        $this->signInOnTheWeb($this->supervisorUser);
        $this->postJson("/api/platform/requests/{$submission->id}/approve", ['revision' => 0, 'package' => '100gb'])
            ->assertStatus(422)->assertJsonPath('code', 'package_not_accepted');
        $this->assertArrayNotHasKey('package', (array) $submission->fresh()->payload);
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
        // As filed, it is approved as `commercial`.
        $this->postJson("/api/platform/requests/{$submission->id}/approve", ['revision' => 0])->assertOk();
        $this->assertSame('commercial', $submission->fresh()->payload['package'] ?? null);
    }

    // ---- 4. The commit is the filer's alone ------------------------------------------------

    public function test_nobody_but_the_filer_may_commit_their_activation(): void
    {
        $this->readyStock();
        $this->signInOnTheWeb($this->supervisorUser);
        $submission = IntakeSubmission::query()->findOrFail($this->fileOnTheWeb()->json('request.id'));

        foreach ([$this->secondSupervisorUser, $this->foreignSupervisorUser] as $other) {
            $this->signInOnTheWeb($other);
            $this->commit($submission, 'unlimited')->assertNotFound()->assertJsonPath('code', 'request_not_found');
        }

        // Another classification's Supervisor cannot reach it through approve
        // either — out of scope answers as missing.
        $this->postJson("/api/platform/requests/{$submission->id}/approve", ['revision' => 0, 'package' => '100gb'])
            ->assertNotFound();
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
        $this->assertSame(0, IntakeActivationJob::query()->count());
    }

    // ---- 5. Trusted is not a bypass ----------------------------------------------------------

    public function test_a_trusted_commit_still_needs_stock_and_can_be_retried_once_it_arrives(): void
    {
        $this->signInOnTheWeb($this->supervisorUser);
        $submission = IntakeSubmission::query()->findOrFail($this->fileOnTheWeb()->json('request.id'));

        $this->commit($submission, 'unlimited')->assertOk()->assertJsonPath('result', 'no_stock');
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
        $this->assertSame(0, IntakeActivationJob::query()->count());

        $this->readyStock();
        $this->commit($submission, 'unlimited')->assertOk()->assertJsonPath('result', 'approved');
        $this->assertTrustedCommit($submission->fresh(), 'unlimited');
    }

    public function test_a_trusted_commit_still_obeys_the_serials_own_status(): void
    {
        // A known serial awaiting activation in this branch — eligible when the
        // request is filed (filing probes it too). Its status changes before
        // the package is chosen, and the commit re-runs the decision table.
        $account = StarlinkAccount::createWithNumber(['account_number' => 'M800', 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => DeviceType::Mini,
            'serial_number' => self::SERIAL,
            'classification_id' => $this->classification->id,
            'entity_id' => $this->north->id,
            'distribution_place_id' => $this->northPlace->id,
            'service_status' => 'غير مفعل بعد',
        ])->saveQuietly();

        $this->signInOnTheWeb($this->supervisorUser);
        $submission = IntakeSubmission::query()->findOrFail($this->fileOnTheWeb()->assertCreated()->json('request.id'));

        $account->forceFill(['service_status' => 'محظور'])->saveQuietly();

        $this->commit($submission, 'unlimited')->assertOk()->assertJsonPath('result', 'serial_not_eligible');
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
        $this->assertSame(0, IntakeActivationJob::query()->count());
    }

    // ---- requester privacy: an account's internal notes ----------------------------------

    /*
     * `starlink_accounts.notes` are internal and never reach a requester
     * (WORKFLOWS § 9). The serial decision table's status refusal carried them
     * out anyway: `SerialResolution::refusedStatus()` holds the account's
     * status AND its notes, and the requester's own surfaces sent both — the
     * web filing and package commit as `refusal.notes`, the bot as a «ملاحظات:»
     * line in the requester's chat. The SPA never rendered the JSON field,
     * which made it no less sent. The status stays: it is the requester's own
     * device's, and it is what the refusal is about.
     */

    public function test_filing_on_the_web_tells_the_requester_the_status_and_never_the_internal_notes(): void
    {
        $this->blockedDevice();

        foreach (['Sender' => $this->senderUser, 'Supervisor' => $this->supervisorUser] as $who => $requester) {
            $this->signInOnTheWeb($requester);

            $response = $this->fileOnTheWeb()->assertStatus(422)
                ->assertJsonPath('code', 'serial_not_eligible')
                ->assertJsonPath('refusal.service_status', 'محظور')
                ->assertJsonMissingPath('refusal.notes');
            $this->assertStringNotContainsString(self::INTERNAL_NOTE, (string) $response->getContent(), "the {$who} was sent the notes");
        }

        $this->assertSame(0, IntakeSubmission::query()->count(), 'nothing should have been filed');
    }

    public function test_a_trusted_commit_tells_the_requester_the_status_and_never_the_internal_notes(): void
    {
        $account = $this->blockedDevice('غير مفعل بعد');
        $this->signInOnTheWeb($this->supervisorUser);
        $submission = IntakeSubmission::query()->findOrFail($this->fileOnTheWeb()->assertCreated()->json('request.id'));

        $account->forceFill(['service_status' => 'محظور'])->saveQuietly();

        $response = $this->commit($submission, 'unlimited')->assertOk()
            ->assertJsonPath('result', 'serial_not_eligible')
            ->assertJsonPath('refusal.service_status', 'محظور')
            ->assertJsonMissingPath('refusal.notes');
        $this->assertStringNotContainsString(self::INTERNAL_NOTE, (string) $response->getContent());

        // Retried — the same answer, and still nothing of the notes.
        $retry = $this->commit($submission, '100gb')->assertOk()->assertJsonPath('result', 'serial_not_eligible');
        $this->assertStringNotContainsString(self::INTERNAL_NOTE, (string) $retry->getContent());
    }

    public function test_filing_in_telegram_tells_the_requester_the_status_and_never_the_internal_notes(): void
    {
        $this->blockedDevice();

        $this->walkTheTelegramNewActivation();

        $said = implode("\n", $this->telegram->renderedTexts(self::SUPERVISOR));
        $this->assertStringContainsString('محظور', $said, 'the refusal should still name the status');
        $this->assertStringNotContainsString(self::INTERNAL_NOTE, $said, 'the notes reached the requester\'s chat');
        $this->assertStringNotContainsString('ملاحظات:', $said);
        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_the_telegram_package_commit_tells_the_requester_the_status_and_never_the_internal_notes(): void
    {
        $account = $this->blockedDevice('غير مفعل بعد');
        $submission = $this->fileInTelegram();
        $account->forceFill(['service_status' => 'محظور'])->saveQuietly();

        $this->tapAs(self::SUPERVISOR, 'apkg:select:'.$submission->id.':unlimited:0');

        $said = implode("\n", $this->telegram->renderedTexts(self::SUPERVISOR));
        $this->assertStringContainsString('محظور', $said);
        $this->assertStringNotContainsString(self::INTERNAL_NOTE, $said, 'the notes reached the requester\'s chat');
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
    }

    public function test_the_supervisor_approving_somebody_elses_request_still_sees_the_notes(): void
    {
        /*
         * The control. The approver is not the requester: a Supervisor reads
         * the account's notes in their own Classification on the accounts page
         * (they are in the restricted projection), and the approval refusal
         * keeps them to explain why the device cannot go. Without this, a fix
         * that dropped the notes everywhere would read as the rule working.
         */
        $account = $this->blockedDevice('غير مفعل بعد');
        $this->signInOnTheWeb($this->senderUser);
        $id = $this->fileOnTheWeb()->assertCreated()->json('request.id');
        $account->forceFill(['service_status' => 'محظور'])->saveQuietly();

        $this->signInOnTheWeb($this->supervisorUser);
        $this->postJson("/api/platform/requests/{$id}/approve", ['revision' => 0, 'package' => '100gb'])
            ->assertOk()
            ->assertJsonPath('result', 'serial_not_eligible')
            ->assertJsonPath('refusal.notes', self::INTERNAL_NOTE);
    }

    public function test_the_supervisor_approving_somebody_elses_request_in_telegram_still_sees_the_notes(): void
    {
        /*
         * The bot's half of the control above. Choosing the package for a
         * Sender's request, the Supervisor is its approver, not its requester,
         * and the bot's refusal keeps the notes as the web approval does. The
         * two Telegram privacy tests assert only absence, so a reply that
         * dropped the notes for every Supervisor would have read as the rule
         * working.
         */
        $account = $this->blockedDevice('غير مفعل بعد');
        $this->signInOnTheWeb($this->senderUser);
        $id = $this->fileOnTheWeb()->assertCreated()->json('request.id');
        $account->forceFill(['service_status' => 'محظور'])->saveQuietly();
        $this->assertStringNotContainsString(self::INTERNAL_NOTE, implode("\n", $this->telegram->renderedTexts(self::SUPERVISOR)), 'the card already carried the notes');

        $this->tapAs(self::SUPERVISOR, 'apkg:select:'.$id.':100gb:0');

        $said = implode("\n", $this->telegram->renderedTexts(self::SUPERVISOR));
        $this->assertStringContainsString('محظور', $said);
        $this->assertStringContainsString(self::INTERNAL_NOTE, $said, 'the approver lost the notes the web approval keeps');
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, IntakeSubmission::query()->findOrFail($id)->approval_status);
    }

    public function test_a_trusted_commit_re_authorises_the_destination(): void
    {
        $this->readyStock();
        $this->signInOnTheWeb($this->supervisorUser);
        $submission = IntakeSubmission::query()->findOrFail($this->fileOnTheWeb()->json('request.id'));

        // The branch is retired between filing and choosing the package.
        $this->north->forceFill(['is_active' => false])->save();

        $this->commit($submission, 'unlimited')->assertNotFound();
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
        $this->assertSame(0, IntakeActivationJob::query()->count());
    }

    public function test_a_trusted_commit_still_needs_the_activation_prerequisites(): void
    {
        $this->readyStock();
        $this->signInOnTheWeb($this->supervisorUser);
        $submission = IntakeSubmission::query()->findOrFail($this->fileOnTheWeb()->json('request.id'));

        IntakeBotSetting::query()->update(['activation_group_chat_id' => null]);

        $this->commit($submission, 'unlimited')->assertOk()->assertJsonPath('result', 'prerequisite_failed');
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
        $this->assertSame(0, IntakeActivationJob::query()->count());
    }

    // ---- 6. No package, or not a package -------------------------------------------------

    public function test_no_package_or_an_invented_one_is_refused_and_never_guessed(): void
    {
        $this->readyStock();
        $this->signInOnTheWeb($this->supervisorUser);
        $submission = IntakeSubmission::query()->findOrFail($this->fileOnTheWeb()->json('request.id'));

        $this->postJson("/api/platform/intake/my-requests/{$submission->id}/activation-package", ['revision' => 0])
            ->assertStatus(422);
        $this->commit($submission, 'huge')->assertStatus(422);
        $this->postJson("/api/platform/intake/my-requests/{$submission->id}/activation-package", ['package' => 'unlimited'])
            ->assertStatus(422);

        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
        $this->assertSame(0, IntakeActivationJob::query()->count());
    }

    // ---- 7. Double submit, and racing a Supervisor ---------------------------------------

    public function test_a_second_commit_or_a_late_approval_changes_nothing(): void
    {
        $this->readyStock();
        $this->readyStock('M912');
        $this->signInOnTheWeb($this->supervisorUser);
        $submission = IntakeSubmission::query()->findOrFail($this->fileOnTheWeb()->json('request.id'));

        $this->commit($submission, 'unlimited')->assertOk()->assertJsonPath('result', 'approved');
        $this->commit($submission, '100gb')->assertStatus(409)->assertJsonPath('code', 'already_handled');

        $this->signInOnTheWeb($this->secondSupervisorUser);
        $this->postJson("/api/platform/requests/{$submission->id}/approve", ['revision' => 0, 'package' => '100gb'])
            ->assertStatus(409)->assertJsonPath('code', 'already_handled');

        $this->assertSame(1, IntakeActivationJob::query()->where('submission_id', $submission->id)->count());
        $this->assertTrustedCommit($submission->fresh(), 'unlimited');
    }

    public function test_a_commit_carrying_another_revision_is_stale(): void
    {
        $this->readyStock();
        $this->signInOnTheWeb($this->supervisorUser);
        $submission = IntakeSubmission::query()->findOrFail($this->fileOnTheWeb()->json('request.id'));

        $this->commit($submission, 'unlimited', revision: 3)->assertStatus(409)->assertJsonPath('code', 'stale_action');
        $this->assertSame(0, IntakeActivationJob::query()->count());
    }

    // ---- assertions ---------------------------------------------------------------------

    private function assertTrustedCommit(IntakeSubmission $submission, string $package): void
    {
        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $submission->approval_status);
        $this->assertNull($submission->approved_by_supervisor_id, 'a self-approval row was fabricated');
        $this->assertSame((int) $this->supervisorUser->id, (int) $submission->created_by_user_id);

        $job = IntakeActivationJob::query()->where('submission_id', $submission->id)->sole();
        $this->assertSame($package, $job->package instanceof \BackedEnum ? $job->package->value : (string) $job->package);
        $this->assertNotNull($job->starlink_account_id, 'no stock was bound');

        $this->assertDatabaseHas('audit_events', [
            'action' => 'intake.activation.approval_committed',
            'actor_user_id' => $this->supervisorUser->id,
        ]);
    }

    private function assertNoApprovalCardAnywhere(IntakeSubmission $submission): void
    {
        foreach ([self::SUPERVISOR, self::SECOND_SUPERVISOR, self::FOREIGN_SUPERVISOR] as $chat) {
            foreach ($this->callbacksFor($chat) as $callback) {
                $this->assertStringStartsNotWith('ap:ok:'.$submission->id, $callback, "chat {$chat} was sent an approval card");
            }
        }
    }

    // ---- flows ----------------------------------------------------------------------------

    /** @param array<string,mixed> $extra */
    private function fileOnTheWeb(array $extra = []): TestResponse
    {
        return $this->postJson('/api/platform/intake/my-requests', $extra + [
            'activation_notice_version' => NewActivationNotice::VERSION,
            'type' => 'new_activation',
            'entity_id' => $this->north->id,
            'public_code' => $this->northPlace->public_code,
            'identifier_value' => self::SERIAL,
            'holder_name' => 'Ahmad Ali',
            // No device type: the server reads it from the serial, and
            // refuses one sent (2026-10-14).
            'priority' => 'normal',
        ]);
    }

    private function commit(IntakeSubmission $submission, string $package, int $revision = 0): TestResponse
    {
        return $this->postJson("/api/platform/intake/my-requests/{$submission->id}/activation-package", [
            'package' => $package,
            'revision' => $revision,
        ]);
    }

    private function fileInTelegram(): IntakeSubmission
    {
        $this->walkTheTelegramNewActivation();

        $submission = IntakeSubmission::query()->latest('id')->firstOrFail();
        $this->assertSame('new_activation', $submission->command);

        return $submission;
    }

    /** The Supervisor's own New Activation, every step of the bot conversation. */
    private function walkTheTelegramNewActivation(): void
    {
        $bot = app(IntakeBotService::class);
        $bot->handle($this->message(self::SUPERVISOR, '/جديد'));
        $bot->handle($this->message(self::SUPERVISOR, self::SERIAL));
        $bot->handle($this->message(self::SUPERVISOR, (string) $this->north->public_code));
        $bot->handle($this->message(self::SUPERVISOR, (string) $this->northPlace->public_code));
        $bot->handle($this->message(self::SUPERVISOR, 'Ahmad Ali'));
        // No device-type step: the serial decides it.
        $bot->handle($this->tap(self::SUPERVISOR, 'rq:priority:normal'));
        $bot->handle($this->tap(self::SUPERVISOR, 'nt:skip'));
        $bot->handle($this->tap(self::SUPERVISOR, 'rv:send'));
        IntakeConversation::query()->delete();
        RateLimiter::clear('intake:'.self::SUPERVISOR);
    }

    private function tapAs(string $chat, string $data): void
    {
        app(IntakeBotService::class)->handle(['callback_query' => [
            'id' => (string) random_int(1000, 99999),
            'from' => ['id' => $chat],
            'message' => ['message_id' => 5000, 'chat' => ['id' => $chat, 'type' => 'private']],
            'data' => $data,
        ]]);
    }

    /** @return list<string> */
    private function callbacksFor(string $chat): array
    {
        $all = [];
        foreach ($this->telegram->renderHistoryFor($chat) as $message) {
            $all = [...$all, ...$message->callbackData()];
        }

        return $all;
    }

    // ---- fixtures -------------------------------------------------------------------------

    /** The request's own serial, in its own branch, carrying an internal note. */
    private function blockedDevice(string $status = 'محظور'): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => 'M800', 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => DeviceType::Mini,
            'serial_number' => self::SERIAL,
            'classification_id' => $this->classification->id,
            'entity_id' => $this->north->id,
            'distribution_place_id' => $this->northPlace->id,
            'service_status' => $status,
            'notes' => self::INTERNAL_NOTE,
        ])->saveQuietly();

        return $account->fresh();
    }

    /** Freeze a commercial selection onto a filed New Activation, as the filing does. */
    private function withCommercialSelection(IntakeSubmission $submission): CommercialPlanPrice
    {
        $plan = CommercialPlan::forceCreate(['key' => 'web-business-'.$submission->id, 'name_ar' => 'باقة الأعمال', 'status' => 'active']);
        $price = CommercialPlanPrice::create([
            'commercial_plan_id' => $plan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => 11500, 'cost_minor' => 7600, 'billing_cycle' => 'monthly', 'effective_from' => now()->subMinute(),
        ]);
        $submission->forceFill(['payload' => (array) $submission->payload + ['commercial_selection' => [
            'plan_id' => $plan->id, 'plan_key' => $plan->key, 'plan_name_ar' => 'باقة الأعمال',
            'price_id' => $price->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => 11500, 'billing_cycle' => 'monthly', 'selected_at' => now()->toISOString(),
        ]]])->save();

        return $price;
    }

    private function readyStock(string $number = 'M911'): void
    {
        $stock = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $stock->forceFill(['device_type' => 'mini', 'service_status' => 'جاهز للتفعيل'])->saveQuietly();
    }

    private function pendingStop(): IntakeSubmission
    {
        $submission = new IntakeSubmission;
        $submission->forceFill([
            'reference' => 'ST'.random_int(100000, 999999),
            'command' => 'device_stop',
            'identifier_type' => 'account_number',
            'identifier_value' => '1300',
            'sender_telegram_id' => self::SENDER,
            'created_by_user_id' => $this->senderUser->id,
            'classification_id' => $this->classification->id,
            'entity_id' => $this->north->id,
            'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => IntakeSubmission::APPROVAL_PENDING,
            'approval_requested_at' => now(),
        ])->save();

        return $submission->fresh();
    }

    private function entity(Classification $classification, string $name): Entity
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

    private function supervisorRow(Classification $classification, User $user, string $chat): IntakePartySupervisor
    {
        $row = IntakePartySupervisor::create([
            'classification_id' => $classification->id,
            'name' => 'مشرف '.$chat,
            'telegram_id' => $chat,
            'is_active' => true,
        ]);
        $row->forceFill(['user_id' => $user->id])->save();

        return $row->fresh();
    }

    /** @param array<string,int> $grant */
    private function user(string $role, string $chat, array $grant): User
    {
        $user = User::factory()->create(['email' => $role.'-'.$chat.'@activation.test', 'password' => 'CorrectHorse99']);
        $user->forceFill(['role' => $role, 'telegram_chat_id' => $chat, 'telegram_linked_at' => now()])->save();
        (new UserScopeGrant)->forceFill($grant + ['user_id' => $user->id, 'granted_at' => now()])->save();

        return $user->fresh();
    }

    private function signInOnTheWeb(User $user): void
    {
        if (! $user->hasTwoFactorEnrolled()) {
            $service = app(TwoFactorService::class);
            $payload = $service->beginSetup($user);
            $service->confirmSetup($user, $this->totpCodeFor($payload['secret']));
        }

        $this->actingAs($user->fresh());
        $this->withSession(['2fa_verified_at' => time(), '2fa_fresh_at' => time()]);
        $this->withHeaders(['Referer' => 'http://localhost/']);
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
