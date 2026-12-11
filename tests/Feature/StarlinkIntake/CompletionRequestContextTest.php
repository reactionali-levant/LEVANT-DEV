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
use App\Modules\StarlinkIntake\Services\Commands\PublicRequestTypes;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\Lifecycle\CompletionCardCopy;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\Support\Telegram\RenderedTelegramMessage;
use Tests\TestCase;

/**
 * Every completion surface says WHICH request it is about.
 *
 * An operator working several requests pressed «تم الإيقاف» and got a card
 * that identified the request by «رقم الطلب: FSK…» alone. These tests drive
 * the real bot through staging and إنهاء for every existing-account request
 * type and assert, on each surface, the type, the reference and the device —
 * plus the problem or reason where the request carries one — and the absences
 * that matter: no empty labelled row, nothing new in the customer's message.
 */
final class CompletionRequestContextTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private const OPERATOR = '700';

    private const REQUESTER = '500';

    private FakeIntakeTelegramClient $telegram;

    /** @return array<string,array{0:string,1:array<string,string>,2:?string}> */
    public static function requestTypes(): array
    {
        return [
            'fault' => ['fault', ['problem' => 'الصحن لا يلتقط إشارة منذ الأمس'], 'المشكلة: الصحن لا يلتقط إشارة منذ الأمس'],
            'password change' => ['password_change', [], null],
            'stop' => ['device_stop', ['stop_reason' => 'انتهاء العقد مع الجهة'], 'السبب: انتهاء العقد مع الجهة'],
            'temporary stop' => ['device_temporary_stop', ['stop_reason' => 'سفر المستخدم'], 'السبب: سفر المستخدم'],
            'reactivation' => ['stopped_device_reactivation', [], null],
        ];
    }

    /** @param array<string,string> $payload */
    #[DataProvider('requestTypes')]
    public function test_every_surface_names_the_request_type_reference_and_device(string $command, array $payload, ?string $detail): void
    {
        [$operator, $submission] = $this->fixture($command, $payload);
        $label = PublicRequestTypes::label($command);

        $originId = $this->pressFrom($operator, "st:done:{$submission->id}", 4242);

        $cardId = (int) IntakeCompletionDraft::query()->value('card_message_id');
        $staged = $this->lastRenderOf($operator, $originId)->text;
        $card = $this->lastRenderOf($operator, $cardId)->text;

        foreach (['the staged original' => $staged, 'the completion card' => $card] as $surface => $text) {
            $this->assertStringContainsString("نوع الطلب: {$label}", $text, "{$surface} does not say what the request is");
            $this->assertStringContainsString("رقم الطلب: {$submission->reference}", $text, $surface);
            $this->assertStringContainsString('رقم الجهاز: 109', $text, "{$surface} does not name the device");
            if ($detail !== null) {
                $this->assertStringContainsString($detail, $text, "{$surface} lost the request's own detail");
            }
        }

        $this->press($operator, "cf:done:{$submission->id}");

        $finished = $this->lastRenderOf($operator, $originId)->text;
        // The draft is gone after إنهاء; the card it drew is still addressed by
        // the id captured while it existed.
        $final = $this->lastRenderOf($operator, $cardId)->text;
        foreach (['the finished original' => $finished, 'the final card' => $final] as $surface => $text) {
            $this->assertStringContainsString("نوع الطلب: {$label}", $text, $surface);
            $this->assertStringContainsString("رقم الطلب: {$submission->reference}", $text, $surface);
            $this->assertStringContainsString('رقم الجهاز: 109', $text, $surface);
        }
    }

    public function test_the_summary_is_one_helper_used_by_all_four_surfaces(): void
    {
        // The same request must not be described differently on the card and
        // on the retired original: every surface prints the same lines.
        [, $submission] = $this->fixture('device_stop', ['stop_reason' => 'انتهاء العقد']);
        $copy = app(CompletionCardCopy::class);
        $summary = implode("\n", app(IntakeMessageCatalog::class)->requestSummaryLines($submission));

        $draft = new IntakeCompletionDraft;
        $draft->forceFill(['target_status' => IntakeSubmission::STATUS_DONE]);

        foreach ([
            $copy->card($submission, $draft, null),
            $copy->originalStaged($submission, IntakeSubmission::STATUS_DONE),
            $copy->originalFinished($submission, IntakeSubmission::STATUS_DONE),
            $copy->finalCard($submission, IntakeSubmission::STATUS_DONE, null),
        ] as $text) {
            $this->assertStringContainsString($summary, $text);
        }
    }

    public function test_a_new_activation_is_named_by_its_serial_not_a_device_number(): void
    {
        [, $submission] = $this->fixture('new_activation', []);
        $submission->forceFill(['identifier_type' => 'serial', 'identifier_value' => '4PBA00012345'])->save();

        $text = app(CompletionCardCopy::class)->finalCard($submission->fresh(), IntakeSubmission::STATUS_DONE, null);

        $this->assertStringContainsString('نوع الطلب: '.PublicRequestTypes::label('new_activation'), $text);
        $this->assertStringContainsString('Serial: 4PBA00012345', $text);
        $this->assertStringNotContainsString('رقم الجهاز', $text, 'a serial was labelled as a device number');
    }

    public function test_no_empty_labelled_row_is_printed(): void
    {
        [, $submission] = $this->fixture('password_change', []);
        $submission->forceFill(['identifier_value' => ''])->save();

        $text = app(CompletionCardCopy::class)->originalStaged($submission->fresh(), IntakeSubmission::STATUS_DONE);

        $this->assertStringNotContainsString('رقم الجهاز:', $text);
        $this->assertStringNotContainsString('المعرّف:', $text);
        $this->assertStringNotContainsString('المشكلة:', $text);
        $this->assertStringNotContainsString('السبب:', $text);
        $this->assertStringContainsString('نوع الطلب:', $text, 'control — the summary rendered');
    }

    public function test_a_long_problem_is_cut_short_so_the_buttons_stay_on_screen(): void
    {
        [$operator, $submission] = $this->fixture('fault', ['problem' => str_repeat('انقطاع متكرر ', 40)]);

        $this->pressFrom($operator, "st:done:{$submission->id}", 4242);
        $card = $this->lastRenderOf($operator, (int) IntakeCompletionDraft::query()->value('card_message_id'))->text;

        $problemLine = collect(explode("\n", $card))->first(fn (string $line): bool => str_starts_with($line, 'المشكلة: '));
        $this->assertNotNull($problemLine);
        $this->assertLessThanOrEqual(mb_strlen('المشكلة: ') + 81, mb_strlen($problemLine));
        $this->assertStringEndsWith('…', $problemLine);
    }

    public function test_the_original_card_is_retired_only_once_the_outcome_is_staged(): void
    {
        [$operator, $submission] = $this->fixture('device_stop', ['stop_reason' => 'x']);
        $originId = $this->pressFrom($operator, "st:done:{$submission->id}", 4242);

        $this->assertNotNull(IntakeCompletionDraft::query()->first(), 'the buttons came off before a durable draft existed');
        $this->assertSame([], $this->lastRenderOf($operator, $originId)->callbackData());
    }

    public function test_the_customer_message_gained_nothing_operator_only(): void
    {
        [$operator, $submission] = $this->fixture('device_stop', ['stop_reason' => 'سبب داخلي للإيقاف']);
        $this->pressFrom($operator, "st:done:{$submission->id}", 4242);
        $this->press($operator, "cf:done:{$submission->id}");

        $toCustomer = implode("\n", array_map(
            fn (RenderedTelegramMessage $m): string => $m->text,
            array_values($this->telegram->renderHistoryFor(self::REQUESTER)),
        ));

        $this->assertNotSame('', $toCustomer, 'control — the requester was told');
        $this->assertStringNotContainsString('سبب داخلي للإيقاف', $toCustomer);
        $this->assertStringNotContainsString('السبب:', $toCustomer);
        $this->assertStringNotContainsString('تم إنهاء الطلب وإشعار العميل', $toCustomer);
    }

    // ---- helpers --------------------------------------------------------------

    /**
     * @param  array<string,string>  $payload
     * @return array{0:IntakeOperator,1:IntakeSubmission}
     */
    private function fixture(string $command, array $payload): array
    {
        $user = User::factory()->create([
            'is_admin' => true,
            'telegram_chat_id' => self::OPERATOR,
            'telegram_linked_at' => now(),
        ]);
        $operator = IntakeOperator::create(['user_id' => $user->id, 'telegram_id' => self::OPERATOR]);

        $account = StarlinkAccount::createWithNumber(['account_number' => '109']);
        $account->forceFill([
            'device_type' => DeviceType::Standard->value,
            'service_status' => ServiceStatus::NotYetActivated->value,
        ])->saveQuietly();

        $submission = IntakeSubmission::create([
            'reference' => 'REQ'.random_int(10000, 99999),
            'command' => $command,
            'identifier_type' => 'account_number',
            'identifier_value' => '109',
            'sender_telegram_id' => self::REQUESTER,
            'owner_operator_id' => $operator->id,
            'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => IntakeSubmission::APPROVAL_NOT_REQUIRED,
            'payload' => $payload,
        ]);

        $this->telegram = $this->fakeIntakeTelegram();

        return [$operator, $submission->fresh()];
    }

    private function pressFrom(IntakeOperator $operator, string $data, int $messageId): int
    {
        app(IntakeBotService::class)->handle(['callback_query' => [
            'id' => 'cbq'.random_int(1000, 99999),
            'from' => ['id' => $operator->telegram_id],
            'message' => ['message_id' => $messageId, 'chat' => ['id' => $operator->telegram_id]],
            'data' => $data,
        ]]);

        return $messageId;
    }

    private function press(IntakeOperator $operator, string $data): void
    {
        $this->pressFrom($operator, $data, random_int(100, 999));
    }

    private function lastRenderOf(IntakeOperator $operator, int $messageId): RenderedTelegramMessage
    {
        $matches = array_values(array_filter(
            $this->telegram->renderHistoryFor($operator->telegram_id),
            fn (RenderedTelegramMessage $m): bool => $m->messageId === $messageId,
        ));
        $this->assertNotEmpty($matches, "message {$messageId} was never rendered");

        return $matches[array_key_last($matches)];
    }
}
