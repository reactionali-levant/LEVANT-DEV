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
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\ReferenceGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * A minted reference must be recognisable the moment it is pasted back.
 *
 * ## The production bug this pins
 *
 * `ReferenceGenerator` mints 8 characters from an alphabet of 23 letters + 8
 * digits, uniformly — the first character may be a digit. The old detector
 * (`^[A-Z]{3,}[A-Z0-9]{5,}$`) demanded three leading letters, so ≈59% of all
 * references (`8PYMEMAV`, `T58BZMRR`) were never recognised when pasted bare
 * and the sender was answered «لم أفهم طلبك» — one second after being handed
 * that exact reference. Deterministic per reference, decided at mint time;
 * every old fixture happened to start with four letters, which is why the
 * suite never saw it.
 *
 * ## One source of truth
 *
 * `matchesShape()` derives from `ReferenceGenerator::ALPHABET` and `LENGTH`
 * (length + character membership). There is deliberately no second regex to
 * keep in step: changing the alphabet or length changes recognition with it.
 */
final class ReferenceRecognitionTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private const CHAT = '700100';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('starlink_intake.entity_bound.enabled', true);
        config()->set('starlink_intake.rate_limit.per_minute', 100);
    }

    // ---- the shape, derived from the canonical constants --------------------

    public function test_matches_shape_accepts_exactly_the_minted_shape(): void
    {
        // Digit-leading — the ≈59% the old detector refused.
        $this->assertTrue(ReferenceGenerator::matchesShape('8PYMEMAV'));
        $this->assertTrue(ReferenceGenerator::matchesShape('T58BZMRR'));
        // Letter-leading control.
        $this->assertTrue(ReferenceGenerator::matchesShape('ABCDEFGH'));
        // A paste is trimmed and case-normalised like the inquiry itself.
        $this->assertTrue(ReferenceGenerator::matchesShape(' 8pymemav '));

        // Wrong length.
        $this->assertFalse(ReferenceGenerator::matchesShape('ABC'));
        $this->assertFalse(ReferenceGenerator::matchesShape('ABCDEFG'));
        $this->assertFalse(ReferenceGenerator::matchesShape('ABCDEFGHJ'));
        // Glyphs the alphabet deliberately excludes (0/O, 1/I/L).
        $this->assertFalse(ReferenceGenerator::matchesShape('ABCD0123'));
        $this->assertFalse(ReferenceGenerator::matchesShape('COPY2345'));
        $this->assertFalse(ReferenceGenerator::matchesShape('LEAK2345'));
        $this->assertFalse(ReferenceGenerator::matchesShape('ABIC2345'));
        // Not a single token.
        $this->assertFalse(ReferenceGenerator::matchesShape('ABCD 234'));
        $this->assertFalse(ReferenceGenerator::matchesShape(''));
    }

    public function test_every_minted_reference_passes_its_own_shape(): void
    {
        $generator = new ReferenceGenerator;
        for ($i = 0; $i < 25; $i++) {
            $reference = $generator->generate();
            $this->assertTrue(
                ReferenceGenerator::matchesShape($reference),
                "minted reference {$reference} is not recognised by matchesShape()",
            );
        }
    }

    // ---- bare lookup works for every status, digit-leading ------------------

    public function test_a_digit_leading_reference_resolves_whatever_the_status(): void
    {
        IntakeSender::create(['telegram_id' => self::CHAT, 'label' => 'م', 'is_active' => true]);
        $rows = [
            '8PYMEMAV' => ['status' => 'pending', 'approval_status' => IntakeSubmission::APPROVAL_NOT_REQUIRED],
            '9QRST234' => ['status' => 'done', 'approval_status' => IntakeSubmission::APPROVAL_NOT_REQUIRED],
            '7WXYZ567' => ['status' => 'pending', 'approval_status' => IntakeSubmission::APPROVAL_PENDING],
        ];
        foreach ($rows as $reference => $state) {
            IntakeSubmission::create([
                'reference' => $reference, 'command' => 'fault',
                'identifier_type' => 'account_number', 'identifier_value' => '700',
                'sender_telegram_id' => self::CHAT,
            ] + $state);
        }

        $tg = $this->fakeIntakeTelegram();
        $bot = $this->app->make(IntakeBotService::class);

        foreach (array_keys($rows) as $reference) {
            $bot->handle($this->message(self::CHAT, $reference));
            $tg->assertRendered(fn ($chat, $m, ...$rest) => $chat === self::CHAT
                && is_string($m) && str_contains($m, "رقم الطلب: {$reference}"))->once();
        }
        $tg->assertNotRendered(fn ($chat, $m, ...$rest) => is_string($m) && str_contains($m, 'لم أفهم'));
    }

    // ---- the critical acceptance test: one second after filing --------------

    public function test_the_reference_works_immediately_after_filing_digit_leading(): void
    {
        $this->assertImmediateLookupWorksFor('8PYMEMAV');
    }

    public function test_the_reference_works_immediately_after_filing_letter_leading(): void
    {
        $this->assertImmediateLookupWorksFor('ABCDEFGH');
    }

    /**
     * Files a real fault through the real routing boundary — raw Telegram
     * update arrays into IntakeBotService::handle() — then sends the request's
     * own reference as the very next message, with no wait of any kind.
     *
     * The reference is pinned AFTER the real flow commits the row, because the
     * generator is uniform-random and final: pinning the committed row is the
     * deterministic seam. Every pinned character is from the minted alphabet.
     */
    private function assertImmediateLookupWorksFor(string $reference): void
    {
        $this->seedEntityBoundSender();
        $tg = $this->fakeIntakeTelegram();
        $bot = $this->app->make(IntakeBotService::class);

        $bot->handle($this->message(self::CHAT, 'عطل'));
        $bot->handle($this->message(self::CHAT, '700'));
        $bot->handle($this->message(self::CHAT, 'الجهاز لا يقلع'));
        $bot->handle($this->tap(self::CHAT, 'rq:priority:normal'));
        $bot->handle($this->tap(self::CHAT, 'nt:skip'));
        $bot->handle($this->tap(self::CHAT, 'rv:send'));

        $submission = IntakeSubmission::query()->latest('id')->firstOrFail();
        $this->assertSame('pending', $submission->status, 'the filed request must still be active for this test');
        $submission->update(['reference' => $reference]);

        // The very next message. No sleep, no artificial delay.
        $bot->handle($this->message(self::CHAT, $reference));

        $tg->assertRendered(fn ($chat, $m, ...$rest) => $chat === self::CHAT
            && is_string($m) && str_contains($m, "رقم الطلب: {$reference}"))->once();
        $tg->assertNotRendered(fn ($chat, $m, ...$rest) => is_string($m) && str_contains($m, 'لم أفهم'));
    }

    // ---- scoping and fall-through -------------------------------------------

    public function test_another_senders_digit_leading_reference_is_not_found(): void
    {
        IntakeSender::create(['telegram_id' => self::CHAT, 'label' => 'م', 'is_active' => true]);
        IntakeSubmission::create([
            'reference' => '7MNPQ234', 'command' => 'fault',
            'identifier_type' => 'account_number', 'identifier_value' => '701',
            'sender_telegram_id' => '999999', 'status' => 'pending',
        ]);
        IntakeSubmission::create([
            'reference' => '7MNPQ235', 'command' => 'fault',
            'identifier_type' => 'account_number', 'identifier_value' => '700',
            'sender_telegram_id' => self::CHAT, 'status' => 'pending',
        ]);

        $tg = $this->fakeIntakeTelegram();
        $bot = $this->app->make(IntakeBotService::class);

        // Bare: the miss falls through the identifier tier and lands on the
        // combined not-found — nothing about the foreign request leaks.
        $bot->handle($this->message(self::CHAT, '7MNPQ234'));
        $tg->assertRendered(fn ($chat, $m, ...$rest) => $chat === self::CHAT
            && is_string($m) && str_contains($m, 'لم يتم العثور على طلب أو جهاز'))->once();

        // Prefixed: explicit intent keeps the terminal reference-only answer.
        $bot->handle($this->message(self::CHAT, '/استعلام 7MNPQ234'));
        $tg->assertRendered(fn ($chat, $m, ...$rest) => $chat === self::CHAT
            && is_string($m) && str_contains($m, 'لا يوجد طلب'))->once();

        // The control: their own reference resolves.
        $bot->handle($this->message(self::CHAT, '7MNPQ235'));
        $tg->assertRendered(fn ($chat, $m, ...$rest) => $chat === self::CHAT
            && is_string($m) && str_contains($m, 'رقم الطلب: 7MNPQ235'))->once();
    }

    public function test_non_reference_shapes_fall_through_without_crashing(): void
    {
        IntakeSender::create(['telegram_id' => self::CHAT, 'label' => 'م', 'is_active' => true]);
        $tg = $this->fakeIntakeTelegram();
        $bot = $this->app->make(IntakeBotService::class);

        foreach (['ABC', 'ABCDEFG', 'AB0CDEFG', 'REFERENC9E'] as $garbage) {
            $bot->handle($this->message(self::CHAT, $garbage));
        }

        $tg->assertRendered(fn ($chat, $m, ...$rest) => $chat === self::CHAT
            && is_string($m) && str_contains($m, 'لم أفهم'))->times(4);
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
