<?php

declare(strict_types=1);

namespace Tests\Support\Intake;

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
use App\Modules\StarlinkIntake\Models\IntakeStopDueReminder;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\StopDueReminder\StopDueReminderOutcome;
use App\Modules\StarlinkIntake\Services\StopDueReminder\StopDueReminderService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;

/**
 * A Classification with one device, a Sender, a Supervisor and two Operators,
 * and the real Telegram flows to file, approve, convert and finish a stop —
 * for the near-due stop reminder tests.
 *
 * The device is 1300, billed on the 20th. The clock starts on 2026-10-18 at
 * 10:00 application time, so a stop filed now is two days ahead of its due
 * date and qualifies.
 */
trait StopDueReminderFixture
{
    use InteractsWithIntakeTelegram;

    protected const SENDER = '790100';

    protected const SUPERVISOR = '790200';

    protected const OWNER = '790300';

    protected const OTHER = '790400';

    protected const ACCOUNT = '1300';

    protected Classification $classification;

    protected StarlinkAccount $account;

    protected IntakeOperator $owner;

    protected IntakeOperator $other;

    protected FakeIntakeTelegramClient $telegram;

    protected function setUpStopDueFixture(): void
    {
        config()->set('starlink_intake.entity_bound.enabled', true);
        config()->set('starlink_intake.rate_limit.per_minute', 500);
        $this->travelTo($this->at('2026-10-18 10:00'));

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $this->classification->id, 'name' => 'فرع الشمال'])->save();
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => 'مدرسة الزهور'])->save();
        app(DistributionPlacePublicCodeService::class)->backfill(true);
        app(EntityPublicCodeService::class)->backfill(true);

        $this->account = StarlinkAccount::createWithNumber(['account_number' => self::ACCOUNT, 'type' => 'legacy']);
        $this->account->forceFill([
            'device_type' => DeviceType::Standard,
            'classification_id' => $this->classification->id,
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
            'allocation_status' => AllocationStatus::Activated,
            'service_status' => InventoryServiceStatus::ACTIVE,
            'inventory_service_status' => InventoryServiceStatus::ACTIVE,
            'activated_at' => now()->subMonth(),
            'payment_date' => '20',
            'payment_due_date' => '2026-10-20',
        ])->save();

        $sender = $this->platformUser(User::ROLE_SENDER, self::SENDER, ['entity_id' => $entity->id]);
        (new IntakeSender)->forceFill([
            'telegram_id' => self::SENDER,
            'label' => 'مرسل',
            'classification_id' => $this->classification->id,
            'entity_id' => $entity->id,
            'user_id' => $sender->id,
            'is_active' => true,
        ])->save();

        $supervisorUser = $this->platformUser(User::ROLE_CLASSIFICATION_SUPERVISOR, self::SUPERVISOR, ['classification_id' => $this->classification->id]);
        $party = IntakeParty::create(['name' => 'شركة الشام']);
        $party->forceFill(['classification_id' => $this->classification->id])->save();
        $supervisor = IntakePartySupervisor::create([
            'intake_party_id' => $party->id,
            'classification_id' => $this->classification->id,
            'name' => 'المشرف',
            'telegram_id' => self::SUPERVISOR,
            'is_active' => true,
        ]);
        $supervisor->forceFill(['user_id' => $supervisorUser->id])->save();

        /*
         * The request's own Operator, and a second one. A request is filed
         * with an owner only when its Classification has exactly ONE eligible
         * Operator (2026-10-22: with several it waits to be claimed — it used
         * to go to whichever Operator was created first). These tests are about
         * a request that has its Operator, so the second one is assigned only
         * once the request is filed (`fileStop()`), and is then exactly the
         * other Operator of the Classification every test here needs.
         */
        $this->owner = $this->operator(self::OWNER);
        $this->other = $this->operator(self::OTHER, assigned: false);

        $this->telegram = $this->fakeIntakeTelegram();
    }

    protected function at(string $local): CarbonImmutable
    {
        return CarbonImmutable::parse($local, (string) config('app.timezone'));
    }

    protected function operator(string $chat, bool $assigned = true): IntakeOperator
    {
        $user = User::factory()->create(['telegram_chat_id' => $chat]);
        $operator = IntakeOperator::create(['user_id' => $user->id, 'telegram_id' => $chat, 'is_active' => true]);
        if ($assigned) {
            $operator->assignedClassifications()->sync([$this->classification->id]);
        }

        return $operator->fresh();
    }

    protected function dueOn(?string $date): void
    {
        DB::table('starlink_accounts')->where('id', $this->account->id)->update(['payment_due_date' => $date]);
    }

    // ---- flows ----------------------------------------------------------------------------

    /**
     * A request filed through the bot — by the Sender, pending its Supervisor,
     * unless `$chat` is somebody trusted to file their own.
     */
    protected function fileStop(string $menu = 'menu:stop', string $chat = self::SENDER): IntakeSubmission
    {
        $bot = app(IntakeBotService::class);
        $bot->handle($this->tap($chat, $menu));
        $bot->handle($this->message($chat, self::ACCOUNT));
        if ($menu !== 'menu:reactivate') {
            $bot->handle($this->message($chat, $menu === 'menu:fault' ? 'الجهاز لا يقلع' : 'الجهاز لم يعد مستخدماً'));
        }
        if ($menu === 'menu:fault') {
            $bot->handle($this->tap($chat, 'rq:priority:normal'));
        }
        $bot->handle($this->tap($chat, 'nt:skip'));
        $bot->handle($this->tap($chat, 'rv:send'));
        $this->resetConversations();
        // Filed with its one Operator as owner; now the Classification has its
        // second (see `setUpStopDueFixture()`).
        $this->other->assignedClassifications()->syncWithoutDetaching([$this->classification->id]);

        return IntakeSubmission::query()->latest('id')->firstOrFail();
    }

    protected function approve(IntakeSubmission $submission): void
    {
        $this->pressAs(self::SUPERVISOR, $this->approvalButton($submission, 'ap:ok:'));
    }

    protected function reject(IntakeSubmission $submission): void
    {
        $this->pressAs(self::SUPERVISOR, $this->approvalButton($submission, 'ap:no:'));
        $this->resetConversations();
    }

    /** «تحويل الطلب» by an Operator, from the card they hold. */
    protected function convert(IntakeSubmission $submission, string $code, IntakeOperator $operator): void
    {
        $revision = (int) $submission->fresh()->command_revision;
        $this->pressAs($operator->telegram_id, "cv:{$submission->id}:{$revision}");
        $this->pressAs($operator->telegram_id, "cvt:{$submission->id}:{$revision}:{$code}");
        app(IntakeBotService::class)->handle($this->message($operator->telegram_id, 'التشخيص الفعلي بعد فحص الجهاز'));
        $this->resetConversations();
    }

    /** «تم» → «إنهاء» on the Operator's card: the real completion. */
    protected function finish(IntakeSubmission $submission, IntakeOperator $operator): void
    {
        $revision = (int) $submission->fresh()->command_revision;
        $this->pressAs($operator->telegram_id, "st:done:{$submission->id}:{$revision}");
        $this->pressAs($operator->telegram_id, "cf:done:{$submission->id}");
        $this->resetConversations();
    }

    protected function pressAs(string $chat, string $data): void
    {
        app(IntakeBotService::class)->handle(['callback_query' => [
            'id' => (string) random_int(1000, 99999),
            'from' => ['id' => $chat],
            'message' => ['message_id' => 5000, 'chat' => ['id' => $chat, 'type' => 'private']],
            'data' => $data,
        ]]);
    }

    protected function sweep(): void
    {
        $this->artisan('intake:stop-due-reminders')->assertSuccessful();
    }

    protected function remind(IntakeStopDueReminder $reminder): StopDueReminderOutcome
    {
        return app(StopDueReminderService::class)->remind($reminder->id);
    }

    protected function reminderFor(IntakeSubmission $submission): ?IntakeStopDueReminder
    {
        return IntakeStopDueReminder::query()->where('submission_id', $submission->id)->latest('id')->first();
    }

    // ---- what the phones show -------------------------------------------------------------

    /** @return list<string> every near-due warning this chat was sent */
    protected function warningsTo(string $chat): array
    {
        return array_values(array_filter(
            $this->telegram->renderedTexts($chat),
            fn (string $text): bool => str_contains($text, 'تاريخ استحقاق هذا الجهاز') || str_starts_with($text, '⚠️ تذكير'),
        ));
    }

    /** @return list<string> every message this chat was sent about the request */
    protected function messagesAbout(string $chat, IntakeSubmission $submission): array
    {
        return array_values(array_filter(
            $this->telegram->renderedTexts($chat),
            fn (string $text): bool => str_contains($text, (string) $submission->reference),
        ));
    }

    private function approvalButton(IntakeSubmission $submission, string $prefix): string
    {
        foreach (array_reverse($this->telegram->renderHistoryFor(self::SUPERVISOR)) as $message) {
            foreach ($message->callbackData() as $callback) {
                if (str_starts_with($callback, $prefix.$submission->id)) {
                    return $callback;
                }
            }
        }

        $this->fail("the Supervisor was never sent an approval card for request {$submission->id}");
    }

    /** @param array<string,int> $grant */
    private function platformUser(string $role, string $chat, array $grant): User
    {
        $user = User::factory()->create(['email' => $role.'-'.$chat.'@reminder.test', 'password' => 'CorrectHorse99']);
        $user->forceFill(['role' => $role, 'telegram_chat_id' => $chat, 'telegram_linked_at' => now()])->save();
        (new UserScopeGrant)->forceFill($grant + ['user_id' => $user->id, 'granted_at' => now()])->save();

        return $user->fresh();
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

    private function resetConversations(): void
    {
        IntakeConversation::query()->delete();
        foreach ([self::SENDER, self::SUPERVISOR, self::OWNER, self::OTHER] as $chat) {
            RateLimiter::clear('intake:'.$chat);
            RateLimiter::clear('intake-bot:'.$chat);
        }
    }
}
