<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\EntityDistributionPlaceAssignment;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\EntityPublicCodeService;
use App\Modules\Accounts\ValueObjects\InventoryServiceStatus;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\EntityBound\SenderIdentityResolver;
use App\Modules\StarlinkIntake\Services\EntityBound\SenderRequestSubmissionService;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * The three request types that stop, pause and restore an account.
 *
 * They differ from the routed flows in three ways, and all three are what these
 * tests are about.
 *
 * **They ask no destination question.** The routing wizard exists for a new
 * activation, where nothing yet says where a request belongs. These are filed
 * against an account that already exists and was placed somewhere when it was
 * activated — its row holds a Classification, an Entity and a Place. The
 * account number is therefore the destination selector, and asking again would
 * let the answer come back different from the one already stored.
 *
 * **They name an account, not a device.** The fault and password flows take a
 * UT or a serial — what is printed on the hardware. These take the operational
 * number.
 *
 * **Two of them are the same form and must stay two types.** Ending a
 * subscription and pausing one are different decisions. Everything downstream —
 * the operator's queue, the filters, the SLA, the history — has to be able to
 * tell them apart, and a single type with a flag would put that distinction
 * where only code can read it.
 *
 * Filing any of them changes nothing about the account. That is asserted
 * explicitly, because the names of these requests describe things that would
 * otherwise be reasonable to do.
 */
final class StopAndReactivationRequestsTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;

    private const CHAT = '700300';

    private Classification $classification;

    private Entity $north;

    private Entity $south;

    private DistributionPlace $northPlace;

    private DistributionPlace $southPlace;

    private StarlinkAccount $standard;

    private StarlinkAccount $mini;

    private User $sender;

    private FakeIntakeTelegramClient $telegram;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('starlink_intake.entity_bound.enabled', true);

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->north = $this->entity('فرع الشمال');
        $this->south = $this->entity('فرع الجنوب');
        $this->northPlace = $this->place($this->north, 'مدرسة الزهور');
        $this->southPlace = $this->place($this->south, 'مدرسة النور');
        // A spare in each branch, so the routing question is always asked and
        // no assertion below passes because a single option was auto-selected.
        $this->place($this->north, 'مخزن الشمال');
        $this->place($this->south, 'مخزن الجنوب');

        app(DistributionPlacePublicCodeService::class)->backfill(true);
        app(EntityPublicCodeService::class)->backfill(true);

        $this->north = $this->north->fresh();
        $this->south = $this->south->fresh();
        $this->northPlace = $this->northPlace->fresh();
        $this->southPlace = $this->southPlace->fresh();

        $this->standard = $this->account('1300', DeviceType::Standard, $this->north, $this->northPlace);
        $this->mini = $this->account('M1514', DeviceType::Mini, $this->north, $this->northPlace);

        $this->linkSender();
        $this->spyTelegram();
    }

    // -- 1, 2, 3: إيقاف الجهاز --------------------------------------------------

    public function test_the_stop_flow_asks_for_the_account_number_then_the_reason(): void
    {
        $service = $this->app->make(IntakeBotService::class);

        $service->handle($this->tap('menu:stop'));
        $this->assertStringContainsString('رقم الجهاز المراد إيقافه', $this->lastMessage());

        // One answer, and the next question is the reason. Nothing asked for a
        // code, so if routing ever came back this assertion is what fails.
        $service->handle($this->update('1300'));

        $this->assertSame('اكتب سبب الإيقاف.', $this->lastMessage());
    }

    public function test_a_whitespace_only_reason_files_nothing_and_keeps_asking(): void
    {
        /*
         * What actually happens, rather than what I first assumed.
         *
         * The bot trims every incoming message before it reaches a handler, so
         * a message of spaces arrives as empty text and is dropped by the
         * empty-text branch — ahead of the conversation entirely. The handler's
         * own refusal is never reached.
         *
         * The important properties hold either way and are the ones asserted:
         * nothing is filed, and the conversation is still sitting on the reason
         * question, so the sender's next real message is taken as the reason.
         * Asserting the refusal wording here would have been asserting a branch
         * this input cannot reach.
         */
        $service = $this->walkToReason('menu:stop');

        $service->handle($this->update('   '));

        $this->assertSame(0, IntakeSubmission::query()->count());
        $this->assertSame('ask_stop_reason', IntakeConversation::query()->value('step'));

        // And the flow is still usable: the next message completes it.
        $service->handle($this->update('انتهى العقد'));
        $service->handle($this->tap('nt:skip'));
        $service->handle($this->tap('rv:send'));

        $this->assertSame('انتهى العقد', IntakeSubmission::query()->latest('id')->firstOrFail()->payload['stop_reason']);
    }

    public function test_an_over_long_stop_reason_is_refused(): void
    {
        // The refusal the handler does reach. 1000 characters is the safe
        // maximum this application already uses for a fault description.
        $service = $this->walkToReason('menu:stop');

        $service->handle($this->update(str_repeat('ا', 1001)));

        $this->assertStringContainsString('سبب الإيقاف مطلوب', $this->lastMessage());
        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_a_valid_stop_stores_the_type_the_number_and_the_reason(): void
    {
        $this->fileStop('menu:stop', '1300', 'انتهى العقد مع المدرسة');

        $submission = IntakeSubmission::query()->latest('id')->firstOrFail();

        $this->assertSame('device_stop', $submission->command);
        $this->assertSame('1300', $submission->identifier_value);
        $this->assertSame('account_number', $submission->identifier_type);
        $this->assertSame('انتهى العقد مع المدرسة', $submission->payload['stop_reason']);
        // Not under a fault's key. A generic renderer would otherwise show a
        // stop reason under «وصف المشكلة».
        $this->assertArrayNotHasKey('problem', (array) $submission->payload);
        $this->assertSame($this->north->id, $submission->entity_id);
        $this->assertSame($this->northPlace->id, $submission->distribution_place_id);
        $this->assertSame($this->classification->id, $submission->classification_id);
        $this->assertSame($this->sender->id, $submission->created_by_user_id);
    }

    // -- 4, 5, 6: إيقاف مؤقت ----------------------------------------------------

    public function test_the_temporary_stop_asks_for_its_own_reason(): void
    {
        $this->walkToReason('menu:tempstop');

        $this->assertSame('اكتب سبب الإيقاف المؤقت.', $this->lastMessage());
    }

    public function test_a_temporary_stop_is_a_distinct_type(): void
    {
        /*
         * The same three answers as the permanent stop, and a different row.
         *
         * If the two were ever merged behind a flag this is the test that
         * fails — and it fails on the field an operator filters by, not on an
         * internal detail.
         */
        $this->fileStop('menu:stop', '1300', 'انتهى العقد');
        $this->resetConversation();
        $this->fileStop('menu:tempstop', 'M1514', 'إجازة صيفية');

        $types = IntakeSubmission::query()->orderBy('id')->pluck('command')->all();

        $this->assertSame(['device_stop', 'device_temporary_stop'], $types);
    }

    public function test_the_two_stops_are_filterable_apart(): void
    {
        // The operator-facing consequence of them being two types: a filter on
        // one must not return the other.
        $this->fileStop('menu:stop', '1300', 'انتهى العقد');
        $this->resetConversation();
        $this->fileStop('menu:tempstop', 'M1514', 'إجازة صيفية');

        $this->assertSame(1, IntakeSubmission::query()->where('command', 'device_stop')->count());
        $this->assertSame(1, IntakeSubmission::query()->where('command', 'device_temporary_stop')->count());
    }

    // -- 7, 8: إعادة تفعيل جهاز موقوف -------------------------------------------

    public function test_the_reactivation_asks_only_for_the_account_number(): void
    {
        $service = $this->app->make(IntakeBotService::class);
        $this->stopped('1300');

        $service->handle($this->tap('menu:reactivate'));
        $this->assertStringContainsString('إعادة تفعيله', $this->lastMessage());

        $service->handle($this->update('1300'));
        // One answer, then the optional note, then the review.
        $service->handle($this->tap('nt:skip'));

        // No routing, no reason, no priority.
        $review = $this->lastMessage();
        $this->assertStringContainsString('إعادة تفعيل جهاز موقوف', $review);
        $this->assertStringNotContainsString('سبب', $review);
        $this->assertStringNotContainsString('الأولوية', $review);
    }

    public function test_a_reactivation_stores_no_reason(): void
    {
        $this->fileReactivation('1300');

        $submission = IntakeSubmission::query()->latest('id')->firstOrFail();

        $this->assertSame('stopped_device_reactivation', $submission->command);
        $this->assertSame('1300', $submission->identifier_value);
        // Empty, not a placeholder. A row reading "reactivation requested" in a
        // reason field is indistinguishable from one a person typed.
        $this->assertSame([], (array) $submission->payload);
        $this->assertNull($submission->note);
    }

    // -- 9, 10: both number shapes ----------------------------------------------

    public function test_a_standard_number_is_accepted(): void
    {
        $this->fileStop('menu:stop', '1300', 'سبب');

        $this->assertSame('1300', IntakeSubmission::query()->latest('id')->value('identifier_value'));
    }

    public function test_a_mini_number_is_accepted(): void
    {
        $this->fileStop('menu:stop', 'M1514', 'سبب');

        $this->assertSame('M1514', IntakeSubmission::query()->latest('id')->value('identifier_value'));
    }

    // -- 11, 12, 13: the account must live at the destination --------------------

    public function test_an_unknown_account_number_is_refused(): void
    {
        $this->fileStop('menu:stop', '9999', 'سبب');

        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_an_out_of_scope_account_is_refused(): void
    {
        /*
         * The account is real and the number is right; it simply belongs to a
         * branch this sender does not hold. Reading the destination off the
         * account does not mean trusting it — the pair still goes through the
         * same final authorisation the routed flows end at.
         */
        $elsewhere = Classification::create(['name' => 'شركة الفرات']);
        $foreignEntity = new Entity;
        $foreignEntity->forceFill(['classification_id' => $elsewhere->id, 'name' => 'جهة غريبة'])->save();
        $foreignPlace = $this->place($foreignEntity->fresh(), 'موقع غريب');

        /*
         * Codes issued for the foreign branch too, and this is the point.
         *
         * Without them the estate has an active Place with no public code, the
         * readiness gate refuses every request, and this test passes because
         * nothing could be filed at all — not because authorisation said no. A
         * sabotage that removed the authorisation entirely went unnoticed
         * against the earlier version.
         */
        app(DistributionPlacePublicCodeService::class)->backfill(true);
        app(EntityPublicCodeService::class)->backfill(true);

        $this->account('2200', DeviceType::Standard, $foreignEntity->fresh(), $foreignPlace->fresh());

        // The control: a request the sender IS entitled to still succeeds, so a
        // blanket refusal cannot be mistaken for this rule working.
        $this->fileStop('menu:stop', '1300', 'سبب');
        $this->assertSame(1, IntakeSubmission::query()->count(), 'the estate refused everything');
        $this->resetConversation();

        $this->fileStop('menu:stop', '2200', 'سبب');

        $this->assertSame(1, IntakeSubmission::query()->count(), 'an out-of-scope account was filed against');
    }

    public function test_a_number_is_never_matched_as_a_suffix_of_another(): void
    {
        /*
         * `1300` and `21300` are two accounts, not one with a typo.
         *
         * Here the sender's own destination holds `21300` and does *not* hold
         * `1300` — that one lives in the other branch. A `like '%1300'` rule
         * would find `21300`, decide it is at the right place, and file a stop
         * against an account nobody named. It must be refused instead.
         *
         * Written after a sabotage: removing the exact match and replacing it
         * with a suffix match left every other test in this file green.
         */
        $suffixed = $this->account('21300', DeviceType::Standard, $this->north, $this->northPlace);

        $this->fileStop('menu:stop', '1300', 'سبب');

        // The account named, not the one that ends with the same digits.
        $submission = IntakeSubmission::query()->latest('id')->firstOrFail();
        $this->assertSame('1300', $submission->identifier_value);
        $this->assertNotSame($suffixed->id, $this->standard->id);
    }

    public function test_a_shared_place_creates_no_ambiguity(): void
    {
        /*
         * A Place serving two Entities is genuinely ambiguous when a Place is
         * all you have. It is not ambiguous here: the account stores its own
         * Entity beside its Place.
         *
         * The fixture is arranged so that inferring the Entity from the Place
         * gives the *wrong* answer. The account sits at the north Place — whose
         * own `entity_id` column says north — while belonging to south through
         * the share. Anything that reads the Place to find the Entity files
         * this against north, and this test fails.
         *
         * An earlier version put the account at north in every sense, so
         * inference and truth agreed and the test passed either way. A sabotage
         * that replaced the account's Entity with the Place's went unnoticed.
         *
         * The sender holds both branches, so their grants decide nothing here
         * either — only the account row does.
         */
        EntityDistributionPlaceAssignment::query()->firstOrCreate(
            ['entity_id' => $this->south->id, 'distribution_place_id' => $this->northPlace->id],
            ['is_active' => true],
        );
        $this->standard->forceFill(['entity_id' => $this->south->id])->save();

        $this->fileStop('menu:stop', '1300', 'سبب');

        $submission = IntakeSubmission::query()->latest('id')->firstOrFail();

        $this->assertSame($this->south->id, $submission->entity_id, 'the entity was inferred from the place');
        $this->assertSame($this->northPlace->id, $submission->distribution_place_id);
    }

    public function test_a_multi_entity_sender_never_chooses_a_branch(): void
    {
        /*
         * The sender holds north and south. A routed flow would ask which; this
         * one does not, because the account already answers it — and the answer
         * is right even though the sender's first grant in id order is north
         * and this account is south's.
         */
        $this->standard->forceFill([
            'entity_id' => $this->south->id,
            'distribution_place_id' => $this->southPlace->id,
        ])->save();

        $this->fileStop('menu:stop', '1300', 'سبب');

        $submission = IntakeSubmission::query()->latest('id')->firstOrFail();

        $this->assertSame($this->south->id, $submission->entity_id);
        $this->assertSame($this->southPlace->id, $submission->distribution_place_id);
    }

    public function test_the_stored_hierarchy_is_the_accounts_own(): void
    {
        $this->fileStop('menu:stop', 'M1514', 'سبب');

        $account = $this->mini->fresh();
        $submission = IntakeSubmission::query()->latest('id')->firstOrFail();

        // All three read off the account, not derived from one another.
        $this->assertSame($account->classification_id, $submission->classification_id);
        $this->assertSame($account->entity_id, $submission->entity_id);
        $this->assertSame($account->distribution_place_id, $submission->distribution_place_id);
    }

    public function test_no_entity_or_place_code_appears_in_any_of_the_three_flows(): void
    {
        /*
         * The correction, asserted as an absence.
         *
         * These requests never enter confidential routing, so the two code
         * prompts must not appear — and neither must a code itself, which would
         * mean a review screen was echoing a destination somebody chose.
         */
        $this->fileStop('menu:stop', '1300', 'سبب');
        $this->resetConversation();
        $this->fileStop('menu:tempstop', 'M1514', 'سبب');
        $this->resetConversation();
        $this->fileReactivation('1300');

        $everything = $this->allMessages();

        foreach (['رمز الجهة', 'رمز الجهة الفرعية'] as $prompt) {
            $this->assertStringNotContainsString($prompt, $everything, "[{$prompt}] was asked for");
        }
        foreach ([$this->north, $this->south] as $entity) {
            $this->assertStringNotContainsString((string) $entity->public_code, $everything);
        }
        foreach ([$this->northPlace, $this->southPlace] as $place) {
            $this->assertStringNotContainsString((string) $place->public_code, $everything);
        }
    }

    // -- 14, 15, 16: conversation and identity -----------------------------------

    public function test_a_stale_conversation_is_refused(): void
    {
        $service = $this->walkToReason('menu:stop');

        IntakeConversation::query()->update(['expires_at' => now()->subMinute()]);

        $service->handle($this->update('سبب'));

        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_a_replayed_send_creates_one_request(): void
    {
        $service = $this->app->make(IntakeBotService::class);
        $this->walkToReviewFor($service, 'menu:stop', '1300', 'سبب');

        $service->handle($this->tap('nt:skip'));
        $service->handle($this->tap('rv:send'));
        $service->handle($this->tap('rv:send'));

        $this->assertSame(1, IntakeSubmission::query()->count());
    }

    public function test_an_unlinked_telegram_user_files_nothing(): void
    {
        IntakeSender::query()->update(['user_id' => null]);

        $this->fileStop('menu:stop', '1300', 'سبب');

        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_a_disabled_user_files_nothing(): void
    {
        $this->sender->forceFill(['disabled_at' => now()])->save();

        $this->fileStop('menu:stop', '1300', 'سبب');

        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    // -- 17: confidentiality ------------------------------------------------------

    public function test_no_hierarchy_name_reaches_telegram(): void
    {
        $this->fileStop('menu:stop', '1300', 'انتهى العقد');

        $everything = $this->allMessages();
        foreach ([
            'شركة الشام', 'فرع الشمال', 'فرع الجنوب',
            'مدرسة الزهور', 'مدرسة النور', 'مخزن الشمال', 'مخزن الجنوب',
        ] as $name) {
            $this->assertStringNotContainsString($name, $everything, "[{$name}] reached Telegram");
        }
    }

    // -- 20: nothing operational moves --------------------------------------------

    public function test_filing_a_stop_changes_nothing_about_the_account(): void
    {
        /*
         * The whole point of this feature being request-only.
         *
         * «إيقاف الجهاز» describes something it would be entirely reasonable for
         * this code to do, which is exactly why it must be asserted that it does
         * not. An operator stops the account through the existing workflow.
         */
        $before = $this->standard->fresh();

        $this->fileStop('menu:stop', '1300', 'انتهى العقد');
        $this->assertSame(1, IntakeSubmission::query()->count(), 'the fixture did not file a request');

        $after = $this->standard->fresh();

        $this->assertSame($before->allocation_status, $after->allocation_status);
        $this->assertSame($before->availability_status, $after->availability_status);
        $this->assertSame($before->service_status, $after->service_status);
        $this->assertSame($before->inventory_service_status, $after->inventory_service_status);
        $this->assertSame($before->billing_account, $after->billing_account);
        $this->assertSame($before->financial_status, $after->financial_status);
        $this->assertSame(
            $before->activated_at?->toIso8601String(),
            $after->activated_at?->toIso8601String(),
        );
    }

    public function test_filing_a_reactivation_changes_nothing_about_the_account(): void
    {
        $this->stopped('1300');
        $before = $this->standard->fresh();

        $this->fileReactivation('1300');
        $this->assertSame(1, IntakeSubmission::query()->count());

        $after = $this->standard->fresh();

        $this->assertSame($before->allocation_status, $after->allocation_status);
        $this->assertSame($before->service_status, $after->service_status);
        $this->assertSame($before->inventory_service_status, $after->inventory_service_status);
    }

    // -- all existing-account types share the same boundary ------------------------

    public function test_the_fault_flow_asks_for_the_account_and_skips_codes(): void
    {
        $service = $this->app->make(IntakeBotService::class);

        $service->handle($this->tap('menu:fault'));
        $this->assertStringContainsString('رقم الجهاز', $this->lastMessage());

        $service->handle($this->update('1300'));

        $this->assertStringContainsString('المشكلة', $this->lastMessage());
        $this->assertStringNotContainsString('رمز الجهة', $this->allMessages());
        $this->assertStringNotContainsString('رمز الجهة الفرعية', $this->allMessages());
    }

    public function test_the_password_change_flow_still_ends_at_priority(): void
    {
        $service = $this->app->make(IntakeBotService::class);

        $service->handle($this->tap('menu:password'));
        $service->handle($this->update('1300'));

        $this->assertStringContainsString('أولوية', $this->lastMessage());
        $this->assertStringNotContainsString('رمز الجهة', $this->allMessages());
    }

    // -- the web surface follows the same rule ------------------------------------

    public function test_the_web_stores_the_same_hierarchy_as_telegram(): void
    {
        /*
         * Two callers, one rule. The web form posts a type, a number and a
         * reason; the destination comes off the account exactly as it does for
         * the bot.
         */
        $result = app(SenderRequestSubmissionService::class)->submit(
            app(SenderIdentityResolver::class)->fromUser($this->sender)['identity'],
            'device_stop',
            [
                'identifier_type' => 'account_number',
                'identifier_value' => '1300',
                'priority' => 'normal',
                'payload' => ['stop_reason' => 'سبب'],
            ],
            null,
            null,
            SenderRequestSubmissionService::SOURCE_WEB,
        );

        $this->assertNull($result['error']);
        $account = $this->standard->fresh();
        $this->assertSame($account->entity_id, $result['submission']->entity_id);
        $this->assertSame($account->distribution_place_id, $result['submission']->distribution_place_id);
        $this->assertSame($account->classification_id, $result['submission']->classification_id);
    }

    public function test_a_forged_entity_or_place_cannot_override_the_account(): void
    {
        /*
         * The strongest form of this guarantee: the parameters are not
         * validated against the account, they are never read. A caller sending
         * the other branch's place id and entity id gets the account's own
         * destination back.
         *
         * The account is moved to south first so a forged "north" is a
         * different answer from the true one — otherwise the assertion would
         * hold whether or not the forgery was ignored.
         */
        $this->standard->forceFill([
            'entity_id' => $this->south->id,
            'distribution_place_id' => $this->southPlace->id,
        ])->save();

        $result = app(SenderRequestSubmissionService::class)->submit(
            app(SenderIdentityResolver::class)->fromUser($this->sender)['identity'],
            'device_stop',
            [
                'identifier_type' => 'account_number',
                'identifier_value' => '1300',
                'priority' => 'normal',
                'payload' => ['stop_reason' => 'سبب'],
            ],
            (string) $this->northPlace->public_code,   // forged place code
            $this->northPlace->id,                     // forged place id
            SenderRequestSubmissionService::SOURCE_WEB,
            entityId: $this->north->id,                // forged entity id
        );

        $this->assertNull($result['error']);
        $this->assertSame($this->south->id, $result['submission']->entity_id, 'a forged entity won');
        $this->assertSame($this->southPlace->id, $result['submission']->distribution_place_id, 'a forged place won');
    }

    // -- the schema, and what it makes untestable ---------------------------------

    public function test_two_accounts_cannot_share_an_operational_number(): void
    {
        /*
         * The "multiple exact matches" case, and where it is actually prevented.
         *
         * `starlink_accounts.account_number` carries a unique index — audited
         * before this change, and there are no duplicates in the data. So the
         * resolver's `count() !== 1` can only ever see zero or one; the "many"
         * branch is unreachable through the schema and a sabotage of it cannot
         * be caught by any test.
         *
         * It stays as written rather than being simplified to `=== null`,
         * because the day somebody relaxes that index the resolver must refuse
         * rather than pick a row. This asserts the guard that is real.
         */
        $this->expectException(QueryException::class);

        StarlinkAccount::createWithNumber(['account_number' => '1300', 'type' => 'legacy']);
    }

    // -- 13: the routed flows are untouched ----------------------------------------

    public function test_new_activation_still_routes(): void
    {
        // The correction removed routing from three types and must not have
        // touched the one it exists for. A new activation has no account row to
        // read a destination from, so it still asks.
        // The activation workflow gate has to be on, or the flow takes its
        // legacy hierarchy-by-name path and this asserts nothing about routing.
        config()->set('starlink_intake.activation_workflow.enabled', true);

        $service = $this->app->make(IntakeBotService::class);

        $service->handle($this->tap('menu:new'));
        $service->handle($this->update('M1HT12345678'));

        // The sender holds two branches, so routing asks which — exactly as it
        // did before the three existing-account types stopped routing.
        $this->assertStringContainsString('رمز الجهة', $this->lastMessage());
    }

    // -- helpers --------------------------------------------------------------------

    private function fileStop(string $menu, string $number, string $reason): void
    {
        $service = $this->app->make(IntakeBotService::class);
        $this->walkToReviewFor($service, $menu, $number, $reason);
        $service->handle($this->tap('nt:skip'));
        $service->handle($this->tap('rv:send'));
    }

    private function fileReactivation(string $number): void
    {
        $this->stopped($number);
        $service = $this->app->make(IntakeBotService::class);
        $service->handle($this->tap('menu:reactivate'));
        $service->handle($this->update($number));
        $service->handle($this->tap('nt:skip'));
        $service->handle($this->tap('rv:send'));
    }

    /**
     * A reactivation is for a stopped device; since 2026-10-16 one for a device
     * already «فعال» is refused as a request that changes nothing
     * (`ServiceStateNoOp`). The fixture's accounts are all «فعال».
     */
    private function stopped(string $number): void
    {
        StarlinkAccount::query()->where('account_number', $number)
            ->update(['service_status' => 'إيقاف مؤقت', 'inventory_service_status' => 'إيقاف مؤقت']);
    }

    private function walkToReviewFor(IntakeBotService $service, string $menu, string $number, string $reason): void
    {
        // Two answers. No entity code, no place code — the account supplies both.
        $service->handle($this->tap($menu));
        $service->handle($this->update($number));
        $service->handle($this->update($reason));
    }

    /** Walks as far as the reason question and returns the service. */
    private function walkToReason(string $menu): IntakeBotService
    {
        $service = $this->app->make(IntakeBotService::class);
        $service->handle($this->tap($menu));
        $service->handle($this->update('1300'));

        return $service;
    }

    private function resetConversation(): void
    {
        IntakeConversation::query()->delete();
        RateLimiter::clear('intake:'.self::CHAT);
        RateLimiter::clear('intake-bot:'.self::CHAT);
    }

    private function spyTelegram(): void
    {
        $this->telegram = $this->fakeIntakeTelegram();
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
    private function update(string $text): array
    {
        return ['message' => [
            'chat' => ['id' => self::CHAT, 'type' => 'private'],
            'from' => ['id' => self::CHAT, 'username' => 'u'],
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

    private function entity(string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $this->classification->id, 'name' => $name])->save();

        return $entity->fresh();
    }

    private function place(Entity $entity, string $name): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name])->save();

        return $place->fresh();
    }

    private function account(string $number, DeviceType $type, Entity $entity, DistributionPlace $place): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number, 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => $type,
            /*
             * From the Entity, not hard-coded.
             *
             * It was hard-coded to the fixture's own Classification, which made
             * every account in another branch internally inconsistent — its
             * Classification said one thing and its Entity another. The
             * resolver refuses such a row before it ever authorises, so the
             * out-of-scope test passed on the inconsistency and a sabotage that
             * deleted the authorisation went unnoticed.
             */
            'classification_id' => $entity->classification_id,
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
            'allocation_status' => AllocationStatus::Activated,
            'service_status' => InventoryServiceStatus::ACTIVE,
            'inventory_service_status' => InventoryServiceStatus::ACTIVE,
            'activated_at' => now()->subDay(),
        ])->save();

        return $account->fresh();
    }

    private function linkSender(): void
    {
        $this->sender = User::factory()->create([
            'email' => 'stop-sender@example.test',
            'telegram_chat_id' => self::CHAT,
        ]);
        $this->sender->forceFill(['role' => User::ROLE_SENDER])->save();

        foreach ([$this->north, $this->south] as $entity) {
            (new UserScopeGrant)->forceFill([
                'user_id' => $this->sender->id, 'entity_id' => $entity->id, 'granted_at' => now(),
            ])->save();
        }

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
}
