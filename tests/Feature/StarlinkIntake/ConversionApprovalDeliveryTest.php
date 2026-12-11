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
use App\Modules\StarlinkIntake\Enums\ActivationDeliveryStatus;
use App\Modules\StarlinkIntake\Models\IntakeConversionApprovalDelivery as Delivery;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Conversion\ConversionApprovalDeliveryService;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\Support\Telegram\RenderedTelegramMessage;
use Tests\TestCase;

/**
 * The Classification Supervisor's card for an Operator's conversion is a
 * durable delivery with a bounded retry — and never a stale card.
 *
 * Every conversion waits for a Supervisor, so a card that never arrived left
 * the request pending with nobody told: it used to be one `sendMessage` after
 * commit. Now it is owed inside the conversion transaction, sent after it,
 * retried by `intake:conversion-approvals-recover`, and re-checked at every
 * send against the request as it NOW is.
 */
final class ConversionApprovalDeliveryTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private const REQUESTER = '881100';

    private const SUPERVISOR = '881200';

    private const SECOND_SUPERVISOR = '881210';

    private const OPERATOR = '881300';

    private const CARD = 5100;

    private Classification $classification;

    private Entity $entity;

    private DistributionPlace $place;

    private IntakeOperator $operator;

    private FakeIntakeTelegramClient $telegram;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('starlink_intake.rate_limit.per_minute', 500);

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->entity = new Entity;
        $this->entity->forceFill(['classification_id' => $this->classification->id, 'name' => 'فرع الشمال'])->save();
        $this->place = new DistributionPlace;
        $this->place->forceFill(['entity_id' => $this->entity->id, 'name' => 'مدرسة الزهور'])->save();

        $account = StarlinkAccount::createWithNumber(['account_number' => '1300']);
        $account->forceFill([
            'device_type' => DeviceType::Standard->value,
            'service_status' => ServiceStatus::Suspended->value,
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
        ])->saveQuietly();

        $this->supervisor(self::SUPERVISOR, $this->classification);
        $this->operator = $this->operator(self::OPERATOR, $this->classification);
        $this->telegram = $this->fakeIntakeTelegram();
    }

    // A. -------------------------------------------------------------------------

    public function test_a_card_that_arrives_is_sent_exactly_once(): void
    {
        $submission = $this->fault();
        $this->convert($submission);

        $this->assertCount(1, $this->actionableCards(self::SUPERVISOR));
        $this->assertSame(['ap:ok:'.$submission->id.':1', 'ap:no:'.$submission->id.':1'], $this->actionableCards(self::SUPERVISOR)[0]->callbackData());
        $delivery = Delivery::query()->sole();
        $this->assertSame(ActivationDeliveryStatus::Sent->value, $delivery->status);
        $this->assertSame(1, $delivery->attempt_count);
        $this->assertSame(1, $delivery->revision);

        $this->travel(30)->minutes();
        $this->recover();
        $this->assertCount(1, $this->actionableCards(self::SUPERVISOR), 'a confirmed card was sent again');
    }

    // B, C. ------------------------------------------------------------------------

    public function test_a_failed_card_leaves_the_conversion_pending_and_is_retried_until_it_lands(): void
    {
        $submission = $this->fault();
        $this->telegram->failSendsWhen(fn (string $chat): bool => $chat === self::SUPERVISOR);

        $this->convert($submission);

        // B. The conversion committed and waits; the card is owed, not lost.
        $fresh = $submission->fresh();
        $this->assertSame('stopped_device_reactivation', $fresh->command);
        $this->assertSame(1, (int) $fresh->command_revision);
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $fresh->approval_status);
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $fresh->status);
        $delivery = Delivery::query()->sole();
        $this->assertSame(ActivationDeliveryStatus::Failed->value, $delivery->status);
        $this->assertCount(0, $this->actionableCards(self::SUPERVISOR));

        // Inside the backoff nothing is tried.
        $this->recover();
        $this->assertSame(1, $delivery->fresh()->attempt_count);

        // C. Later it lands, once.
        $this->telegram->stopFailing();
        $this->travel(6)->minutes();
        $this->recover();
        $this->assertSame(ActivationDeliveryStatus::Sent->value, $delivery->fresh()->status);
        $this->assertSame(2, $delivery->fresh()->attempt_count);
        $this->assertCount(1, $this->actionableCards(self::SUPERVISOR));

        $this->travel(30)->minutes();
        $this->recover();
        $this->assertCount(1, $this->actionableCards(self::SUPERVISOR));
    }

    public function test_retries_are_bounded(): void
    {
        config()->set('starlink_intake.activation_workflow.recovery.automatic_retry_limit', 3);
        $this->telegram->failSendsWhen(fn (string $chat): bool => $chat === self::SUPERVISOR);
        $this->convert($this->fault());

        foreach (range(1, 5) as $ignored) {
            $this->travel(6)->minutes();
            $this->recover();
        }

        $this->assertSame(3, Delivery::query()->sole()->attempt_count);
        $this->assertSame(ActivationDeliveryStatus::Failed->value, Delivery::query()->sole()->status);
    }

    // D. -------------------------------------------------------------------------

    public function test_a_conversion_decided_before_the_retry_is_never_sent_as_a_stale_card(): void
    {
        $this->supervisor(self::SECOND_SUPERVISOR, $this->classification);
        $submission = $this->fault();
        $this->telegram->failSendsWhen(fn (string $chat): bool => $chat === self::SUPERVISOR);
        $this->convert($submission);

        // The second Supervisor got theirs and approves before the retry.
        $this->tapAs(self::SECOND_SUPERVISOR, 'ap:ok:'.$submission->id.':1', 7000);
        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $submission->fresh()->approval_status);

        $this->telegram->stopFailing();
        $this->travel(6)->minutes();
        $this->recover();

        $mine = Delivery::query()->whereHas('supervisor', fn ($q) => $q->where('telegram_id', self::SUPERVISOR))->sole();
        $this->assertSame(Delivery::STATUS_SUPERSEDED, $mine->status);
        $this->assertSame('conversion_decided', $mine->error_code);
        $this->assertCount(0, $this->actionableCards(self::SUPERVISOR));
    }

    // E. -------------------------------------------------------------------------

    public function test_a_newer_revision_retires_the_old_card_and_owes_a_new_one(): void
    {
        $this->supervisor(self::SECOND_SUPERVISOR, $this->classification);
        $submission = $this->fault();
        $this->telegram->failSendsWhen(fn (string $chat): bool => $chat === self::SUPERVISOR);
        $this->convert($submission);

        // Rejected (restored at revision 2), then converted again (revision 3).
        $this->tapAs(self::SECOND_SUPERVISOR, 'ap:no:'.$submission->id.':1', 7001);
        $this->assertSame(2, (int) $submission->fresh()->command_revision);
        $this->telegram->stopFailing();
        $this->convert($submission->fresh(), 'r', 'ما زال موقوفاً في Starlink فعلاً');
        $this->assertSame(3, (int) $submission->fresh()->command_revision);

        $this->travel(6)->minutes();
        $this->recover();

        $old = Delivery::query()->where('revision', 1)->whereHas('supervisor', fn ($q) => $q->where('telegram_id', self::SUPERVISOR))->sole();
        $this->assertSame(Delivery::STATUS_SUPERSEDED, $old->status);
        $this->assertSame('revision_moved', $old->error_code);

        // The only card this Supervisor ever held is the revision-3 one.
        $cards = $this->actionableCards(self::SUPERVISOR);
        $this->assertCount(1, $cards);
        $this->assertSame(['ap:ok:'.$submission->id.':3', 'ap:no:'.$submission->id.':3'], $cards[0]->callbackData());
    }

    public function test_the_claim_itself_refuses_a_card_at_its_limit_or_already_sent(): void
    {
        // Asked directly: the recovery's candidate query pre-filters both, so
        // only this proves the claim refuses them under its own lock.
        config()->set('starlink_intake.activation_workflow.recovery.automatic_retry_limit', 3);
        $this->telegram->failSendsWhen(fn (string $chat): bool => $chat === self::SUPERVISOR);
        $this->convert($this->fault());
        $this->telegram->stopFailing();
        $delivery = Delivery::query()->sole();
        $cards = app(ConversionApprovalDeliveryService::class);

        $delivery->forceFill(['attempt_count' => 3, 'last_attempt_at' => now()->subHour()])->save();
        $this->assertSame('not_eligible', $cards->retry($delivery->id), 'past the limit');

        $delivery->forceFill(['status' => ActivationDeliveryStatus::Sent->value, 'attempt_count' => 1])->save();
        $this->assertSame('not_eligible', $cards->retry($delivery->id), 'already sent');

        $this->assertCount(0, $this->actionableCards(self::SUPERVISOR));
    }

    // F. (SQLite half; the real race is MySqlActivationDeliveryConcurrencyTest) ----

    public function test_a_card_held_by_another_worker_is_not_sent_twice(): void
    {
        $this->telegram->failSendsWhen(fn (string $chat): bool => $chat === self::SUPERVISOR);
        $this->convert($this->fault());
        $this->telegram->stopFailing();
        $this->travel(6)->minutes();
        Delivery::query()->update(['status' => ActivationDeliveryStatus::Sending->value, 'last_attempt_at' => now()]);

        $this->recover();

        $this->assertSame(ActivationDeliveryStatus::Sending->value, Delivery::query()->sole()->status);
        $this->assertCount(0, $this->actionableCards(self::SUPERVISOR));
    }

    public function test_an_abandoned_lease_becomes_uncertain_and_is_never_resent(): void
    {
        $this->telegram->failSendsWhen(fn (string $chat): bool => $chat === self::SUPERVISOR);
        $this->convert($this->fault());
        $this->telegram->stopFailing();
        Delivery::query()->update(['status' => ActivationDeliveryStatus::Sending->value, 'last_attempt_at' => now()]);

        $this->travel(20)->minutes();
        $this->recover();
        $this->assertSame(ActivationDeliveryStatus::Uncertain->value, Delivery::query()->sole()->status);
        $this->travel(20)->minutes();
        $this->recover();
        $this->assertSame(ActivationDeliveryStatus::Uncertain->value, Delivery::query()->sole()->status);
        $this->assertCount(0, $this->actionableCards(self::SUPERVISOR));
    }

    // G, H. ------------------------------------------------------------------------

    public function test_the_converter_and_supervisors_elsewhere_are_never_owed_a_card(): void
    {
        // The converting Operator also sits on the Supervisor rota: they may
        // not decide their own conversion, so no card is owed to them.
        $this->supervisor(self::OPERATOR, $this->classification);
        $elsewhere = Classification::create(['name' => 'شركة أخرى']);
        $this->supervisor('881900', $elsewhere);

        $submission = $this->fault();
        $this->convert($submission);

        $this->assertSame([self::SUPERVISOR], Delivery::query()->with('supervisor')->get()->pluck('supervisor.telegram_id')->all());
        $this->assertCount(1, $this->actionableCards(self::SUPERVISOR));
        $this->assertCount(0, $this->actionableCards(self::OPERATOR));
        $this->assertCount(0, $this->actionableCards('881900'));
    }

    public function test_a_supervisor_removed_before_the_retry_is_not_sent_the_card(): void
    {
        $this->telegram->failSendsWhen(fn (string $chat): bool => $chat === self::SUPERVISOR);
        $submission = $this->fault();
        $this->convert($submission);
        IntakePartySupervisor::query()->where('telegram_id', self::SUPERVISOR)->update(['is_active' => false]);

        $this->telegram->stopFailing();
        $this->travel(6)->minutes();
        $this->recover();

        $this->assertSame('supervisor_not_eligible', Delivery::query()->sole()->error_code);
        $this->assertCount(0, $this->actionableCards(self::SUPERVISOR));
        // The request still waits, and the web Request Center still lists it.
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
    }

    public function test_the_retry_command_is_scheduled_and_answers(): void
    {
        $commands = collect($this->app->make(Schedule::class)->events())->map(fn ($event) => (string) $event->command)->implode("\n");
        $this->assertStringContainsString('intake:conversion-approvals-recover', $commands);

        $this->artisan('intake:conversion-approvals-recover', ['--dry-run' => true])
            ->expectsOutputToContain('conversion_approvals: dry_run')
            ->assertSuccessful();
    }

    // ---- helpers --------------------------------------------------------------------

    private function recover(): void
    {
        $this->artisan('intake:conversion-approvals-recover')->assertSuccessful();
    }

    /**
     * Cards that actually reached this chat carrying approval buttons.
     *
     * @return list<RenderedTelegramMessage>
     */
    private function actionableCards(string $chatId): array
    {
        return array_values(array_filter(
            $this->telegram->renderHistoryFor($chatId),
            fn (RenderedTelegramMessage $m): bool => $m->ok && collect($m->callbackData())->contains(fn (string $d): bool => str_starts_with($d, 'ap:')),
        ));
    }

    private function fault(): IntakeSubmission
    {
        return IntakeSubmission::create([
            'reference' => 'CNV'.random_int(10000, 99999),
            'command' => 'fault',
            'identifier_type' => 'account_number',
            'identifier_value' => '1300',
            'sender_telegram_id' => self::REQUESTER,
            'owner_operator_id' => $this->operator->id,
            'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => IntakeSubmission::APPROVAL_NOT_REQUIRED,
            'priority' => 'normal',
            'payload' => ['problem' => 'الإنترنت لا يعمل'],
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
        ])->fresh();
    }

    private function convert(IntakeSubmission $submission, string $code = 'r', string $reason = 'الجهاز موجود بحالة إيقاف مؤقت في Starlink.'): void
    {
        $rev = (int) $submission->fresh()->command_revision;
        $this->tapAs(self::OPERATOR, "cv:{$submission->id}:{$rev}", self::CARD);
        $this->tapAs(self::OPERATOR, "cvt:{$submission->id}:{$rev}:{$code}", self::CARD);
        $this->app->make(IntakeBotService::class)->handle(['message' => [
            'message_id' => random_int(1000, 99999),
            'chat' => ['id' => self::OPERATOR, 'type' => 'private'],
            'from' => ['id' => self::OPERATOR],
            'text' => $reason,
        ]]);
    }

    private function supervisor(string $telegramId, Classification $classification): IntakePartySupervisor
    {
        return IntakePartySupervisor::create([
            'classification_id' => $classification->id,
            'name' => 'مشرف '.$telegramId,
            'telegram_id' => $telegramId,
            'is_active' => true,
        ]);
    }

    private function operator(string $telegramId, Classification $classification): IntakeOperator
    {
        $user = User::factory()->create(['name' => 'Op '.$telegramId, 'telegram_chat_id' => $telegramId]);
        $operator = IntakeOperator::create(['user_id' => $user->id, 'telegram_id' => $telegramId, 'is_active' => true]);
        $operator->assignedClassifications()->sync([$classification->id]);

        return $operator->fresh();
    }

    private function tapAs(string $chatId, string $data, int $messageId): void
    {
        $this->app->make(IntakeBotService::class)->handle(['callback_query' => [
            'id' => (string) random_int(1000, 99999),
            'from' => ['id' => $chatId],
            'message' => ['message_id' => $messageId, 'chat' => ['id' => $chatId]],
            'data' => $data,
        ]]);
    }
}
