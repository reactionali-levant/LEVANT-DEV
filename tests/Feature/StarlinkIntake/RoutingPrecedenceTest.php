<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\EntityPublicCodeService;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * An active wizard owns the sender's next message.
 *
 * The bare-reference detector used to run BEFORE the wizard step, so a
 * mid-wizard answer that happened to look like a reference — a one-word note,
 * a single-token Latin name, a mistyped identifier — was hijacked into a
 * status inquiry and answered «لا يوجد طلب» while the question stayed open.
 * The order is now: help/cancel → explicit inquiry prefix → command keywords →
 * **the active conversation** → bare-reference lookup → unknown.
 *
 * Two behaviours are pinned deliberately unchanged:
 * - a command keyword typed mid-wizard still restarts that command (the
 *   documented equivalence with the menu buttons), and
 * - after a submit the conversation row is gone, so the immediately-pasted
 *   reference cannot be swallowed by the step tier.
 */
final class RoutingPrecedenceTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private const CHAT = '700100';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('starlink_intake.entity_bound.enabled', true);
        config()->set('starlink_intake.rate_limit.per_minute', 100);
        $this->seedEntityBoundSender();
    }

    public function test_a_reference_shaped_note_reaches_the_note_step(): void
    {
        $tg = $this->fakeIntakeTelegram();
        $bot = $this->app->make(IntakeBotService::class);

        $bot->handle($this->message(self::CHAT, 'عطل'));
        $bot->handle($this->message(self::CHAT, '700'));
        $bot->handle($this->message(self::CHAT, 'الجهاز لا يقلع'));
        $bot->handle($this->tap(self::CHAT, 'rq:priority:normal'));

        // The note question is open. ABCDEF23 is reference-shaped — every
        // character from the minted alphabet, length 8 — and it is the note.
        $bot->handle($this->message(self::CHAT, 'ABCDEF23'));

        $conversation = IntakeConversation::query()->where('telegram_id', self::CHAT)->firstOrFail();
        $this->assertSame('review', $conversation->step, 'the note answer did not advance the wizard');
        $this->assertSame(
            'ABCDEF23',
            (string) (($conversation->collected['attributes'] ?? [])['note'] ?? ''),
            'the reference-shaped note was not captured as the note',
        );
        $tg->assertNotRendered(fn ($chat, $m, ...$rest) => is_string($m) && str_contains($m, 'لا يوجد طلب'));
    }

    public function test_a_reference_shaped_identifier_answer_is_consumed_by_the_step(): void
    {
        $tg = $this->fakeIntakeTelegram();
        $bot = $this->app->make(IntakeBotService::class);

        $bot->handle($this->message(self::CHAT, 'عطل'));
        // Reference-shaped, but the open question is the identifier — the
        // step answers (with a refusal), the inquiry stays out of it.
        $bot->handle($this->message(self::CHAT, 'MUSTAFAA'));

        $conversation = IntakeConversation::query()->where('telegram_id', self::CHAT)->firstOrFail();
        $this->assertSame('ask_identifier', $conversation->step, 'the refused answer should leave the step open');
        $tg->assertNotRendered(fn ($chat, $m, ...$rest) => is_string($m) && str_contains($m, 'لا يوجد طلب'));
    }

    public function test_a_command_keyword_mid_wizard_still_restarts_that_command(): void
    {
        // The documented equivalence with the menu buttons — pinned so the
        // reorder cannot silently change it.
        $this->fakeIntakeTelegram();
        $bot = $this->app->make(IntakeBotService::class);

        $bot->handle($this->message(self::CHAT, 'عطل'));
        $bot->handle($this->message(self::CHAT, '700'));
        $bot->handle($this->message(self::CHAT, 'كلمة المرور'));

        $conversation = IntakeConversation::query()->where('telegram_id', self::CHAT)->firstOrFail();
        $this->assertSame('password_change', $conversation->command);
        $this->assertSame('ask_identifier', $conversation->step);
    }

    public function test_after_submit_the_step_tier_cannot_swallow_the_reference(): void
    {
        $tg = $this->fakeIntakeTelegram();
        $bot = $this->app->make(IntakeBotService::class);

        $bot->handle($this->message(self::CHAT, 'عطل'));
        $bot->handle($this->message(self::CHAT, '700'));
        $bot->handle($this->message(self::CHAT, 'الجهاز لا يقلع'));
        $bot->handle($this->tap(self::CHAT, 'rq:priority:normal'));
        $bot->handle($this->tap(self::CHAT, 'nt:skip'));
        $bot->handle($this->tap(self::CHAT, 'rv:send'));

        $this->assertDatabaseMissing('intake_conversations', ['telegram_id' => self::CHAT]);

        $submission = IntakeSubmission::query()->latest('id')->firstOrFail();
        $submission->update(['reference' => '8PYMEMAV']);

        $bot->handle($this->message(self::CHAT, '8PYMEMAV'));

        $tg->assertRendered(fn ($chat, $m, ...$rest) => $chat === self::CHAT
            && is_string($m) && str_contains($m, 'رقم الطلب: 8PYMEMAV'))->once();
        $tg->assertNotRendered(fn ($chat, $m, ...$rest) => is_string($m) && str_contains($m, 'لم أفهم'));
    }

    // ---- fixture -------------------------------------------------------------

    private function seedEntityBoundSender(): void
    {
        $classification = Classification::create(['name' => 'شركة الشام']);
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => 'فرع الشمال'])->save();
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => 'مدرسة الزهور'])->save();
        app(EntityPublicCodeService::class)->backfill(true);
        app(DistributionPlacePublicCodeService::class)->backfill(true);

        $user = User::factory()->create();
        $user->forceFill([
            'role' => User::ROLE_SENDER,
            'telegram_chat_id' => self::CHAT,
            'telegram_linked_at' => now(),
        ])->save();
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id,
            'scope_key' => 'e:'.$entity->id,
            'entity_id' => $entity->id,
            'granted_at' => now(),
        ])->save();
        (new IntakeSender)->forceFill([
            'user_id' => $user->id,
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
            'telegram_id' => self::CHAT,
            'label' => 'المرسل',
            'is_active' => true,
        ])->save();

        $account = (new StarlinkAccount)->forceFill(['account_number' => '700', 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => DeviceType::Standard,
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
            'is_active' => true,
        ])->save();
    }

    /** @return array<string,mixed> */
    private function message(string $chat, string $text): array
    {
        return [
            'update_id' => random_int(1, 999999),
            'message' => [
                'message_id' => random_int(1, 999999),
                'chat' => ['id' => (int) $chat, 'type' => 'private'],
                'from' => ['id' => (int) $chat, 'is_bot' => false],
                'text' => $text,
            ],
        ];
    }

    /** @return array<string,mixed> */
    private function tap(string $chat, string $data): array
    {
        return [
            'update_id' => random_int(1, 999999),
            'callback_query' => [
                'id' => (string) random_int(1, 999999),
                'from' => ['id' => (int) $chat, 'is_bot' => false],
                'message' => [
                    'message_id' => $this->customerCallbackMessageId($chat),
                    'chat' => ['id' => (int) $chat, 'type' => 'private'],
                ],
                'data' => $this->customerCallback($chat, $data),
            ],
        ];
    }
}
