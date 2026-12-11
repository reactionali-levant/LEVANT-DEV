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
use App\Modules\StarlinkIntake\Services\Telegram\IntakeLookupPrompt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * The standalone device inquiry, and the bare-identifier free-text tier.
 *
 * A sender asks about a device by pasting any identifier they hold — from the
 * «🔎 استعلام عن جهاز» menu button or as a bare message with no conversation
 * open. The reply always leads with the canonical operational number.
 *
 * The read path is scoped by `AccountScopeResolver` — the same single view
 * authority as the web list and the lookup bot — so the inquiry can never
 * show more than the web would, and the channel rule holds: no hierarchy
 * name, no notes, no customer name ever reaches the chat.
 */
final class DeviceInquiryTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private const CHAT = '700100';

    private const SERIAL = '4PBA00099001';

    private const UT = 'ut1a2b3c4d-1a2b3c4d-1a2b3c4d';

    private const KIT = 'KIT-0099001';

    private const ACC = 'ACC-0099001';

    private Classification $classification;

    private Entity $entity;

    private DistributionPlace $place;

    private StarlinkAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('starlink_intake.entity_bound.enabled', true);
        config()->set('starlink_intake.rate_limit.per_minute', 200);
        $this->seed700();
    }

    // ---- T23/T24: the menu flow, canonical-number-first ----------------------

    public function test_menu_inquiry_by_serial_leads_with_the_canonical_number(): void
    {
        $tg = $this->fakeIntakeTelegram();
        $bot = $this->app->make(IntakeBotService::class);

        $bot->handle($this->message(self::CHAT, 'مساعدة'));
        $bot->handle($this->tap(self::CHAT, 'menu:device'));
        $bot->handle($this->message(self::CHAT, self::SERIAL));

        $card = $this->lastMessage();
        $this->assertStringContainsString('📟 بيانات الجهاز', $card);
        $this->assertStringContainsString('رقم الجهاز: 700', $card);
        // «نوع الجهاز» and «حالة الخدمة», the owner's wording for this card;
        // they were «النوع» and «الحالة» before the package joined them.
        $this->assertStringContainsString('نوع الجهاز: ستاندارد', $card);
        $this->assertStringContainsString('حالة الخدمة: فعال', $card);
        $this->assertStringContainsString('Serial: '.self::SERIAL, $card);
        // The number line comes before the serial line — device-first.
        $this->assertLessThan(
            mb_strpos($card, 'Serial:'),
            mb_strpos($card, 'رقم الجهاز: 700'),
        );
    }

    public function test_menu_inquiry_by_ut_shows_the_same_canonical_card(): void
    {
        $this->fakeIntakeTelegram();
        $bot = $this->app->make(IntakeBotService::class);

        $bot->handle($this->tap(self::CHAT, 'menu:device'));
        $bot->handle($this->message(self::CHAT, self::UT));

        $this->assertStringContainsString('رقم الجهاز: 700', $this->lastMessage());
    }

    // ---- the package ----------------------------------------------------------

    public function test_the_card_shows_an_unlimited_package(): void
    {
        $this->account->forceFill(['package' => 'unlimited'])->saveQuietly();

        $card = $this->inquire('700');

        $this->assertStringContainsString('الباقة: غير محدود', $card);
        $this->assertStringContainsString('حالة الخدمة: فعال', $card, 'the status stays beside the package');
    }

    public function test_the_card_shows_a_100gb_package(): void
    {
        $this->account->forceFill(['package' => '100gb'])->saveQuietly();

        $this->assertStringContainsString('الباقة: 100 GB', $this->inquire('700'));
    }

    public function test_an_unknown_package_is_omitted_and_never_guessed_from_money(): void
    {
        // The financial status and value are the two fields a guess would come
        // from. Neither may stand in for the package, and neither may appear.
        $this->account->forceFill([
            'package' => null,
            'financial_status' => 'Unlimited 130',
            'financial_value_amount' => '130.00',
        ])->saveQuietly();

        $card = $this->inquire('700');

        $this->assertStringContainsString('رقم الجهاز: 700', $card, 'control — the card rendered');
        $this->assertStringNotContainsString('الباقة', $card);
        $this->assertStringNotContainsString('Unlimited', $card);
        $this->assertStringNotContainsString('غير محدود', $card);
        $this->assertStringNotContainsString('130', $card);
    }

    public function test_an_unrecognised_package_value_is_not_printed_raw(): void
    {
        $this->account->forceFill(['package' => 'gold-plan'])->saveQuietly();

        $card = $this->inquire('700');

        $this->assertStringNotContainsString('gold-plan', $card);
        $this->assertStringNotContainsString('الباقة', $card);
    }

    // ---- T25: privacy --------------------------------------------------------

    public function test_an_out_of_scope_identifier_reads_exactly_like_an_unknown_one(): void
    {
        $this->seedForeign('4PBA00099002');
        $this->fakeIntakeTelegram();
        $bot = $this->app->make(IntakeBotService::class);

        $bot->handle($this->tap(self::CHAT, 'menu:device'));
        $bot->handle($this->message(self::CHAT, '4PBA00099002'));
        $foreign = $this->lastMessage();

        $bot->handle($this->tap(self::CHAT, 'menu:device'));
        $bot->handle($this->message(self::CHAT, '4PBA99999999'));
        $unknown = $this->lastMessage();

        $this->assertStringContainsString('لم يتم العثور على جهاز', $unknown);
        $this->assertSame($unknown, $foreign, 'a foreign device is distinguishable from an unknown one');
    }

    public function test_the_card_carries_no_hierarchy_names_notes_or_customer_name(): void
    {
        $this->account->forceFill([
            'notes' => 'ملاحظة داخلية سرية',
            'account_name' => 'اسم العميل الحقيقي',
        ])->saveQuietly();

        $this->fakeIntakeTelegram();
        $bot = $this->app->make(IntakeBotService::class);

        $bot->handle($this->tap(self::CHAT, 'menu:device'));
        $bot->handle($this->message(self::CHAT, '700'));

        $card = $this->lastMessage();
        $this->assertStringContainsString('رقم الجهاز: 700', $card, 'control — the card did not render at all');
        foreach (['شركة الشام', 'فرع الشمال', 'مدرسة الزهور', 'ملاحظة داخلية سرية', 'اسم العميل الحقيقي'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $card, "the device card leaked «{$forbidden}»");
        }
    }

    // ---- the open-requests block ----------------------------------------------

    public function test_the_card_lists_open_requests_and_excludes_finished_ones(): void
    {
        IntakeSubmission::create([
            'reference' => 'AAAA2345', 'command' => 'fault',
            'identifier_type' => 'account_number', 'identifier_value' => '700',
            'sender_telegram_id' => self::CHAT, 'status' => 'pending',
            'approval_status' => IntakeSubmission::APPROVAL_NOT_REQUIRED,
        ]);
        IntakeSubmission::create([
            'reference' => 'BBBB2345', 'command' => 'device_temporary_stop',
            'identifier_type' => 'account_number', 'identifier_value' => '700',
            'sender_telegram_id' => self::CHAT, 'status' => 'pending',
            'approval_status' => IntakeSubmission::APPROVAL_PENDING,
        ]);
        IntakeSubmission::create([
            'reference' => 'CCCC2345', 'command' => 'fault',
            'identifier_type' => 'account_number', 'identifier_value' => '700',
            'sender_telegram_id' => self::CHAT, 'status' => 'done',
            'approval_status' => IntakeSubmission::APPROVAL_NOT_REQUIRED,
        ]);

        $this->fakeIntakeTelegram();
        $bot = $this->app->make(IntakeBotService::class);

        $bot->handle($this->tap(self::CHAT, 'menu:device'));
        $bot->handle($this->message(self::CHAT, '700'));

        $card = $this->lastMessage();
        $this->assertStringContainsString('طلبات حالية:', $card);
        $this->assertStringContainsString('AAAA2345', $card);
        $this->assertStringContainsString('BBBB2345', $card);
        $this->assertStringContainsString('بانتظار موافقة المشرف', $card);
        $this->assertStringNotContainsString('CCCC2345', $card, 'a finished request appeared as open');
    }

    // ---- tier 7: bare identifier with no conversation -------------------------

    public function test_a_bare_account_number_with_no_conversation_answers_the_card(): void
    {
        $tg = $this->fakeIntakeTelegram();
        $bot = $this->app->make(IntakeBotService::class);

        $bot->handle($this->message(self::CHAT, '700'));

        $this->assertStringContainsString('رقم الجهاز: 700', $this->lastMessage());
        $tg->assertNotRendered(fn ($chat, $m, ...$rest) => is_string($m) && str_contains($m, 'لم أفهم'));
    }

    public function test_a_bare_serial_with_no_conversation_answers_the_card(): void
    {
        $this->fakeIntakeTelegram();
        $bot = $this->app->make(IntakeBotService::class);

        $bot->handle($this->message(self::CHAT, self::SERIAL));

        $this->assertStringContainsString('رقم الجهاز: 700', $this->lastMessage());
    }

    // ---- tier 8: the combined miss, and the unknown control --------------------

    public function test_an_identifier_shaped_miss_gets_the_combined_not_found(): void
    {
        $this->fakeIntakeTelegram();
        $bot = $this->app->make(IntakeBotService::class);

        // Mini-number shape, unknown; and a reference shape nothing matches.
        foreach (['M999999', '8PYMEMAV'] as $miss) {
            $bot->handle($this->message(self::CHAT, $miss));
            $this->assertStringContainsString(
                'لم يتم العثور على طلب أو جهاز',
                $this->lastMessage(),
                "{$miss} did not get the combined not-found reply",
            );
        }
    }

    public function test_genuine_gibberish_still_gets_the_unknown_menu(): void
    {
        // The control that keeps the combined copy from swallowing everything:
        // a token shaped like nothing keeps the teaching «لم أفهم» reply.
        $this->fakeIntakeTelegram();
        $bot = $this->app->make(IntakeBotService::class);

        $bot->handle($this->message(self::CHAT, 'شكرا'));

        $this->assertStringContainsString('لم أفهم', $this->lastMessage());
    }

    // ---- the slash command: a second door onto the same handler --------------

    public function test_the_slash_command_starts_the_same_inquiry_as_the_menu_button(): void
    {
        $this->fakeIntakeTelegram();
        $bot = $this->app->make(IntakeBotService::class);

        $bot->handle($this->tap(self::CHAT, 'menu:device'));
        $fromButton = $this->lastMessage();
        $bot->handle($this->message(self::CHAT, '/الغاء'));

        $bot->handle($this->message(self::CHAT, '/device'));

        // Same prompt, byte for byte: two entry points, one handler. A copied
        // implementation would drift the moment either copy is edited.
        $this->assertSame($fromButton, $this->lastMessage());
        $this->assertStringContainsString('للاستعلام عن جهاز', $fromButton);
        // Both open the same question, and it is kept beside the conversation
        // row, not in it. It used to be a `device_inquiry` conversation, and a
        // chat has one row — so asking it threw away a request draft. Reading
        // never does now (owner, 2026-10-16; RequestDraftRestartTest).
        $this->assertTrue(app(IntakeLookupPrompt::class)->isOpen(self::CHAT));
        $this->assertNull(IntakeConversation::where('telegram_id', self::CHAT)->first());
    }

    public function test_the_slash_command_answers_the_device_card(): void
    {
        $this->fakeIntakeTelegram();
        $bot = $this->app->make(IntakeBotService::class);

        $bot->handle($this->message(self::CHAT, '/device'));
        $bot->handle($this->message(self::CHAT, self::SERIAL));

        $this->assertStringContainsString('رقم الجهاز: 700', $this->lastMessage());
    }

    public function test_a_miss_inside_the_slash_started_inquiry_reads_as_a_device_miss(): void
    {
        // The discriminator: inside the conversation a miss is answered about a
        // DEVICE, while the free-text tier answers about «طلب أو جهاز». Without
        // it the card test above would pass on the fall-through tier alone and
        // prove nothing about /device.
        $this->fakeIntakeTelegram();
        $bot = $this->app->make(IntakeBotService::class);

        $bot->handle($this->message(self::CHAT, '/device'));
        $bot->handle($this->message(self::CHAT, '4PBA99999999'));

        $miss = $this->lastMessage();
        $this->assertStringContainsString('لم يتم العثور على جهاز', $miss);
        $this->assertStringNotContainsString('طلب أو جهاز', $miss);
    }

    // ---- the optional identifier lines ---------------------------------------

    public function test_the_card_shows_serial_kit_and_ut_when_present(): void
    {
        $this->fakeIntakeTelegram();
        $bot = $this->app->make(IntakeBotService::class);

        $bot->handle($this->message(self::CHAT, '700'));

        $card = $this->lastMessage();
        $this->assertStringContainsString('Serial: '.self::SERIAL, $card);
        $this->assertStringContainsString('KIT: '.self::KIT, $card);
        $this->assertStringContainsString('UT: '.self::UT, $card);
        // Still device-first: the canonical number leads, the identifiers follow.
        $this->assertLessThan(mb_strpos($card, 'KIT:'), mb_strpos($card, 'رقم الجهاز: 700'));
    }

    public function test_blank_and_null_identifier_lines_are_omitted(): void
    {
        // null KIT, blank-but-present UT — neither may print an empty label.
        $this->account->forceFill(['kit_number' => null, 'ut_number' => '   '])->saveQuietly();

        $this->fakeIntakeTelegram();
        $bot = $this->app->make(IntakeBotService::class);

        $bot->handle($this->message(self::CHAT, '700'));

        $card = $this->lastMessage();
        $this->assertStringContainsString('Serial: '.self::SERIAL, $card, 'control — a present identifier still prints');
        $this->assertStringNotContainsString('KIT:', $card);
        $this->assertStringNotContainsString('UT:', $card);
    }

    public function test_acc_is_still_accepted_as_an_input_identifier(): void
    {
        // The other half of the rule above: ACC does not print, and it still
        // resolves. Dropping it from the card must not drop it from lookup.
        $this->fakeIntakeTelegram();
        $bot = $this->app->make(IntakeBotService::class);

        $bot->handle($this->message(self::CHAT, '/device'));
        $bot->handle($this->message(self::CHAT, self::ACC));

        $this->assertStringContainsString('رقم الجهاز: 700', $this->lastMessage());
    }

    public function test_the_card_carries_no_financial_fields_and_no_acc(): void
    {
        $this->account->forceFill([
            'financial_status' => 'متأخر عن السداد',
            'billing_account' => 'BILL-77777',
        ])->saveQuietly();

        $this->fakeIntakeTelegram();
        $bot = $this->app->make(IntakeBotService::class);

        $bot->handle($this->message(self::CHAT, '700'));

        $card = $this->lastMessage();
        $this->assertStringContainsString('رقم الجهاز: 700', $card, 'control — the card did not render at all');
        // ACC stays an accepted INPUT identifier and is not a displayed line:
        // the card projects what the requester needs to name the device, and
        // every extra field is one more byte living in a chat history.
        foreach (['متأخر عن السداد', 'BILL-77777', self::ACC, 'ACC:'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $card, "the device card leaked «{$forbidden}»");
        }
    }

    // ---- fixture ---------------------------------------------------------------

    private function inquire(string $identifier): string
    {
        $this->fakeIntakeTelegram();
        $bot = $this->app->make(IntakeBotService::class);
        $bot->handle($this->tap(self::CHAT, 'menu:device'));
        $bot->handle($this->message(self::CHAT, $identifier));

        return $this->lastMessage();
    }

    private function seed700(): void
    {
        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->entity = new Entity;
        $this->entity->forceFill(['classification_id' => $this->classification->id, 'name' => 'فرع الشمال'])->save();
        $this->place = new DistributionPlace;
        $this->place->forceFill(['entity_id' => $this->entity->id, 'name' => 'مدرسة الزهور'])->save();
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
            'scope_key' => 'e:'.$this->entity->id,
            'entity_id' => $this->entity->id,
            'granted_at' => now(),
        ])->save();
        (new IntakeSender)->forceFill([
            'user_id' => $user->id,
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'telegram_id' => self::CHAT,
            'label' => 'المرسل',
            'is_active' => true,
        ])->save();

        $this->account = (new StarlinkAccount)->forceFill(['account_number' => '700', 'type' => 'legacy']);
        $this->account->forceFill([
            'device_type' => DeviceType::Standard,
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
            'serial_number' => self::SERIAL,
            'ut_number' => self::UT,
            'kit_number' => self::KIT,
            'acc_number' => self::ACC,
            'service_status' => 'فعال',
            'is_active' => true,
        ])->save();
    }

    private function seedForeign(string $serial): void
    {
        $classification = Classification::create(['name' => 'شركة الفرات']);
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => 'فرع غريب'])->save();
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => 'موقع غريب'])->save();

        $account = (new StarlinkAccount)->forceFill(['account_number' => '9000', 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => DeviceType::Standard,
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
            'serial_number' => $serial,
            'is_active' => true,
        ])->save();
    }

    private function lastMessage(): string
    {
        $texts = $this->intakeTelegramFake?->renderedTexts() ?? [];

        return $texts === [] ? '' : (string) end($texts);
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
