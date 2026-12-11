<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Models\IntakeCompletionDraft;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * Who may complete which request — pinned, because this workstream must not
 * move it.
 *
 * There are two authorization systems here and they are not related:
 *
 *   stop / temporary stop / reactivation
 *       the intake OPERATOR, via IntakeAuthorizationService::operatorCanManage()
 *       — an identity in `intake_operators`, plus a classification assignment,
 *       ownership of the submission, or platform admin. No permission key is
 *       consulted.
 *
 *   new activation (تم التفعيل / لم يتم التفعيل)
 *       the holder of `starlink-intake.activations.process`, which the billing
 *       role carries. A different mechanism entirely, on a different callback
 *       prefix.
 *
 * The completion card changed what completion DOES. These tests exist to prove
 * it changed nothing about who may do it — the easiest way to break an
 * authorization model is to add a feature beside it and let the new path be
 * looser than the old one.
 */
final class CompletionAuthorizationTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    /** @return list<array{0:string}> */
    public static function lifecycleCommands(): array
    {
        return [['device_stop'], ['device_temporary_stop'], ['stopped_device_reactivation']];
    }

    // ---- the operator keeps every one of these -----------------------------

    #[DataProvider('lifecycleCommands')]
    public function test_the_operator_can_complete_it(string $command): void
    {
        [$operator, $submission, $account] = $this->fixture($command);
        $this->fakeIntakeTelegram();

        $this->press($operator, "st:done:{$submission->id}");
        $this->press($operator, "cf:done:{$submission->id}");

        $this->assertSame(IntakeSubmission::STATUS_DONE, $submission->fresh()->status, "an operator could not complete {$command}");
        $this->assertNotSame(
            ServiceStatus::NotYetActivated->value,
            $account->fresh()->service_status,
            "completing {$command} did not reach the account",
        );
    }

    // ---- and nobody else gains it ------------------------------------------

    public function test_the_activations_permission_alone_does_not_confer_operator_completion(): void
    {
        /*
         * The specific regression this workstream could have introduced.
         *
         * Billing holds `starlink-intake.activations.process` for new
         * activations. That permission must not become a way into the stop /
         * temporary stop / reactivation completion, which is the operator's —
         * and it does not, because the operator path never asks about
         * permissions at all: it asks whether there is an active
         * `intake_operators` row for this chat id.
         */
        [$operator, $submission] = $this->fixture('device_stop');

        $billing = User::factory()->create([
            'role' => User::ROLE_BILLING,
            'telegram_chat_id' => '900',
            'telegram_linked_at' => now(),
        ]);
        app(PlatformPermissionService::class)->allows($billing, PlatformPermissionService::ACTIVATIONS_PROCESS);
        $this->fakeIntakeTelegram();

        $this->pressAs('900', "st:done:{$submission->id}");

        $this->assertSame(IntakeSubmission::STATUS_PENDING, $submission->fresh()->status);
        $this->assertSame(0, IntakeCompletionDraft::query()->count(), 'a card was opened for somebody who may not complete this');
    }

    public function test_an_unknown_chat_cannot_open_the_card(): void
    {
        [, $submission] = $this->fixture('device_stop');
        $this->fakeIntakeTelegram();

        $this->pressAs('999999', "st:done:{$submission->id}");

        $this->assertSame(IntakeSubmission::STATUS_PENDING, $submission->fresh()->status);
        $this->assertSame(0, IntakeCompletionDraft::query()->count());
    }

    public function test_the_card_callbacks_are_refused_for_an_unauthorized_chat(): void
    {
        /*
         * The card's own buttons re-check, rather than trusting that whoever
         * sends `cf:` must have been shown the card. A callback carries
         * whatever the sender chose to send.
         */
        [$operator, $submission, $account] = $this->fixture('device_stop');
        $this->fakeIntakeTelegram();
        $this->press($operator, "st:done:{$submission->id}");

        $stranger = User::factory()->create(['telegram_chat_id' => '888', 'telegram_linked_at' => now()]);
        IntakeOperator::create(['user_id' => $stranger->id, 'telegram_id' => '888']);

        $this->pressAs('888', "cf:note:{$submission->id}");
        $this->pressAs('888', "cf:done:{$submission->id}");

        $this->assertSame(IntakeSubmission::STATUS_PENDING, $submission->fresh()->status, 'a stranger finalised the request');
        $this->assertSame(ServiceStatus::NotYetActivated->value, $account->fresh()->service_status);
    }

    public function test_a_deactivated_operator_loses_the_card(): void
    {
        [$operator, $submission] = $this->fixture('device_stop');
        $this->fakeIntakeTelegram();

        IntakeOperator::query()->whereKey($operator->id)->update(['is_active' => false]);

        $this->press($operator, "st:done:{$submission->id}");

        $this->assertSame(IntakeSubmission::STATUS_PENDING, $submission->fresh()->status);
        $this->assertSame(0, IntakeCompletionDraft::query()->count());
    }

    // ---- new activation belongs to Billing ---------------------------------

    public function test_operator_cannot_complete_a_new_activation(): void
    {
        /*
         * New activation completes through `ia:` tokens under the activations
         * permission, and its own workflow already writes the account. The
         * operator card must not appear beside it — two paths writing one
         * transition is how they start disagreeing.
         */
        [$operator, $submission] = $this->fixture('new_activation');
        $this->fakeIntakeTelegram();

        $this->press($operator, "st:done:{$submission->id}");

        $this->assertSame(0, IntakeCompletionDraft::query()->count(), 'the lifecycle card was offered for a new activation');
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $submission->fresh()->status);
        $this->assertDatabaseHas('audit_events', [
            'module' => 'starlink-intake',
            'action' => 'intake.submission.callback_denied',
        ]);
    }

    // ---- helpers -----------------------------------------------------------

    /** @return array{0:IntakeOperator,1:IntakeSubmission,2:StarlinkAccount} */
    private function fixture(string $command): array
    {
        $user = User::factory()->create([
            'is_admin' => true, 'telegram_chat_id' => '700', 'telegram_linked_at' => now(),
        ]);
        $operator = IntakeOperator::create(['user_id' => $user->id, 'telegram_id' => '700']);

        $account = StarlinkAccount::createWithNumber(['account_number' => '109']);
        $account->forceFill([
            'device_type' => DeviceType::Standard->value,
            'service_status' => ServiceStatus::NotYetActivated->value,
        ])->saveQuietly();

        $submission = IntakeSubmission::create([
            'reference' => 'REQAU'.random_int(1000, 9999),
            'command' => $command,
            'identifier_type' => 'account',
            'identifier_value' => '109',
            'sender_telegram_id' => '500',
            'owner_operator_id' => $operator->id,
            'status' => IntakeSubmission::STATUS_PENDING,
        ]);

        return [$operator, $submission->fresh(), $account->fresh()];
    }

    private function press(IntakeOperator $operator, string $data): void
    {
        $this->pressAs($operator->telegram_id, $data);
    }

    private function pressAs(string $telegramId, string $data): void
    {
        app(IntakeBotService::class)->handle(['callback_query' => [
            'id' => 'cbq'.random_int(1000, 9999),
            'from' => ['id' => $telegramId],
            'message' => ['chat' => ['id' => $telegramId]],
            'data' => $data,
        ]]);
    }
}
