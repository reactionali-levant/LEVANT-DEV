<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Enums\ActivationActionType;
use App\Modules\StarlinkIntake\Enums\ActivationDeliveryStatus;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Enums\FailurePromptStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationAction;
use App\Modules\StarlinkIntake\Models\IntakeActivationDelivery;
use App\Modules\StarlinkIntake\Models\IntakeActivationFailurePrompt;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeActivationOperatorNotice;
use App\Modules\StarlinkIntake\Models\IntakeBotAdmin;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\ActivationTelegramHandler;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use Tests\Support\Telegram\FakeIntakeTelegramClient;

/**
 * The world an «الايميل مستخدم» test needs: activation destinations, a
 * supplier (Billing processor) on chat 900, a requester on 500, two
 * Classifications, and helpers to build an attempt the supplier has already
 * said «لم يتم التفعيل» on. Shared by the rollover, hold and notice-recovery
 * tests so they describe one fixture.
 */
trait EmailUsedFixtures
{
    private const SUPPLIER = '900';

    private const SENDER = '500';

    private const SERIAL = '4PBA05918910';

    private FakeIntakeTelegramClient $telegram;

    private User $billing;

    private Classification $company;

    private Classification $otherCompany;

    private Entity $entity;

    private DistributionPlace $place;

    protected function setUpEmailUsedFixtures(): void
    {
        config()->set('starlink_intake.activation_workflow.enabled', true);
        $settings = new IntakeBotSetting;
        $settings->forceFill([
            'id' => IntakeBotSetting::SINGLETON_ID,
            'activation_group_chat_id' => '-1001', 'activation_group_topic_id' => 10,
            'billing_group_chat_id' => '-1002', 'billing_group_topic_id' => 20,
        ])->save();

        $this->telegram = new FakeIntakeTelegramClient;
        $this->app->instance(IntakeTelegramClient::class, $this->telegram);

        $this->billing = User::factory()->create();
        $this->billing->forceFill(['role' => User::ROLE_BILLING, 'telegram_chat_id' => self::SUPPLIER])->save();

        $this->company = Classification::create(['name' => 'شركة الشام']);
        $this->otherCompany = Classification::create(['name' => 'شركة أخرى']);
        $this->entity = $this->company->entities()->create(['name' => 'الفرع']);
        $this->place = $this->entity->distributionPlaces()->create(['name' => 'المستودع']);
    }

    // ---- helpers ---------------------------------------------------------------------

    private function tap(string $data, string $from = self::SUPPLIER): void
    {
        app(ActivationTelegramHandler::class)->handleCallback([
            'id' => 'cb'.random_int(1000, 99999), 'data' => $data,
            'from' => ['id' => (int) $from],
            'message' => ['message_id' => 555, 'chat' => ['id' => (int) $from]],
        ]);
    }

    private function assertSenderHeardNothing(): void
    {
        $this->assertSame([], $this->telegram->renderedTexts(self::SENDER), 'the requester must hear nothing');
    }

