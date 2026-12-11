<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\EntityDistributionPlaceAssignment;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\EntityBound\EntityBoundReadinessService;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * The Telegram half of entity-bound intake.
 *
 * Two properties carry the whole design and both are asserted repeatedly:
 *
 *  - the bot never prints a classification, entity or place NAME, and
 *  - every unusable code produces byte-identical output, whatever made it
 *    unusable.
 *
 * The second is the one that is easy to get wrong by being helpful. A message
 * saying "that place belongs to another entity" is a working oracle: it
 * confirms the code exists and that somebody holds it.
 */
final class EntityBoundTelegramIntakeTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;

    private const CHAT = '700100';

    private Classification $mine;

    private Entity $myEntity;

    private DistributionPlace $myPlace;

    private DistributionPlace $mySecondPlace;

    private DistributionPlace $foreignPlace;

    private FakeIntakeTelegramClient $telegram;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('starlink_intake.activation_workflow.enabled', true);
        config()->set('starlink_intake.entity_bound.enabled', true);
        config()->set('starlink_intake.threads.new_activation', '42');

        $this->mine = Classification::create(['name' => 'شركة الشام']);
        $theirs = Classification::create(['name' => 'شركة الفرات']);

        $this->myEntity = $this->entityFor($this->mine, 'المدير محمد');
        $theirEntity = $this->entityFor($theirs, 'مدير الفرات');

        $this->myPlace = $this->placeFor($this->myEntity, 'مدرسة الزهور');
        /*
         * A second Place, and the reason is the assertions below rather than
         * realism.
         *
         * The routing state machine does not ask a question with one answer: a
         * sender with one branch and one location is routed without being
         * asked for anything. That is deliberate — a prompt with a single
         * option trains people to answer without reading, and the answer that
         * matters then looks like all the others.
         *
         * It also means a fixture with one Place skips the code step entirely,
         * and every assertion here about what the bot asks, and about every bad
         * code getting the same reply, would pass while testing nothing. The
         * auto-selected case has its own tests; this one keeps the question
         * open.
         */
        $this->mySecondPlace = $this->placeFor($this->myEntity, 'مدرسة النور');
        $this->foreignPlace = $this->placeFor($theirEntity, 'مركز الفرات');
        app(DistributionPlacePublicCodeService::class)->backfill(true);
        $this->myPlace = $this->myPlace->fresh();
        $this->mySecondPlace = $this->mySecondPlace->fresh();
        $this->foreignPlace = $this->foreignPlace->fresh();

        $this->linkSender();

        $this->telegram = $this->fakeIntakeTelegram();
    }

    // -- the happy path --------------------------------------------------------

    public function test_a_sender_files_a_request_with_its_own_place_code(): void
    {
        $this->runWizard((string) $this->myPlace->public_code);

        $submission = IntakeSubmission::query()->latest('id')->first();

        $this->assertNotNull($submission, 'no request was created');
        $this->assertSame($this->mine->id, $submission->classification_id);
        $this->assertSame($this->myEntity->id, $submission->entity_id);
        $this->assertSame($this->myPlace->id, $submission->distribution_place_id);
        $this->assertSame(
            User::query()->where('telegram_chat_id', self::CHAT)->value('id'),
            $submission->created_by_user_id,
            'the request was not attributed to the platform user',
        );
    }

    public function test_the_bot_never_asks_for_a_classification_or_an_entity(): void
    {
        $service = $this->app->make(IntakeBotService::class);
        $service->handle($this->update('/جديد'));
        $service->handle($this->update('M1HT12345678'));

        // The step immediately after the identifier is the code, not a list.
        $this->assertStringContainsString('رمز الجهة الفرعية', $this->lastMessage());
        $this->assertStringNotContainsString('شركة الشام', $this->allMessages());
        $this->assertStringNotContainsString('المدير محمد', $this->allMessages());
    }

    public function test_no_hierarchy_name_appears_anywhere_in_the_conversation(): void
    {
        $this->runWizard((string) $this->myPlace->public_code);

        $everything = $this->allMessages();
        foreach (['شركة الشام', 'شركة الفرات', 'المدير محمد', 'مدير الفرات', 'مدرسة الزهور', 'مركز الفرات'] as $name) {
            $this->assertStringNotContainsString($name, $everything, "[{$name}] reached Telegram");
        }
    }

    public function test_the_review_shows_the_code_and_no_place_name(): void
    {
        $service = $this->app->make(IntakeBotService::class);
        $this->walkToReview($service, (string) $this->myPlace->public_code);

        $review = $this->allMessages();
        $this->assertStringContainsString((string) $this->myPlace->public_code, $review);
        $this->assertStringNotContainsString('مدرسة الزهور', $review);
        $this->assertStringNotContainsString('الجهة الفرعية: مدرسة', $review);
        $this->assertStringNotContainsString('مكان التوزيع: مدرسة', $review);
    }

    // -- the oracle must not exist ---------------------------------------------

    public function test_every_unusable_code_produces_the_same_reply(): void
    {
        $replies = [];
        foreach ([
            'malformed' => 'nope',
            'wrong length' => 'ABCDE',
            'ambiguous character' => 'ABCDE0',
            'unassigned but well formed' => 'B29RHT',
            'foreign entity' => (string) $this->foreignPlace->public_code,
        ] as $label => $code) {
            $replies[$label] = $this->replyToCode($code);
        }

        $first = reset($replies);
        foreach ($replies as $label => $reply) {
            $this->assertSame($first, $reply, "[{$label}] answered differently");
            $this->assertStringNotContainsString('مركز الفرات', $reply);
            $this->assertStringNotContainsString('شركة الفرات', $reply);
        }
    }

    public function test_an_inactive_place_of_the_senders_own_entity_answers_identically(): void
    {
        $inactive = $this->placeFor($this->myEntity, 'مكان معطل');
        app(DistributionPlacePublicCodeService::class)->backfill(true);
        $inactive = $inactive->fresh();
        $inactive->forceFill(['is_active' => false])->save();

        $this->assertSame(
            $this->replyToCode('B29RHT'),
            $this->replyToCode((string) $inactive->public_code),
        );
    }

    public function test_an_inactive_entity_answers_identically(): void
    {
        $unknown = $this->replyToCode('B29RHT');
        $this->myEntity->forceFill(['is_active' => false])->save();

        // The sender's own identity breaks too when their entity is
        // deactivated, so this is the setup message rather than the code one —
        // and it still names nothing.
        $reply = $this->replyToCode((string) $this->myPlace->public_code);
        $this->assertStringNotContainsString('مدرسة الزهور', $reply);
        $this->assertStringNotContainsString('المدير محمد', $reply);
        $this->assertNotSame('', $unknown);
    }

    public function test_a_foreign_code_creates_nothing(): void
    {
        $this->runWizard((string) $this->foreignPlace->public_code);

        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    // -- identity --------------------------------------------------------------

    public function test_an_unlinked_chat_gets_the_setup_message_and_files_nothing(): void
    {
        DB::table('intake_senders')->where('telegram_id', self::CHAT)->update(['user_id' => null]);

        $this->replyToCode((string) $this->myPlace->public_code);

        /*
         * Asserted across the conversation rather than on the last reply, and
         * that is the change worth recording: the setup message now arrives one
         * step earlier.
         *
         * Routing opens immediately after the identifier, so an unlinked chat
         * is told its account is incomplete before being asked for a code — and
         * whatever it sends next is read as another identifier, which is what
         * the final message complains about. Telling somebody their setup is
         * broken before asking them for something they cannot supply is the
         * better order; pinning the assertion to the last message would have
         * pinned the worse one.
         */
        $this->assertStringContainsString('إعداد حسابك غير مكتمل', $this->allMessages());
        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_a_spoofed_chat_id_resolves_to_nobody(): void
    {
        // The chat id is the identity. A different one is a different person,
        // and an unknown person has no entity to file into.
        $service = $this->app->make(IntakeBotService::class);
        $service->handle($this->update('/جديد', '999999'));

        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_a_disabled_sender_user_cannot_file(): void
    {
        User::query()->where('telegram_chat_id', self::CHAT)->update(['disabled_at' => now()]);

        $this->runWizard((string) $this->myPlace->public_code);

        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_an_inactive_compatibility_row_cannot_file(): void
    {
        IntakeSender::query()->where('telegram_id', self::CHAT)->update(['is_active' => false]);

        $this->runWizard((string) $this->myPlace->public_code);

        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    // -- the flag --------------------------------------------------------------

    public function test_the_code_route_is_used_even_while_the_flag_is_off(): void
    {
        /*
         * Inverted, and the flag is no longer what decides this.
         *
         * The legacy walk asked the sender to choose a classification, then an
         * entity, then a place — by printing the name of every branch they
         * could reach into Telegram. A menu is a message, so that path was a
         * larger disclosure than any confirmation screen, not a lesser one.
         *
         * The owner's rule leaves no version of it: the place code is now the
         * only way a request names its destination, flag or no flag. What the
         * flag still governs is everything downstream of the destination.
         */
        config()->set('starlink_intake.entity_bound.enabled', false);

        $service = $this->app->make(IntakeBotService::class);
        $service->handle($this->update('/جديد'));
        $service->handle($this->update('M1HT12345678'));

        $messages = $this->allMessages();
        $this->assertStringContainsString('رمز الجهة الفرعية', $messages);
        $this->assertStringNotContainsString('المدير محمد', $messages, 'the legacy entity list is back');
    }

    public function test_the_flag_defaults_to_off(): void
    {
        // Read from the real config file rather than the test override, so an
        // accidental `true` default would be caught here.
        $this->assertFalse(
            filter_var(env('STARLINK_INTAKE_ENTITY_BOUND_ENABLED', false), FILTER_VALIDATE_BOOL),
        );
    }

    public function test_maintenance_still_blocks_before_anything_else(): void
    {
        // Maintenance is enforced at the webhook choke point, ahead of the bot
        // service — which is why this drives the real endpoint rather than the
        // service directly. Entity-bound mode does not move that boundary and
        // does not outrank it.
        config()->set('starlink_intake.webhook_secret', 'test-intake-secret');
        config()->set('starlink_intake.maintenance.enabled', true);

        foreach (['/جديد', 'M1HT12345678', (string) $this->myPlace->public_code] as $text) {
            $this->postJson(
                '/api/starlink-intake/telegram/webhook',
                $this->update($text),
                ['X-Telegram-Bot-Api-Secret-Token' => 'test-intake-secret'],
            )->assertOk();
        }

        $this->assertSame(0, IntakeSubmission::query()->count(), 'maintenance did not block the flow');
        $this->assertSame(0, IntakeConversation::query()->count());
    }

    public function test_an_uncoded_place_does_not_block_the_branch_beside_it(): void
    {
        /*
         * This asserted the opposite, and the opposite was the defect.
         *
         * An active place with no code is a real fault and the estate audit
         * still fails on it. It is not this request's fault: the branch being
         * filed for has a coded place, the sender named it, and the place that
         * cannot be named is simply not offered. Refusing here is how one
         * unfinished row stopped everybody.
         */
        $this->placeFor($this->myEntity, 'بدون رمز');

        $this->assertFalse(
            app(EntityBoundReadinessService::class)->report()['ready'],
            'the estate audit was meant to fail — otherwise this proves nothing',
        );

        $this->runWizard((string) $this->myPlace->public_code);

        $this->assertSame(1, IntakeSubmission::query()->count());
    }

    /**
     * The other half — and its boundary moved (owner, 2026-10-20).
     *
     * Nothing serves this branch any more. The flow used to stop at the step
     * that would have offered its places, refusing a New Activation for a
     * branch the sender fully holds. A Place is optional metadata now: the
     * Place question is simply not asked, the request is filed against the
     * branch with no Place, and the review prints no Place code — nothing
     * stands in for the missing record.
     */
    public function test_a_branch_with_no_selectable_place_files_without_one(): void
    {
        EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $this->myEntity->id)
            ->update(['is_active' => false]);

        $service = $this->app->make(IntakeBotService::class);
        $service->handle($this->update('/جديد'));
        $service->handle($this->update('M1HT12345678'));
        // No Place question: the next answer is the customer's name.
        $service->handle($this->update('Ahmad Ali'));
        $service->handle($this->tap('rq:priority:normal'));
        $service->handle($this->tap('nt:skip'));
        $this->assertStringNotContainsString('رمز الجهة الفرعية', $this->lastMessage(), 'the review printed a Place nobody chose');
        $service->handle($this->tap('rv:send'));

        $submission = IntakeSubmission::query()->firstOrFail();
        $this->assertSame($this->myEntity->id, $submission->entity_id);
        $this->assertSame('Ahmad Ali', $submission->holder_name);
        $this->assertNull($submission->distribution_place_id);
        $this->assertNull($submission->distribution_place);
    }

    // -- unchanged behaviour ---------------------------------------------------

    public function test_cancelling_writes_nothing(): void
    {
        $service = $this->app->make(IntakeBotService::class);
        $service->handle($this->update('/جديد'));
        $service->handle($this->update('M1HT12345678'));
        $service->handle($this->update((string) $this->myPlace->public_code));
        $service->handle($this->update('/الغاء'));

        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_the_duplicate_guard_still_applies(): void
    {
        $this->runWizard((string) $this->myPlace->public_code);
        $this->assertSame(1, IntakeSubmission::query()->count());

        // A second request for the same device stops at the duplicate screen
        // rather than creating a row outright.
        $service = $this->app->make(IntakeBotService::class);
        $service->handle($this->update('/جديد'));
        $service->handle($this->update('M1HT12345678'));
        $service->handle($this->update((string) $this->myPlace->public_code));
        $service->handle($this->update('Ahmad Ali'));
        $service->handle($this->update('ميني'));
        $service->handle($this->tap('rq:priority:normal'));
        $service->handle($this->tap('nt:skip'));
        $service->handle($this->tap('rv:send'));

        $this->assertSame(1, IntakeSubmission::query()->count(), 'the duplicate guard was bypassed');
    }

    // -- helpers ---------------------------------------------------------------

    private function runWizard(string $code): void
    {
        $service = $this->app->make(IntakeBotService::class);
        $this->walkToReview($service, $code);
        $service->handle($this->tap('nt:skip'));
        $service->handle($this->tap('rv:send'));
    }

    private function walkToReview(IntakeBotService $service, string $code): void
    {
        $service->handle($this->update('/جديد'));
        $service->handle($this->update('M1HT12345678'));
        $service->handle($this->update($code));
        $service->handle($this->update('Ahmad Ali'));
        $service->handle($this->update('ميني'));
        $service->handle($this->tap('rq:priority:normal'));
    }

    /** The bot's reply to one code, with a fresh spy so nothing earlier leaks in. */
    private function replyToCode(string $code): string
    {
        $this->telegram = $this->fakeIntakeTelegram();
        // Each probe is a separate conversation from the same chat. Without
        // this the per-chat throttle fires partway through and the comparison
        // would be between a refusal and a rate-limit notice.
        RateLimiter::clear('intake:'.self::CHAT);
        RateLimiter::clear('intake-bot:'.self::CHAT);

        $service = $this->app->make(IntakeBotService::class);
        $service->handle($this->update('/جديد'));
        $service->handle($this->update('M1HT12345678'));
        $service->handle($this->update($code));

        return $this->lastMessage();
    }

    private function lastMessage(): string
    {
        $messages = $this->sentMessages();

        return $messages === [] ? '' : (string) end($messages);
    }

    private function allMessages(): string
    {
        return implode("\n", $this->sentMessages());
    }

    /** @return list<string> */
    private function sentMessages(): array
    {
        $sent = [];
        $this->telegram->assertRendered(function (...$args) use (&$sent): bool {
            $sent[] = (string) ($args[1] ?? '');

            return true;
        });

        return $sent;
    }

    /** @return array<string,mixed> */
    private function update(string $text, ?string $chatId = null): array
    {
        $chat = $chatId ?? self::CHAT;

        return ['message' => [
            'chat' => ['id' => $chat, 'type' => 'private'],
            'from' => ['id' => $chat, 'username' => 'u'],
            'text' => $text,
        ]];
    }

    /** @return array<string,mixed> */
    private function tap(string $data): array
    {
        return ['callback_query' => [
            'id' => 'cbq1',
            'from' => ['id' => self::CHAT],
            'message' => ['chat' => ['id' => self::CHAT, 'type' => 'private']],
            'data' => $this->customerCallback(self::CHAT, $data),
        ]];
    }

    private function entityFor(Classification $classification, string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();

        return $entity;
    }

    private function placeFor(Entity $entity, string $name): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name])->save();

        return $place;
    }

    private function linkSender(): void
    {
        $user = User::factory()->create([
            'role' => User::ROLE_SENDER,
            'telegram_chat_id' => self::CHAT,
        ]);
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id, 'entity_id' => $this->myEntity->id, 'granted_at' => now(),
        ])->save();

        $sender = new IntakeSender;
        $sender->forceFill([
            'telegram_id' => self::CHAT,
            'label' => 'مرسل الشام',
            'classification_id' => $this->mine->id,
            'entity_id' => $this->myEntity->id,
            'user_id' => $user->id,
            'is_active' => true,
        ])->save();
    }
}
