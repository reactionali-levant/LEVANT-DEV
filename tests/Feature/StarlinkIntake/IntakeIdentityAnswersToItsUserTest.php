<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Approval\ApprovalCardRecipients;
use App\Modules\StarlinkIntake\Services\IntakeApprovalService;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use App\Platform\Auth\Services\TelegramLinkService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * A Platform User's Telegram chat is the person's one identity (2026-10-16).
 *
 * Every Intake row linked to the user moves with it in one transaction, and
 * the bot answers a linked row only while its user holds the chat and is not
 * disabled. A row with no user is a compatibility identity from before
 * accounts and keeps answering by its own chat. The Operator rule is the same
 * and lives in OperatorCallbackChatBindingTest.
 */
final class IntakeIdentityAnswersToItsUserTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private Classification $classification;

    private FakeIntakeTelegramClient $telegram;

    /** @var array<string,int> how much of each chat's history was there before the last message */
    private array $mark = [];

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('starlink_intake.rate_limit.per_minute', 500);
        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->telegram = $this->fakeIntakeTelegram();
    }

    public function test_one_relink_moves_every_row_of_the_person_and_nobody_elses(): void
    {
        $person = User::factory()->create(['telegram_chat_id' => '820100']);
        $sender = $this->sender('820100', $person);
        $supervisor = $this->supervisor('820100', $person);
        $operator = IntakeOperator::create(['user_id' => $person->id, 'telegram_id' => '820100', 'is_active' => false]);
        $other = User::factory()->create(['telegram_chat_id' => '820200']);
        $othersRow = $this->sender('820200', $other);

        app(TelegramLinkService::class)->link(User::factory()->create(['is_admin' => true]), $person, '820999');

        $this->assertSame('820999', $sender->fresh()->telegram_id);
        $this->assertSame('820999', $supervisor->fresh()->telegram_id);
        $this->assertSame('820999', $operator->fresh()->telegram_id, 'an inactive row stayed on the old phone');
        $this->assertSame('820200', $othersRow->fresh()->telegram_id, "another person's row moved");
    }

    public function test_a_refused_relink_moves_nothing(): void
    {
        $person = User::factory()->create(['telegram_chat_id' => '820100']);
        $sender = $this->sender('820100', $person);
        $this->sender('820999', null); // a compatibility row on the target chat

        try {
            app(TelegramLinkService::class)->link(User::factory()->create(['is_admin' => true]), $person, '820999');
            $this->fail('a chat another identity answers to was taken over');
        } catch (\InvalidArgumentException $refused) {
            $this->assertSame(TelegramLinkService::ERR_CHAT_HELD, $refused->getMessage());
        }

        $this->assertSame('820100', $person->fresh()->telegram_chat_id);
        $this->assertSame('820100', $sender->fresh()->telegram_id);
    }

    public function test_the_bot_answers_a_linked_sender_only_while_its_user_holds_the_chat_and_is_live(): void
    {
        $person = User::factory()->create(['telegram_chat_id' => '820100']);
        $this->sender('820100', $person);

        $this->say('820100', '/help');
        $this->assertHelped('820100', 'control: the linked Sender is answered');

        $person->forceFill(['disabled_at' => now()])->save();
        $this->say('820100', '/help');
        $this->assertNotHelpedSinceLast('820100', 'a disabled user\'s Sender was answered');

        $person->forceFill(['disabled_at' => null, 'telegram_chat_id' => '820555'])->save();
        $this->say('820100', '/help');
        $this->assertNotHelpedSinceLast('820100', 'a Sender row left on a number its user no longer holds was answered');
    }

    public function test_a_compatibility_sender_with_no_user_still_answers_by_its_own_chat(): void
    {
        $this->sender('820300', null);

        $this->say('820300', '/help');

        $this->assertHelped('820300', 'a compatibility Sender lost the bot');
    }

    public function test_a_supervisor_row_its_user_left_is_sent_no_card_and_its_press_finds_nobody(): void
    {
        $person = User::factory()->create(['telegram_chat_id' => '820400', 'role' => User::ROLE_CLASSIFICATION_SUPERVISOR]);
        $supervisor = $this->supervisor('820400', $person);
        $submission = IntakeSubmission::create([
            'reference' => 'IDNT2345', 'command' => 'device_stop', 'identifier_type' => 'account_number',
            'identifier_value' => '1300', 'sender_telegram_id' => '500', 'status' => 'pending',
        ]);
        $submission->forceFill(['classification_id' => $this->classification->id, 'approval_status' => IntakeSubmission::APPROVAL_PENDING])->save();

        $this->assertSame([$supervisor->id], app(ApprovalCardRecipients::class)->candidatesFor($submission)->pluck('id')->all(), 'control');
        $this->assertSame($supervisor->id, app(IntakeApprovalService::class)->activeSupervisorByTelegramIdForSubmission('820400', $submission->id)?->id);

        // The person's chat moved without the row (a row from before the rule).
        $person->forceFill(['telegram_chat_id' => '820401'])->save();

        $this->assertSame([], app(ApprovalCardRecipients::class)->candidatesFor($submission)->all(), 'a card would reach the old phone');
        $this->assertNull(app(IntakeApprovalService::class)->activeSupervisorByTelegramIdForSubmission('820400', $submission->id));
    }

    private function sender(string $chat, ?User $user): IntakeSender
    {
        $sender = new IntakeSender;
        $sender->forceFill([
            'telegram_id' => $chat, 'label' => 'مرسل', 'classification_id' => $this->classification->id,
            'user_id' => $user?->id, 'is_active' => true,
        ])->save();

        return $sender->fresh();
    }

    private function supervisor(string $chat, User $user): IntakePartySupervisor
    {
        $supervisor = new IntakePartySupervisor;
        $supervisor->forceFill([
            'classification_id' => $this->classification->id, 'name' => 'مشرف',
            'telegram_id' => $chat, 'user_id' => $user->id, 'is_active' => true,
        ])->save();

        return $supervisor->fresh();
    }

    private function say(string $chat, string $text): void
    {
        $this->mark[$chat] = count($this->telegram->renderHistoryFor($chat));
        app(IntakeBotService::class)->handle(['message' => [
            'message_id' => random_int(100000, 999999),
            'chat' => ['id' => $chat, 'type' => 'private'],
            'from' => ['id' => $chat, 'username' => 'u'],
            'text' => $text,
        ]]);
    }

    private function assertHelped(string $chat, string $message): void
    {
        $this->assertContains(app(IntakeMessageCatalog::class)->help(), $this->sinceLast($chat), $message);
    }

    private function assertNotHelpedSinceLast(string $chat, string $message): void
    {
        $this->assertNotContains(app(IntakeMessageCatalog::class)->help(), $this->sinceLast($chat), $message);
    }

    /** @return list<string> */
    private function sinceLast(string $chat): array
    {
        return array_map(
            fn ($rendered) => $rendered->text,
            array_slice($this->telegram->renderHistoryFor($chat), $this->mark[$chat] ?? 0),
        );
    }
}
