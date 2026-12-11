<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\AccountScopeResolver;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\EntityPublicCodeService;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\SenderDeviceListService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * `/devices` — every device a requester is allowed to see, paginated.
 *
 * ## The scope is the canonical one
 *
 * `AccountScopeResolver` decides, exactly as it does for the web list, the
 * export and the lookup bot. The obvious implementation — `where entity_id =
 * <the sender's entity>` — is wrong twice: a sender may hold grants on SEVERAL
 * entities, and a grant may be at classification level, where there is no
 * single entity to compare against. Asking the resolver gives the union for
 * free and keeps the activation-ready pool hidden, because that exclusion lives
 * inside it.
 *
 * No entity id ever arrives from Telegram. The chat identifies a PERSON; the
 * person's grants identify the rows.
 *
 * ## Every page is a fresh authorisation
 *
 * The callback carries a page NUMBER. Page two re-resolves the chat, re-resolves
 * the user and re-runs the scope query, so a grant revoked between two taps
 * takes effect on the second one. Remembering page one's account ids would have
 * been cheaper and would have turned a revoked scope into a list that kept
 * working.
 */
final class SenderDeviceListTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private const CHAT = '780100';

    private Classification $classification;

    private Classification $otherClassification;

    private Entity $north;

    private Entity $south;

    private Entity $foreign;

    private User $sender;

    private FakeIntakeTelegramClient $telegram;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('starlink_intake.entity_bound.enabled', true);
        config()->set('starlink_intake.rate_limit.per_minute', 500);

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->otherClassification = Classification::create(['name' => 'شركة الفرات']);

        $this->north = $this->entity('فرع الشمال', $this->classification);
        $this->south = $this->entity('فرع الجنوب', $this->classification);
        $this->foreign = $this->entity('فرع الفرات', $this->otherClassification);

        $this->place($this->north, 'مدرسة الزهور');
        $this->place($this->south, 'مدرسة النور');
        $this->place($this->foreign, 'مدرسة بعيدة');

        app(DistributionPlacePublicCodeService::class)->backfill(true);
        app(EntityPublicCodeService::class)->backfill(true);

        $this->north = $this->north->fresh();
        $this->south = $this->south->fresh();
        $this->foreign = $this->foreign->fresh();

        $this->linkSender();
        $this->telegram = $this->fakeIntakeTelegram();
    }

    // ---- scope ----------------------------------------------------------------

    public function test_a_sender_with_one_entity_sees_its_devices_and_no_others(): void
    {
        $this->grant($this->north);
        $this->account('1300', $this->north);
        $this->account('1301', $this->north);
        $this->account('9001', $this->south);
        $this->account('9002', $this->foreign);

        $text = $this->listDevices();

        $this->assertStringContainsString('1300', $text);
        $this->assertStringContainsString('1301', $text);
        $this->assertStringNotContainsString('9001', $text, 'a sibling branch leaked');
        $this->assertStringNotContainsString('9002', $text, 'another classification leaked');
    }

    public function test_a_sender_with_two_entities_sees_the_union(): void
    {
        /*
         * The assignment model allows several entities and the owner asked for
         * the union. A single-entity filter would show one of them and look
         * entirely correct doing it.
         */
        $this->grant($this->north);
        $this->grant($this->south);
        $this->account('1300', $this->north);
        $this->account('9001', $this->south);
        $this->account('9002', $this->foreign);

        $text = $this->listDevices();

        $this->assertStringContainsString('1300', $text);
        $this->assertStringContainsString('9001', $text);
        $this->assertStringNotContainsString('9002', $text);
    }

    public function test_the_activation_ready_pool_is_excluded(): void
    {
        /*
         * The exclusion lives inside `AccountScopeResolver` and is the reason
         * this command must not build its own query: ready stock is drawn from
         * a global pool by device type and belongs to nobody until it is
         * activated. A scoped viewer seeing it would see inventory that is not
         * theirs.
         */
        $this->grant($this->north);
        $this->account('1300', $this->north);
        $this->account('7777', $this->north, available: true);

        $text = $this->listDevices();

        $this->assertStringContainsString('1300', $text);
        $this->assertStringNotContainsString('7777', $text, 'activation-ready inventory reached a sender');
    }

    public function test_a_sender_with_no_grant_sees_nothing(): void
    {
        /*
         * No grant and no view-all means zero rows — the platform rule, not a
         * special case for this command.
         *
         * The refusal arrives one step earlier than the empty list: with no
         * grant there is no resolvable platform identity at all, so the bot
         * answers that the account setup is incomplete. That is accurate and it
         * is the same answer every other command gives, and what matters here
         * is the half this test is named for — no device reaches the chat.
         */
        $this->account('1300', $this->north);

        $text = $this->listDevices();

        $this->assertStringNotContainsString('1300', $text);
        $this->assertStringContainsString('إعداد حسابك غير مكتمل', $text);
    }

    public function test_a_granted_sender_with_no_devices_gets_the_empty_list(): void
    {
        // The other empty case, and a different sentence: the person is set up
        // and their branch simply has no accounts yet.
        $this->grant($this->north);
        $this->account('9001', $this->south);

        $text = $this->listDevices();

        $this->assertStringContainsString('لا توجد أجهزة', $text);
        $this->assertStringNotContainsString('9001', $text);
    }

    public function test_a_disabled_sender_is_refused(): void
    {
        $this->grant($this->north);
        $this->account('1300', $this->north);

        $this->sender->forceFill(['disabled_at' => now()])->save();

        $text = $this->listDevices();

        $this->assertStringNotContainsString('1300', $text, 'a disabled account listed devices');
    }

    public function test_an_inactive_sender_row_is_refused(): void
    {
        // The chat binding, not the platform account. Both have to be live.
        $this->grant($this->north);
        $this->account('1300', $this->north);

        IntakeSender::query()->where('telegram_id', self::CHAT)->update(['is_active' => false]);

        $this->assertStringNotContainsString('1300', $this->listDevices());
    }

    public function test_a_retired_entity_leaks_no_devices(): void
    {
        /*
         * A branch an administrator retired. Whatever the resolver decides
         * about it, the answer must be the same one the web list gives — which
         * is the point of not having a second filter here.
         */
        $this->grant($this->north);
        $this->account('1300', $this->north);
        $this->north->forceFill(['is_active' => false])->save();
        app(AccountScopeResolver::class)->forget($this->sender);

        $text = $this->listDevices();
        $expected = app(SenderDeviceListService::class)->page($this->sender->fresh())->total;

        $this->assertSame(
            $expected > 0,
            str_contains($text, '1300'),
            'the bot and the canonical scope disagree about a retired branch',
        );
    }

    // ---- pagination -----------------------------------------------------------

    public function test_the_pages_cover_every_device_exactly_once(): void
    {
        /*
         * The invariant that matters and the one a hand-rolled offset gets
         * wrong: a row repeated on two pages, or one that falls between them.
         * Thirty-two devices over three pages, counted.
         */
        $this->grant($this->north);
        $numbers = [];
        foreach (range(1, 32) as $i) {
            $numbers[] = $number = (string) (1300 + $i);
            $this->account($number, $this->north);
        }

        $seen = [];
        foreach ([0, 1, 2] as $page) {
            $text = $this->listDevices($page);
            foreach ($numbers as $number) {
                if (preg_match('/\b'.preg_quote($number, '/').'\b/', $text) === 1) {
                    $seen[] = $number;
                }
            }
        }

        sort($seen);
        $expected = $numbers;
        sort($expected);

        $this->assertSame($expected, $seen, 'a device was repeated or missed across pages');
        $this->assertSame(count($numbers), count(array_unique($seen)));
    }

    public function test_the_first_page_offers_next_only(): void
    {
        $this->grant($this->north);
        foreach (range(1, 32) as $i) {
            $this->account((string) (1300 + $i), $this->north);
        }

        $callbacks = $this->lastCallbacks($this->listDevicesMessage(0));

        $this->assertSame(['dv:list:1'], $callbacks);
    }

    public function test_a_middle_page_offers_both(): void
    {
        $this->grant($this->north);
        foreach (range(1, 32) as $i) {
            $this->account((string) (1300 + $i), $this->north);
        }

        $callbacks = $this->lastCallbacks($this->listDevicesMessage(1));

        $this->assertSame(['dv:list:0', 'dv:list:2'], $callbacks);
    }

    public function test_the_last_page_offers_previous_only(): void
    {
        $this->grant($this->north);
        foreach (range(1, 32) as $i) {
            $this->account((string) (1300 + $i), $this->north);
        }

        $callbacks = $this->lastCallbacks($this->listDevicesMessage(2));

        $this->assertSame(['dv:list:1'], $callbacks);
    }

    public function test_a_single_page_offers_no_pager(): void
    {
        $this->grant($this->north);
        $this->account('1300', $this->north);

        $this->assertSame([], $this->lastCallbacks($this->listDevicesMessage(0)));
    }

    public function test_an_out_of_range_page_clamps_instead_of_failing(): void
    {
        // A stale button from a list that has since shrunk is an ordinary thing
        // to tap. The honest answer is the last page that exists.
        $this->grant($this->north);
        $this->account('1300', $this->north);

        $this->assertStringContainsString('1300', $this->listDevices(99));
    }

    // ---- the callback re-authorises -------------------------------------------

    public function test_a_revoked_scope_takes_effect_on_the_next_page(): void
    {
        /*
         * The security property this design exists for. Page one is rendered,
         * the grant is revoked, page two is tapped — and the list must be empty
         * rather than continuing from ids page one already resolved.
         */
        $this->grant($this->north);
        foreach (range(1, 20) as $i) {
            $this->account((string) (1300 + $i), $this->north);
        }

        $this->assertStringContainsString('1301', $this->listDevices(0));

        UserScopeGrant::query()->where('user_id', $this->sender->id)->delete();
        app(AccountScopeResolver::class)->forget($this->sender);

        $second = $this->listDevices(1);

        /*
         * The property that matters: not one device number survives into page
         * two. Whether the refusal reads as an empty list or as an incomplete
         * setup depends on whether the identity itself still resolves — losing
         * the last grant removes both — and either sentence is honest. A page
         * that kept listing would not be.
         */
        foreach (range(1, 20) as $i) {
            $this->assertStringNotContainsString((string) (1300 + $i), $second, 'a revoked scope kept paging');
        }
        $this->assertNotSame('', trim($second), 'the requester was told nothing at all');
    }

    public function test_narrowing_the_scope_takes_effect_on_the_next_page(): void
    {
        /*
         * The test that actually proves the pager re-resolves, and the reason
         * it exists beside the one above.
         *
         * Revoking the LAST grant also destroys the platform identity, so the
         * bot refuses one step earlier and the sibling test passes whether or
         * not the scope was re-read. A mutation that remembered page one's
         * account ids and paged through them survived it — which is precisely
         * the defect the design is meant to prevent.
         *
         * So this narrows instead of revoking: two branches become one, the
         * requester stays perfectly valid, and the devices of the branch they
         * lost have to disappear from the very next page.
         */
        $this->grant($this->north);
        $this->grant($this->south);

        foreach (range(1, 12) as $i) {
            $this->account((string) (1300 + $i), $this->north);
        }
        foreach (range(1, 12) as $i) {
            $this->account((string) (9000 + $i), $this->south);
        }

        // Page one, both branches in scope.
        $first = $this->listDevices(0);
        $this->assertStringContainsString('1301', $first);

        UserScopeGrant::query()
            ->where('user_id', $this->sender->id)
            ->where('entity_id', $this->south->id)
            ->delete();
        app(AccountScopeResolver::class)->forget($this->sender);

        $second = $this->listDevices(1);

        // The requester is still valid — this is not the refusal path.
        $this->assertStringNotContainsString('إعداد حسابك غير مكتمل', $second);

        foreach (range(1, 12) as $i) {
            $this->assertStringNotContainsString(
                (string) (9000 + $i),
                $second,
                'a revoked branch kept appearing after the scope narrowed',
            );
        }
    }

    public function test_the_total_reflects_the_narrowed_scope_immediately(): void
    {
        // The heading counts the CURRENT scope, not the one page one was built
        // from — a count that lagged would tell a requester they have devices
        // they can no longer see.
        $this->grant($this->north);
        $this->grant($this->south);
        foreach (range(1, 12) as $i) {
            $this->account((string) (1300 + $i), $this->north);
            $this->account((string) (9000 + $i), $this->south);
        }

        $this->listDevices(0);

        UserScopeGrant::query()
            ->where('user_id', $this->sender->id)
            ->where('entity_id', $this->south->id)
            ->delete();
        app(AccountScopeResolver::class)->forget($this->sender);

        $this->assertStringContainsString('من 12', $this->listDevices(0), 'the total did not narrow with the scope');
    }

    public function test_a_page_callback_from_a_disabled_user_is_refused(): void
    {
        $this->grant($this->north);
        foreach (range(1, 20) as $i) {
            $this->account((string) (1300 + $i), $this->north);
        }
        $this->listDevices(0);

        $this->sender->forceFill(['disabled_at' => now()])->save();

        $this->assertStringNotContainsString('1301', $this->listDevices(1));
    }

    public function test_the_callback_carries_only_a_page_number(): void
    {
        /*
         * Nothing that could be used as authority, and nothing that names a
         * branch. A callback carrying account ids would let the BUTTON decide
         * what its holder may see.
         */
        $this->grant($this->north);
        foreach (range(1, 32) as $i) {
            $this->account((string) (1300 + $i), $this->north);
        }

        foreach ($this->lastCallbacks($this->listDevicesMessage(1)) as $callback) {
            $this->assertMatchesRegularExpression('/^dv:list:\d+$/', $callback);
            $this->assertStringNotContainsString('فرع', $callback);
        }
    }

    // ---- both entry points, and the one that already existed ------------------

    public function test_the_slash_command_and_the_button_produce_the_same_list(): void
    {
        $this->grant($this->north);
        $this->account('1300', $this->north);

        $typed = $this->listDevices();
        $this->resetConversation();
        $tapped = $this->tapMenu();

        $this->assertSame($typed, $tapped, 'the button and the command disagree');
    }

    public function test_the_arabic_word_reaches_the_same_list(): void
    {
        $this->grant($this->north);
        $this->account('1300', $this->north);

        $this->assertStringContainsString('1300', $this->send('أجهزتي'));
    }

    public function test_the_single_device_lookup_still_works(): void
    {
        // `/device` answers a different question and is untouched: one device
        // by identifier, not the whole scope.
        $this->grant($this->north);
        $this->account('1300', $this->north);

        $bot = app(IntakeBotService::class);
        $bot->handle($this->message('/device'));
        $bot->handle($this->message('1300'));

        $text = $this->allText();

        $this->assertStringContainsString('بيانات الجهاز', $text);
        $this->assertStringContainsString('1300', $text);
    }

    // ---- the rows -------------------------------------------------------------

    public function test_a_row_carries_the_four_facts_when_they_are_known(): void
    {
        $this->grant($this->north);
        $account = $this->account('1300', $this->north);
        $account->forceFill([
            'service_status' => 'فعال',
            'package' => 'unlimited',
            'activated_at' => '2026-08-11 10:00:00',
        ])->saveQuietly();

        $text = $this->listDevices();

        $this->assertStringContainsString('1300 — فعال — غير محدود — 2026-08-11', $text);
    }

    public function test_an_unknown_field_is_omitted_rather_than_dashed(): void
    {
        /*
         * A row reading `1300 — فعال` says everything known about that device.
         * `1300 — فعال — — —` says the same thing while looking broken, and at
         * fifteen rows it is a wall of dashes.
         */
        $this->grant($this->north);
        $account = $this->account('1300', $this->north);
        $account->forceFill([
            'service_status' => 'فعال',
            'package' => null,
            'activated_at' => null,
        ])->saveQuietly();

        $text = $this->listDevices();

        $this->assertStringContainsString('1300 — فعال', $text);
        $this->assertStringNotContainsString('1300 — فعال —', $text);
    }

    public function test_the_package_label_is_canonical(): void
    {
        $this->grant($this->north);
        $account = $this->account('1300', $this->north);
        $account->forceFill(['package' => '100gb', 'service_status' => 'فعال'])->saveQuietly();

        $this->assertStringContainsString('100 GB', $this->listDevices());
    }

    public function test_the_natural_order_matches_the_web_table(): void
    {
        // `2` before `10`, and the mini block after the standard one — the
        // shared `NaturalAccountNumberOrder`, not a second sort.
        $this->grant($this->north);
        foreach (['10', '2', '100', 'M5', '1'] as $number) {
            $this->account($number, $this->north);
        }

        $text = $this->listDevices();

        $order = [];
        foreach (explode("\n", $text) as $line) {
            if (preg_match('/^\d+\.\s+(\S+)/u', trim($line), $m) === 1) {
                $order[] = $m[1];
            }
        }

        $this->assertSame(['1', '2', '10', '100', 'M5'], $order);
    }

    // ---- the message stays sendable -------------------------------------------

    public function test_a_full_page_stays_inside_the_telegram_limit(): void
    {
        /*
         * Telegram refuses a message over 4,096 characters, and the failure
         * arrives as a silent non-delivery. Asserted against a worst case —
         * every field populated and long — rather than trusting the page size.
         */
        $this->grant($this->north);
        foreach (range(1, SenderDeviceListService::PAGE_SIZE) as $i) {
            $account = $this->account('M'.(100000 + $i), $this->north);
            $account->forceFill([
                'service_status' => 'مفعل من قبل الجهة',
                'package' => 'unlimited',
                'activated_at' => '2026-08-11 10:00:00',
            ])->saveQuietly();
        }

        $this->assertLessThan(4096, mb_strlen($this->listDevices()));
    }

    // ---- the branch name follows the flag -------------------------------------

    public function test_the_heading_names_the_branch_only_when_it_opted_in(): void
    {
        $this->grant($this->north);
        $this->account('1300', $this->north);

        $this->assertStringNotContainsString('فرع الشمال', $this->listDevices());

        $this->classification->forceFill(['telegram_show_entity_names' => true])->save();
        $this->resetConversation();

        $this->assertStringContainsString('فرع الشمال', $this->listDevices());
    }

    public function test_the_classification_and_place_are_never_named(): void
    {
        $this->grant($this->north);
        $this->classification->forceFill(['telegram_show_entity_names' => true])->save();
        $this->account('1300', $this->north);

        $text = $this->listDevices();

        $this->assertStringNotContainsString('شركة الشام', $text);
        $this->assertStringNotContainsString('مدرسة الزهور', $text);
    }

    // ---- helpers ---------------------------------------------------------------

    private function listDevices(int $page = 0): string
    {
        return $this->listDevicesMessage($page);
    }

    private function listDevicesMessage(int $page): string
    {
        $before = count($this->telegram->renderHistoryFor(self::CHAT));

        app(IntakeBotService::class)->handle(
            $page === 0 ? $this->message('/devices') : $this->tap('dv:list:'.$page),
        );

        $after = array_slice($this->telegram->renderHistoryFor(self::CHAT), $before);

        return implode("\n", array_map(fn ($m) => $m->text, $after));
    }

    private function tapMenu(): string
    {
        $before = count($this->telegram->renderHistoryFor(self::CHAT));
        app(IntakeBotService::class)->handle($this->tap('menu:devices'));
        $after = array_slice($this->telegram->renderHistoryFor(self::CHAT), $before);

        return implode("\n", array_map(fn ($m) => $m->text, $after));
    }

    private function send(string $text): string
    {
        $before = count($this->telegram->renderHistoryFor(self::CHAT));
        app(IntakeBotService::class)->handle($this->message($text));
        $after = array_slice($this->telegram->renderHistoryFor(self::CHAT), $before);

        return implode("\n", array_map(fn ($m) => $m->text, $after));
    }

    private function allText(): string
    {
        return implode("\n", array_map(
            fn ($m) => $m->text,
            $this->telegram->renderHistoryFor(self::CHAT),
        ));
    }

    /** @return list<string> */
    private function lastCallbacks(string $ignored): array
    {
        $history = $this->telegram->renderHistoryFor(self::CHAT);
        $last = $history[array_key_last($history)] ?? null;

        return $last === null ? [] : $last->callbackData();
    }

    private function resetConversation(): void
    {
        RateLimiter::clear('intake:'.self::CHAT);
        RateLimiter::clear('intake-bot:'.self::CHAT);
    }

    // ---- fixtures ---------------------------------------------------------------

    private function entity(string $name, Classification $classification): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();

        return $entity->fresh();
    }

    private function place(Entity $entity, string $name): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name])->save();

        return $place->fresh();
    }

    private function account(string $number, Entity $entity, bool $available = false): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number, 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => DeviceType::Standard,
            'classification_id' => $entity->classification_id,
            'entity_id' => $entity->id,
            'allocation_status' => $available ? AllocationStatus::Available : AllocationStatus::Activated,
            'service_status' => $available
                ? ServiceStatus::ReadyForActivation->value
                : ServiceStatus::Active->value,
            'activated_at' => $available ? null : now()->subDay(),
        ])->save();

        return $account->fresh();
    }

    private function linkSender(): void
    {
        $this->sender = User::factory()->create([
            'email' => 'device-list-sender@example.test',
            'telegram_chat_id' => self::CHAT,
        ]);
        $this->sender->forceFill(['role' => User::ROLE_SENDER])->save();

        (new IntakeSender)->forceFill([
            'telegram_id' => self::CHAT,
            'label' => 'مرسل',
            'classification_id' => $this->classification->id,
            'entity_id' => $this->north->id,
            'user_id' => $this->sender->id,
            'is_active' => true,
        ])->save();

        $this->sender = $this->sender->fresh();
    }

    private function grant(Entity $entity): void
    {
        (new UserScopeGrant)->forceFill([
            'user_id' => $this->sender->id,
            'entity_id' => $entity->id,
            'granted_at' => now(),
        ])->save();

        app(AccountScopeResolver::class)->forget($this->sender);
    }

    /** @return array<string,mixed> */
    private function message(string $text): array
    {
        return ['message' => [
            'message_id' => random_int(1000, 99999),
            'chat' => ['id' => self::CHAT, 'type' => 'private'],
            'from' => ['id' => self::CHAT],
            'text' => $text,
        ]];
    }

    /** @return array<string,mixed> */
    private function tap(string $data): array
    {
        return ['callback_query' => [
            'id' => (string) random_int(1000, 99999),
            'from' => ['id' => self::CHAT],
            'message' => [
                'message_id' => $this->customerCallbackMessageId(self::CHAT),
                'chat' => ['id' => self::CHAT, 'type' => 'private'],
            ],
            'data' => $this->customerCallback(self::CHAT, $data),
        ]];
    }
}