    private function readyStock(string $number, DeviceType $type = DeviceType::Standard): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'device_type' => $type->value,
            'service_status' => ServiceStatus::ReadyForActivation->value,
        ])->saveQuietly();

        return $account->fresh();
    }

    private function otherBilling(string $chatId): User
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => User::ROLE_BILLING, 'telegram_chat_id' => $chatId])->save();

        return $user;
    }

    /** @param list<Classification> $classifications */
    private function operator(string $telegramId, array $classifications, bool $active = true, bool $userDisabled = false): IntakeOperator
    {
        $user = User::factory()->create(['name' => 'Op '.$telegramId, 'telegram_chat_id' => $telegramId]);
        if ($userDisabled) {
            $user->forceFill(['disabled_at' => now()])->save();
        }
        $operator = IntakeOperator::create(['user_id' => $user->id, 'telegram_id' => $telegramId, 'is_active' => $active]);
        $operator->assignedClassifications()->sync(array_map(fn (Classification $c): int => $c->id, $classifications));

        return $operator->fresh();
    }

    /** Somebody `ActivationOperationalNotifier` tells: an intake bot admin receiving operational alerts. */
    private function alertRecipient(string $telegramId, bool $receives = true): IntakeBotAdmin
    {
        return IntakeBotAdmin::create([
            'telegram_id' => $telegramId, 'name' => 'Ops '.$telegramId,
            'is_active' => true, 'can_receive_operational_alerts' => $receives,
        ]);
    }

    /**
     * A notice row the rollover or hold planned for an Operator BEFORE New
     * Activation stopped being Operator work (2026-10-17). Nothing plans one
     * now, so a test of what happens to them after the deploy writes it.
     */
    private function noticeOwedBefore(
        IntakeActivationJob $job,
        IntakeOperator $operator,
        string $kind,
        ActivationDeliveryStatus $status = ActivationDeliveryStatus::Pending,
        int $attempts = 0,
    ): IntakeActivationOperatorNotice {
        $notice = new IntakeActivationOperatorNotice;
        $notice->forceFill([
            'activation_job_id' => $job->id, 'operator_id' => $operator->id, 'kind' => $kind,
            'status' => $status->value, 'attempt_count' => $attempts,
            'last_attempt_at' => $attempts > 0 ? now()->subMinutes(10) : null,
        ])->save();

        return $notice->fresh();
    }

    /** @return array{IntakeActivationJob} */
    private function pendingJobWithFailToken(): array
    {
        [$job] = $this->awaitingJob(withPrompt: false, status: ActivationStatus::Pending);
        IntakeActivationAction::where('activation_job_id', $job->id)->update(['invalidated_at' => null, 'claimed_at' => null, 'claimed_by_user_id' => null]);

        return [$job];
    }

    /**
     * An attempt the supplier has already said «لم يتم التفعيل» on: dispatched to
     * both groups, its activate token invalidated, its fail token claimed and a
     * reason prompt open — exactly what `confirmFailurePrompt` leaves.
     *
     * @return array{IntakeActivationJob,StarlinkAccount,IntakeActivationFailurePrompt|null}
     */
    private function awaitingJob(
        string $reference = 'REQK0001',
        string $number = '770',
        string $serial = self::SERIAL,
        ?Classification $classification = null,
        ?User $billing = null,
        bool $ownSerial = false,
        bool $withPrompt = true,
        ActivationStatus $status = ActivationStatus::AwaitingFailureReason,
    ): array {
        $classification ??= $this->company;
        $billing ??= $this->billing;
        $entity = $classification->is($this->company) ? $this->entity : $classification->entities()->create(['name' => 'فرع '.$reference]);
        $place = $classification->is($this->company) ? $this->place : $entity->distributionPlaces()->create(['name' => 'مكان '.$reference]);

        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'device_type' => DeviceType::Standard->value,
            'service_status' => $ownSerial ? ServiceStatus::NotYetActivated->value : ServiceStatus::ReadyForActivation->value,
            'serial_number' => $ownSerial ? $serial : null,
            'classification_id' => $ownSerial ? $classification->id : $this->otherCompany->id,
            'entity_id' => $ownSerial ? $entity->id : null,
            'notes' => 'ملاحظة قديمة عن الحساب',
            'row_color' => '#FF0000',
            'financial_value_amount' => '65',
        ])->saveQuietly();

        $submission = IntakeSubmission::create([
            'reference' => $reference, 'command' => 'new_activation',
            'identifier_type' => 'serial', 'identifier_value' => $serial,
            'holder_name' => 'Ahmad Ali', 'entity' => $entity->name, 'distribution_place' => $place->name,
            'device_type' => 'standard', 'sender_telegram_id' => self::SENDER,
            'classification_id' => $classification->id, 'entity_id' => $entity->id, 'distribution_place_id' => $place->id,
            'priority' => 'normal', 'status' => 'pending', 'approval_status' => 'approved', 'package' => '100gb',
        ]);

        $job = IntakeActivationJob::create([
            'submission_id' => $submission->id, 'attempt_number' => 1,
            'starlink_account_id' => $account->id,
            'classification_id' => $classification->id, 'entity_id' => $entity->id, 'distribution_place_id' => $place->id,
            'classification_name_snapshot' => $classification->name, 'device_type' => DeviceType::Standard,
            'package' => '100gb', 'identifier_type' => 'serial', 'identifier_value' => $serial,
            'customer_name' => 'Ahmad Ali', 'entity' => $entity->name, 'distribution_place' => $place->name,
            'status' => $status,
        ]);

        foreach ([['activation', '-1001', 101], ['billing', '-1002', 202]] as [$destination, $chat, $messageId]) {
            IntakeActivationDelivery::create([
                'activation_job_id' => $job->id, 'destination' => $destination,
                'telegram_chat_id' => $chat, 'telegram_topic_id' => $destination === 'activation' ? 10 : 20,
                'telegram_message_id' => $messageId, 'status' => ActivationDeliveryStatus::Sent,
            ]);
        }
        $suffix = $reference === 'REQK0001' ? '' : '_'.$reference;
        (new IntakeActivationAction)->forceFill([
            'activation_job_id' => $job->id, 'action' => ActivationActionType::Activate,
            'token_hash' => hash('sha256', 'activate_token_1234567890abc'.$suffix),
            'expires_at' => now()->addHour(), 'invalidated_at' => now(),
        ])->save();
        (new IntakeActivationAction)->forceFill([
            'activation_job_id' => $job->id, 'action' => ActivationActionType::Fail,
            'token_hash' => hash('sha256', 'fail_token_1234567890abc'.$suffix),
            'expires_at' => now()->addHour(), 'claimed_by_user_id' => $billing->id, 'claimed_at' => now(),
        ])->save();

        $prompt = $withPrompt ? IntakeActivationFailurePrompt::create([
            'activation_job_id' => $job->id,
            'billing_user_id' => $billing->id,
            'telegram_user_id' => (string) $billing->telegram_chat_id,
            'telegram_message_id' => 77,
            'status' => FailurePromptStatus::Ready,
            'expires_at' => now()->addMinutes(10),
        ]) : null;

        return [$job, $account->fresh(), $prompt];
    }
}
