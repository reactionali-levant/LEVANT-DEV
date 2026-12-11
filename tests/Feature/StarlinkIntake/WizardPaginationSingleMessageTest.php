<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\EntityPublicCodeService;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Services\ConversationService;
use App\Modules\StarlinkIntake\Services\EntityBound\EntityChoice;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\Support\Telegram\RenderedTelegramMessage;
use Tests\TestCase;

/**
 * Paging through a long branch list must not fill the chat.
 *
 * The single-message rule is easy to hold for a wizard that moves forward:
 * every step replaces the last. Pagination is where it breaks, because a page
 * tap is not an answer — nothing about the request changed — and the naive
 * implementation answers it by sending the next page. A sender with fifty
 * branches then walks away from the keyboard having produced seven bot messages
 * for one question, and the screen they are meant to be looking at has scrolled
 * away.
 *
 * `WizardSingleMessageTest` covers the forward path. This covers the sideways
 * one, at a size where the difference is unmistakable: enough branches for
 * seven pages, walked to the end and back, asserting on the count of messages
 * SENT rather than on what any one of them says.
 */
final class WizardPaginationSingleMessageTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private const CHAT = '500';

    /** Seven pages at eight per page, so the pager is exercised, not just shown. */
    private const BRANCHES = 52;

    private FakeIntakeTelegramClient $tg;

    protected function setUp(): void
    {
        parent::setUp();
        $this->senderWithManyBranches();
        $this->tg = $this->fakeIntakeTelegram();
    }

    public function test_walking_every_page_sends_exactly_one_message(): void
    {
        $bot = app(IntakeBotService::class);

        // Open the wizard: one message, the prompt itself.
        $bot->handle($this->update('جديد'));
        $bot->handle($this->update('M1HT12345678'));

        $sentAfterPrompt = $this->sentCount();

        $pages = (int) ceil(self::BRANCHES / EntityChoice::PAGE_SIZE);
        $this->assertGreaterThan(5, $pages, 'the fixture is too small to exercise the pager');

        // Forward to the last page, then back to the first.
        for ($p = 1; $p < $pages; $p++) {
            $bot->handle($this->tap(EntityChoice::PAGE_CALLBACK_PREFIX.$p));
        }
        for ($p = $pages - 2; $p >= 0; $p--) {
            $bot->handle($this->tap(EntityChoice::PAGE_CALLBACK_PREFIX.$p));
        }

        $this->assertSame(
            $sentAfterPrompt,
            $this->sentCount(),
            'paging sent new messages instead of editing the one on screen',
        );
    }

    public function test_a_page_tap_actually_changes_which_branches_are_shown(): void
    {
        /*
         * The assertion that makes the message count above mean anything.
         *
         * Counting messages alone cannot fail for the right reason: if the page
         * prefix stopped being recognised, the tap would fall through to code
         * resolution, fail to match, and be redrawn as an error — still an
         * edit, still no new message. So this pins the CONTENT of the keyboard:
         * page 0 holds the first eight branches, page 3 holds the fourth eight,
         * and they share nothing.
         */
        $bot = app(IntakeBotService::class);
        $bot->handle($this->update('جديد'));
        $bot->handle($this->update('M1HT12345678'));

        $firstPage = $this->branchLabels();
        $this->assertCount(EntityChoice::PAGE_SIZE, $firstPage, 'the first page is not a full page');

        $bot->handle($this->tap(EntityChoice::PAGE_CALLBACK_PREFIX.'3'));
        $fourthPage = $this->branchLabels();

        $this->assertCount(EntityChoice::PAGE_SIZE, $fourthPage, 'page 3 did not render a page of branches');
        $this->assertSame([], array_intersect($firstPage, $fourthPage), 'page 3 showed the same branches as page 0');

        // And back again lands on exactly what it started with.
        $bot->handle($this->tap(EntityChoice::PAGE_CALLBACK_PREFIX.'0'));
        $this->assertSame($firstPage, $this->branchLabels(), 'paging back did not restore the first page');
    }

    /**
     * The branch names on the keyboard now, without the pager row.
     *
     * @return list<string>
     */
    private function branchLabels(): array
    {
        $keyboard = $this->tg->lastRendered(self::CHAT)?->keyboard ?? [];
        $labels = [];
        foreach ($keyboard as $row) {
            foreach ($row as $button) {
                $data = (string) ($button['callback_data'] ?? '');
                if (str_contains($data, EntityChoice::PAGE_CALLBACK_PREFIX)) {
                    continue;   // the pager itself, not a branch
                }
                $labels[] = (string) ($button['text'] ?? '');
            }
        }

        return $labels;
    }

    public function test_a_page_tap_leaves_the_request_untouched(): void
    {
        /*
         * Navigation is not an answer. A page number must not be able to select
         * a branch, and the step must not advance — otherwise scrolling a long
         * list files a request against whichever branch the pager happened to
         * land on.
         */
        $bot = app(IntakeBotService::class);
        $bot->handle($this->update('جديد'));
        $bot->handle($this->update('M1HT12345678'));

        $before = $this->conversationState();
        $bot->handle($this->tap(EntityChoice::PAGE_CALLBACK_PREFIX.'3'));

        $this->assertSame($before, $this->conversationState(), 'a page tap changed the request');
    }

    public function test_a_page_number_out_of_range_is_clamped_not_obeyed(): void
    {
        // The number arrives from a callback, so it is whatever the sender's
        // client chose to send.
        $bot = app(IntakeBotService::class);
        $bot->handle($this->update('جديد'));
        $bot->handle($this->update('M1HT12345678'));
        $sent = $this->sentCount();

        $bot->handle($this->tap(EntityChoice::PAGE_CALLBACK_PREFIX.'99999'));
        $bot->handle($this->tap(EntityChoice::PAGE_CALLBACK_PREFIX.'-4'));

        $this->assertSame($sent, $this->sentCount(), 'an out-of-range page sent a new message');
        $this->assertNotNull($this->conversationState(), 'an out-of-range page destroyed the conversation');
    }

    // ---- helpers -----------------------------------------------------------

    private function sentCount(): int
    {
        return count(array_filter(
            $this->tg->renderHistoryFor(self::CHAT),
            fn (RenderedTelegramMessage $m): bool => $m->method === RenderedTelegramMessage::METHOD_SEND,
        ));
    }

    private function conversationState(): ?string
    {
        $c = app(ConversationService::class)->current(self::CHAT);

        return $c === null ? null : $c->step.'|'.json_encode($c->collected['attributes'] ?? []);
    }

    private function senderWithManyBranches(): void
    {
        config()->set('starlink_intake.activation_workflow.enabled', true);
        config()->set('starlink_intake.entity_bound.enabled', true);
        config()->set('starlink_intake.threads.new_activation', '42');

        // Names shown, which is what produces the paged keyboard at all: a
        // classification that has not opted in renders a list of codes and has
        // nothing to page through.
        // Names shown, which is what produces the paged keyboard at all: a
        // classification that has not opted in renders a list of codes and has
        // nothing to page through.
        $classification = Classification::create(['name' => 'تصنيف']);
        $classification->forceFill(['telegram_show_entity_names' => true])->save();

        $user = User::factory()->create([
            'role' => User::ROLE_SENDER,
            'telegram_chat_id' => self::CHAT,
            'telegram_linked_at' => now(),
        ]);

        // ENTITY grants, one per branch. This is what makes the bot ask "which
        // branch?" with a keyboard; a single classification grant asks for a
        // typed party name instead and never paginates.
        for ($i = 1; $i <= self::BRANCHES; $i++) {
            $entity = new Entity;
            $entity->forceFill(['classification_id' => $classification->id, 'name' => "جهة {$i}"])->save();
            $place = new DistributionPlace;
            $place->forceFill(['entity_id' => $entity->id, 'name' => "مكان {$i}"])->save();

            (new UserScopeGrant)->forceFill([
                'user_id' => $user->id,
                'scope_key' => 'e:'.$entity->id,
                'entity_id' => $entity->id,
                'granted_at' => now(),
            ])->save();
        }

        app(EntityPublicCodeService::class)->backfill(true);
        app(DistributionPlacePublicCodeService::class)->backfill(true);

        (new IntakeSender)->forceFill([
            'user_id' => $user->id,
            'telegram_id' => self::CHAT,
            'label' => 'مرسل',
            'classification_id' => $classification->id,
            'is_active' => true,
        ])->save();
    }

    /** @return array<string,mixed> */
    private function update(string $text): array
    {
        return ['message' => [
            'message_id' => random_int(1000, 9999),
            'chat' => ['id' => self::CHAT, 'type' => 'private'],
            'from' => ['id' => self::CHAT],
            'text' => $text,
        ]];
    }

    /** @return array<string,mixed> */
    private function tap(string $data): array
    {
        return ['callback_query' => [
            'id' => 'cb'.random_int(1000, 9999),
            'from' => ['id' => self::CHAT],
            'message' => ['chat' => ['id' => self::CHAT], 'message_id' => $this->customerCallbackMessageId(self::CHAT)],
            'data' => $this->customerCallback(self::CHAT, $data),
        ]];
    }
}
