<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * Completing a request from the web does what completing it from Telegram does.
 *
 * It did not. `updateAssigned()` called `SubmissionStatusService::change()`,
 * which writes `status`, stamps the actor and audits — and nothing else. The
 * canonical path (`RequestCompletionService::commit()`, reached from the bot's
 * إنهاء) also transitions the account's `service_status`, enqueues the
 * Activation Data Entry task and tells the requester.
 *
 * So an operator who marked «منجز» on the Requests page believed they had
 * stopped a device, and the device was still running: the request said done, the
 * account said فعال, no data-entry work appeared, and the person who asked was
 * never told. Same defect family as the lifecycle-key mismatch fixed in
 * `100ae7a` — the effect exists and one surface never reaches it.
 *
 * These prove the effects happen, and happen exactly once.
 */
final class WebCompletionLifecycleTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private const REQUESTER_CHAT = '5500123';

    private StarlinkAccount $account;

    private IntakeOperator $operator;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBranchAndOperator();
    }

    // ---- the regression ------------------------------------------------------

    public function test_a_web_completion_transitions_the_account_and_queues_data_entry(): void
    {
        $submission = $this->submission('device_stop', 'WEBA2345');
        $this->fakeIntakeTelegram();
        $this->loginAsOperator();

        $this->postJson("/api/platform/requests/{$submission->id}/assigned", ['status' => 'done'])->assertOk();

        $this->assertSame(IntakeSubmission::STATUS_DONE, $submission->fresh()->status);
        $this->assertSame('إيقاف مؤقت', $this->account->fresh()->service_status);
        $this->assertSame(
            1,
            ActivationDataEntryTask::query()->where('starlink_account_id', $this->account->id)->count(),
            'no data-entry work item was created for a completed stop',
        );
    }

    public function test_a_web_completion_tells_the_requester(): void
    {
        $submission = $this->submission('device_stop', 'WEBB2345');
        $telegram = $this->fakeIntakeTelegram();
        $this->loginAsOperator();

        $this->postJson("/api/platform/requests/{$submission->id}/assigned", ['status' => 'done'])->assertOk();

        $telegram->assertRendered(
            fn ($chat, $message) => (string) $chat === self::REQUESTER_CHAT && is_string($message) && $message !== '',
        );
    }

    public function test_the_lifecycle_effects_happen_exactly_once(): void
    {
        $submission = $this->submission('device_stop', 'WEBC2345');
        $this->fakeIntakeTelegram();
        $this->loginAsOperator();

        $this->postJson("/api/platform/requests/{$submission->id}/assigned", ['status' => 'done'])->assertOk();
        $before = count($this->intakeTelegramFake?->renderedTexts() ?? []);

        // A second press is not a second completion. The completion service
        // re-reads the status under its own lock and finds nothing to do.
        $this->postJson("/api/platform/requests/{$submission->id}/assigned", ['status' => 'done'])
            ->assertStatus(409);

        $this->assertSame(
            1,
            ActivationDataEntryTask::query()->where('starlink_account_id', $this->account->id)->count(),
            'a second data-entry task was created',
        );
        $this->assertSame(
            $before,
            count($this->intakeTelegramFake?->renderedTexts() ?? []),
            'the requester was told twice',
        );
    }

    public function test_a_web_completion_whose_number_names_no_account_is_refused(): void
    {
        /*
         * The page used to finish this as «منجز» with no account written and
         * only a log line to show for it. Now the whole completion is refused:
         * the request stays pending, no data-entry item appears, the requester
         * hears nothing, and the page gets a code it already words for a
         * person.
         */
        $submission = $this->submission('device_stop', 'WEBR2345');
        $submission->forceFill(['identifier_value' => '701'])->save();
        $telegram = $this->fakeIntakeTelegram();
        $this->loginAsOperator();

        $this->postJson("/api/platform/requests/{$submission->id}/assigned", ['status' => 'done'])
            ->assertStatus(404)
            ->assertJsonPath('code', 'account_not_matched');

        $this->assertSame(IntakeSubmission::STATUS_PENDING, $submission->fresh()->status);
        $this->assertSame('فعال', $this->account->fresh()->service_status);
        $this->assertSame(0, ActivationDataEntryTask::query()->count());
        $telegram->assertNotRendered(fn ($chat, $message) => (string) $chat === self::REQUESTER_CHAT);
    }

    // ---- the other families --------------------------------------------------

    public function test_a_fault_completion_has_no_account_effect_and_still_notifies(): void
    {
        // Fault and password change carry no `RequestLifecycleEffect`: nothing
        // about the account changes, and the request is simply finished. What
        // they DO share with the stop family is that the requester hears about
        // it — which the web never did either.
        $submission = $this->submission('fault', 'WEBD2345');
        $telegram = $this->fakeIntakeTelegram();
        $this->loginAsOperator();

        $this->postJson("/api/platform/requests/{$submission->id}/assigned", ['status' => 'done'])->assertOk();

        $this->assertSame(IntakeSubmission::STATUS_DONE, $submission->fresh()->status);
        $this->assertSame('فعال', $this->account->fresh()->service_status, 'a fault report changed the device state');
        $this->assertSame(0, ActivationDataEntryTask::query()->count());
        $telegram->assertRendered(fn ($chat, $message) => (string) $chat === self::REQUESTER_CHAT);
    }

    public function test_a_refusal_leaves_the_account_alone_and_still_notifies(): void
    {
        // «لم يتم الإيقاف» says the operation did not happen. Writing the
        // stop's service_status for it would record an outcome nobody produced.
        $submission = $this->submission('device_stop', 'WEBE2345');
        $telegram = $this->fakeIntakeTelegram();
        $this->loginAsOperator();

        $this->postJson("/api/platform/requests/{$submission->id}/assigned", ['status' => 'not_done'])->assertOk();

        $this->assertSame(IntakeSubmission::STATUS_NOT_DONE, $submission->fresh()->status);
        $this->assertSame('فعال', $this->account->fresh()->service_status);
        $this->assertSame(0, ActivationDataEntryTask::query()->count());
        $telegram->assertRendered(fn ($chat, $message) => (string) $chat === self::REQUESTER_CHAT);
    }

    public function test_the_web_action_surface_refuses_a_revert_to_pending(): void
    {
        // The bot never offered it, and re-opening a completed lifecycle
        // request would let its effects run a second time.
        $submission = $this->submission('device_stop', 'WEBF2345');
        $this->fakeIntakeTelegram();
        $this->loginAsOperator();

        $this->postJson("/api/platform/requests/{$submission->id}/assigned", ['status' => 'pending'])
            ->assertStatus(422)->assertJsonPath('code', 'invalid_status');

        $this->assertSame(IntakeSubmission::STATUS_PENDING, $submission->fresh()->status);
    }

    public function test_a_note_only_update_still_works_and_changes_no_status(): void
    {
        $submission = $this->submission('fault', 'WEBG2345');
        $this->fakeIntakeTelegram();
        $this->loginAsOperator();

        $this->postJson("/api/platform/requests/{$submission->id}/assigned", ['note' => 'تمت المتابعة'])
            ->assertOk();

        $this->assertSame('تمت المتابعة', $submission->fresh()->note);
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $submission->fresh()->status);
    }

    // ---- fixture -------------------------------------------------------------

    private function submission(string $command, string $reference): IntakeSubmission
    {
        $submission = IntakeSubmission::create([
            'reference' => $reference,
            'command' => $command,
            'identifier_type' => 'account_number',
            'identifier_value' => '700',
            'sender_telegram_id' => self::REQUESTER_CHAT,
            'sender_label' => 'المرسل',
            'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => IntakeSubmission::APPROVAL_NOT_REQUIRED,
            'owner_operator_id' => $this->operator->id,
            'classification_id' => $this->account->classification_id,
        ]);

        return $submission->fresh();
    }

    private function seedBranchAndOperator(): void
    {
        $classification = Classification::create(['name' => 'شركة الشام']);
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => 'فرع الشمال'])->save();
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => 'مدرسة الزهور'])->save();

        $this->account = StarlinkAccount::createWithNumber(['account_number' => '700']);
        $this->account->forceFill([
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
            'service_status' => 'فعال',
        ])->save();

        $this->owner = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $this->operator = IntakeOperator::create([
            'user_id' => $this->owner->id,
            'telegram_id' => '7700001',
            'is_active' => true,
        ]);
        $this->operator->assignedClassifications()->sync([$classification->id]);
    }

    private function loginAsOperator(): void
    {
        $service = app(TwoFactorService::class);
        $payload = $service->beginSetup($this->owner);
        $service->confirmSetup($this->owner, $this->totpCodeFor($payload['secret']));

        $this->actingAs($this->owner->fresh());
        $this->withSession(['2fa_verified_at' => time()]);
        $this->withHeaders(['Referer' => 'http://localhost/']);
    }

    private function totpCodeFor(string $secret): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $b32 = strtoupper((string) preg_replace('/[^A-Z2-7]/i', '', $secret));
        $out = '';
        $buffer = 0;
        $bits = 0;
        for ($i = 0, $n = strlen($b32); $i < $n; $i++) {
            $buffer = ($buffer << 5) | (int) strpos($alphabet, $b32[$i]);
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($buffer >> $bits) & 0xFF);
            }
        }
        $hash = hash_hmac('sha1', pack('N*', 0).pack('N*', (int) floor(time() / 30)), $out, true);
        $offset = ord($hash[strlen($hash) - 1]) & 0x0F;
        $value = ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | (ord($hash[$offset + 3]) & 0xFF);

        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }
}
