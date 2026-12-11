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
use App\Modules\StarlinkIntake\Services\Commands\PublicRequestTypes;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\IntakeValidator;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * The optional note a requester may attach over Telegram.
 *
 * One question, asked once, between the last required answer and the review.
 * The two things that make it correct rather than merely present are both
 * tested here: it is asked for every request type without any handler having to
 * remember, and it is asked *once* — the loop it could produce (review asks for
 * a note, the note returns to review, review asks again) is the failure this
 * design exists to avoid, and the marker that prevents it is not the note's own
 * emptiness.
 */
/*
 * Column note, added when the two notes were separated.
 *
 * These assertions used to read `$submission->note`. That column is the
 * OPERATOR's completion note and it is sent to the customer; the requester's
 * note now has its own column, `requester_note`, because an operator
 * completing a request was overwriting what the requester had written. The
 * wizard's own answers bag still keys the answer `note` — that is its
 * vocabulary, translated at persistence.
 */
final class OptionalRequestNoteTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private const CHAT = '500';

    private FakeIntakeTelegramClient $tg;

    private string $entityCode = '';

    /** Menu button and the answers each wizard wants before the note. */
    /**
     * Every request type the bot offers, and the answers that reach its note
     * step. The identifier is part of the sequence rather than assumed, because
     * new activation does not start from an account number — it starts from a
     * serial and then builds a customer.
     *
     * `PublicRequestTypes::all()` is asserted against these keys below, so a
     * seventh request type cannot be added without deciding whether it carries
     * a requester note.
     */
    private const FLOWS = [
        'new_activation' => ['menu:new', ['M1HT12345678', '{ENTITY_CODE}', 'Ahmad Ali', 'ستاندارد', 'rq:priority:normal']],
        'fault' => ['menu:fault', ['700', 'لا يوجد اتصال', 'rq:priority:urgent']],
        'password_change' => ['menu:password', ['700', 'rq:priority:normal']],
        'device_stop' => ['menu:stop', ['700', 'انتهى العقد']],
        'device_temporary_stop' => ['menu:tempstop', ['700', 'إجازة صيفية']],
        'stopped_device_reactivation' => ['menu:reactivate', ['700']],
        // The device is the only question; its package pair is derived.
        'plan_change' => ['menu:planchange', ['700']],
        // The owner's three questions; the note is the shared review's, as
        // for every type (2026-10-22).
        'technical_account_addition' => ['menu:technical', ['700', 'tech@example.test', '00123']],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->linkedSender();
        $this->tg = $this->fakeIntakeTelegram();
    }

    /** @return list<array{0:string}> */
    public static function requestTypes(): array
    {
        return array_map(fn (string $command): array => [$command], array_keys(self::FLOWS));
    }

    // -- the question is asked, once, for everything ---------------------------

    #[DataProvider('requestTypes')]
    public function test_every_request_type_is_asked_for_a_note_before_the_review(string $command): void
    {
        $this->driveToNote($command);

        $this->assertSame(IntakeConversation::query()->where('telegram_id', self::CHAT)->value('step'), 'awaiting_optional_note');
        $this->assertStringContainsString('ملاحظة', (string) $this->tg->lastRenderedText(self::CHAT));
    }

    /**
     * The five that file straight from an account number.
     *
     * New activation is excluded from THIS test and only from this one: its
     * send leg needs a supervisor to choose a package and approve, which is a
     * different fixture. That it is asked for a note, and that the note it is
     * given reaches the review, are both covered — above for every type, and
     * below for new activation specifically.
     *
     * @return list<array{0:string}>
     */
    public static function existingAccountTypes(): array
    {
        return array_values(array_filter(
            self::requestTypes(),
            fn (array $row): bool => $row[0] !== 'new_activation',
        ));
    }

    #[DataProvider('existingAccountTypes')]
    public function test_a_note_reaches_the_submission_for_every_request_type(string $command): void
    {
        $this->driveToNote($command);
        $this->bot()->handle($this->update('الجهاز في الطابق الثاني'));
        $this->bot()->handle($this->tap('rv:send'));

        $submission = IntakeSubmission::query()->latest('id')->firstOrFail();
        $this->assertSame($command, $submission->command);
        $this->assertSame('الجهاز في الطابق الثاني', $submission->requester_note);
    }

    public function test_a_new_activation_carries_its_requester_note_to_the_review(): void
    {
        /*
         * New activation reaches the note through the same funnel as everything
         * else — `showReview()` asks before it renders — which is exactly why
         * the question is there and not in six command handlers. This pins the
         * half of that which does not need the approval fixture: the note is
         * asked for, taken, and shown back on the review the requester confirms.
         */
        $this->driveToNote('new_activation');

        $this->bot()->handle($this->update('الجهاز على السطح'));

        $this->assertSame('review', $this->conversation()->step);
        $this->assertStringContainsString('الجهاز على السطح', (string) $this->tg->lastRenderedText(self::CHAT));
        $this->assertSame(1, $this->timesAsked());
    }

    public function test_every_offered_request_type_is_covered_here(): void
    {
        /*
         * The completeness guard. A seventh request type cannot be added to the
         * bot without someone deciding whether it carries a requester note,
         * because this fails until it appears in FLOWS.
         */
        $offered = array_keys(PublicRequestTypes::all());
        $covered = array_keys(self::FLOWS);
        sort($offered);
        sort($covered);

        $this->assertSame($offered, $covered, 'a request type the bot offers is not covered by the note tests');
    }

    public function test_declining_goes_to_the_review_and_does_not_ask_again(): void
    {
        $this->driveToNote('fault');

        $this->bot()->handle($this->tap('nt:skip'));

        $this->assertSame('review', $this->conversation()->step);
        // The loop, stated as a test: an omitted note must not read as "not
        // asked yet" the next time the review is rendered.
        $this->assertStringNotContainsString('هل تريد إضافة ملاحظة', (string) $this->tg->lastRenderedText(self::CHAT));
        $this->assertSame(1, $this->timesAsked());
    }

    public function test_editing_another_field_does_not_ask_for_the_note_again(): void
    {
        $this->driveToNote('fault');
        $this->bot()->handle($this->update('ملاحظتي'));

        $this->bot()->handle($this->tap('rv:edit_menu'));
        $this->bot()->handle($this->tap('rv:edit:priority'));
        $this->bot()->handle($this->tap('rq:priority:low'));

        $this->assertSame('review', $this->conversation()->step);
        $this->assertSame(1, $this->timesAsked());
        // And the note survived the edit.
        $this->assertStringContainsString('ملاحظتي', (string) $this->tg->lastRenderedText(self::CHAT));
    }

    public function test_editing_a_field_after_declining_does_not_ask_for_the_note_again(): void
    {
        /*
         * The case that decides whether the marker is real.
         *
         * With the note deliberately empty, "have we asked?" and "is there a
         * note?" give different answers, and only the first one is the question.
         * A guard written as `note !== null` passes every other test in this
         * file and loops here: edit a field, get asked for the note again, skip
         * it again, edit again, forever.
         */
        $this->driveToNote('fault');
        $this->bot()->handle($this->tap('nt:skip'));

        $this->bot()->handle($this->tap('rv:edit_menu'));
        $this->bot()->handle($this->tap('rv:edit:priority'));
        $this->bot()->handle($this->tap('rq:priority:low'));

        $this->assertSame('review', $this->conversation()->step, 'an omitted note was mistaken for an unasked one');
        $this->assertSame(1, $this->timesAsked());
    }

    public function test_an_omitted_note_is_stored_as_nothing_rather_than_as_text(): void
    {
        $this->driveToNote('fault');
        $this->bot()->handle($this->tap('nt:skip'));
        $this->bot()->handle($this->tap('rv:send'));

        $submission = IntakeSubmission::query()->latest('id')->firstOrFail();
        // Not the Arabic label, not "-", not an empty string pretending to be a
        // note. The column is what every other surface reads.
        $this->assertNull($submission->requester_note);
    }

    public function test_the_resolution_marker_never_reaches_the_submitted_request(): void
    {
        /*
         * `note_resolved` is conversation state, not an answer.
         *
         * It lives beside `attributes` in `collected`, never inside it, because
         * `attributes` is handed whole to `new IntakeSubmission(...)` and to
         * `SenderRequestSubmissionService`. A key that leaked in there would be
         * dropped silently by mass assignment rather than refused, so the leak
         * would never surface — which is exactly why it is worth a test.
         */
        $this->driveToNote('fault');
        $this->bot()->handle($this->update('ملاحظة'));

        $collected = $this->conversation()->collected;
        $this->assertTrue((bool) ($collected['note_resolved'] ?? false), 'the marker is not where the guard reads it');
        $this->assertArrayNotHasKey('note_resolved', $collected['attributes'] ?? []);

        $this->bot()->handle($this->tap('rv:send'));

        $submission = IntakeSubmission::query()->latest('id')->firstOrFail();
        $this->assertArrayNotHasKey('note_resolved', $submission->getAttributes());
        $this->assertArrayNotHasKey('note_resolved', (array) $submission->payload);
    }

    // -- what the requester may send -------------------------------------------

    public function test_a_note_at_the_limit_is_accepted(): void
    {
        $this->driveToNote('fault');
        $note = str_repeat('ا', IntakeValidator::NOTE_LIMIT);

        $this->bot()->handle($this->update($note));

        $this->assertSame('review', $this->conversation()->step);
        $this->assertSame($note, $this->conversation()->collected['attributes']['note'] ?? null);
    }

    public function test_a_note_over_the_limit_is_refused_and_never_cut(): void
    {
        $this->driveToNote('fault');
        $note = str_repeat('ا', IntakeValidator::NOTE_LIMIT + 1);

        $this->bot()->handle($this->update($note));

        $this->assertSame('awaiting_optional_note', $this->conversation()->step, 'an over-long note advanced the wizard');
        $this->assertArrayNotHasKey('note', $this->conversation()->collected['attributes'] ?? []);
        $text = (string) $this->tg->lastRenderedText(self::CHAT);
        $this->assertStringContainsString((string) IntakeValidator::NOTE_LIMIT, $text);
        // Truncation would be worse than refusal: the operator would read words
        // the requester never finished writing, and nobody could see what was
        // lost.
        $this->assertStringNotContainsString(mb_substr($note, 0, 50), $text);
    }

    public function test_the_step_stays_usable_after_a_refusal(): void
    {
        $this->driveToNote('fault');
        $this->bot()->handle($this->update(str_repeat('ا', IntakeValidator::NOTE_LIMIT + 1)));

        $this->bot()->handle($this->update('ملاحظة قصيرة'));

        $this->assertSame('review', $this->conversation()->step);
        $this->assertSame('ملاحظة قصيرة', $this->conversation()->collected['attributes']['note'] ?? null);
    }

    public function test_media_where_a_note_was_asked_for_advances_nothing_and_says_so(): void
    {
        $this->driveToNote('fault');

        $this->bot()->handle(['message' => [
            'chat' => ['id' => self::CHAT, 'type' => 'private'],
            'from' => ['id' => self::CHAT],
            'photo' => [['file_id' => 'x']],
        ]]);

        $this->assertSame('awaiting_optional_note', $this->conversation()->step);
        $this->assertStringContainsString('نص', (string) $this->tg->lastRenderedText(self::CHAT));
    }

    public function test_a_note_that_looks_like_markup_is_stored_and_sent_verbatim(): void
    {
        $this->driveToNote('fault');
        $note = '*bold* _under_ `code` [x](http://e) <b>tag</b>';

        $this->bot()->handle($this->update($note));
        $this->bot()->handle($this->tap('rv:send'));

        // The transport sends no parse_mode precisely so this is inert rather
        // than interpreted. Nothing escapes it, and nothing needs to.
        $this->assertSame($note, IntakeSubmission::query()->latest('id')->firstOrFail()->requester_note);
        $this->assertStringContainsString($note, implode("\n", $this->tg->renderedTexts()));
    }

    public function test_the_note_is_never_logged(): void
    {
        $lines = [];
        Log::listen(function ($log) use (&$lines): void {
            $lines[] = $log->message.' '.json_encode($log->context, JSON_UNESCAPED_UNICODE);
        });

        $this->driveToNote('fault');
        $this->bot()->handle($this->update('سر لا يخرج من هنا'));
        $this->bot()->handle($this->tap('rv:send'));

        $this->assertStringNotContainsString('سر لا يخرج', implode("\n", $lines));
    }

    // -- the review, and changing your mind ------------------------------------

    public function test_the_review_shows_the_note(): void
    {
        $this->driveToNote('fault');

        $this->bot()->handle($this->update('الجهاز على السطح'));

        $this->assertStringContainsString('الجهاز على السطح', (string) $this->tg->lastRenderedText(self::CHAT));
    }

    public function test_the_review_says_so_when_there_is_no_note(): void
    {
        $this->driveToNote('fault');

        $this->bot()->handle($this->tap('nt:skip'));

        // Shown rather than omitted: a missing line reads as "my note was lost"
        // to somebody who typed one and as nothing at all to somebody who did
        // not, and neither can tell which happened.
        $this->assertStringContainsString(IntakeMessageCatalog::NO_NOTE, (string) $this->tg->lastRenderedText(self::CHAT));
    }

    public function test_a_note_can_be_replaced_before_sending(): void
    {
        $this->driveToNote('fault');
        $this->bot()->handle($this->update('الأولى'));

        $this->bot()->handle($this->tap('rv:edit_menu'));
        $this->bot()->handle($this->tap('rv:edit:note'));
        $this->bot()->handle($this->update('الثانية'));
        $this->bot()->handle($this->tap('rv:send'));

        $this->assertSame('الثانية', IntakeSubmission::query()->latest('id')->firstOrFail()->requester_note);
    }

    public function test_a_note_can_be_removed_before_sending(): void
    {
        $this->driveToNote('fault');
        $this->bot()->handle($this->update('سأزيلها'));

        $this->bot()->handle($this->tap('rv:edit_menu'));
        $this->bot()->handle($this->tap('rv:edit:note'));
        $this->bot()->handle($this->tap('nt:skip'));
        $this->bot()->handle($this->tap('rv:send'));

        $this->assertNull(IntakeSubmission::query()->latest('id')->firstOrFail()->requester_note);
    }

    public function test_the_note_is_editable_on_a_type_whose_data_fields_are_not(): void
    {
        // Stop requests refuse field edits because a re-validated account number
        // could be paired with a destination chosen for a different one. A note
        // is not part of that pairing.
        $this->driveToNote('device_stop');
        $this->bot()->handle($this->tap('nt:skip'));

        $this->bot()->handle($this->tap('rv:edit_menu'));
        $this->bot()->handle($this->tap('rv:edit:note'));
        $this->bot()->handle($this->update('أضفتها لاحقاً'));
        $this->bot()->handle($this->tap('rv:send'));

        $this->assertSame('أضفتها لاحقاً', IntakeSubmission::query()->latest('id')->firstOrFail()->requester_note);
    }

    // -- the button itself -----------------------------------------------------

    public function test_the_skip_button_is_routed_and_acknowledged(): void
    {
        $this->driveToNote('fault');

        $this->bot()->handle($this->tap('nt:skip'));

        // The defect this whole family of tests came from: the callback existed,
        // the step was right, and the prefix was not registered — so the tap did
        // nothing at all and looked like a broken state machine.
        $this->assertSame('review', $this->conversation()->step);
        $this->tg->assertAcknowledged();
    }

    public function test_a_skip_at_the_wrong_step_is_harmless(): void
    {
        $this->driveToNote('fault');
        $this->bot()->handle($this->tap('nt:skip'));

        // Already at the review: tapping it again must not re-run the stage.
        $this->bot()->handle($this->tap('nt:skip'));

        $this->assertSame('review', $this->conversation()->step);
        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_a_stale_skip_is_refused(): void
    {
        $this->driveToNote('fault');
        $current = (int) $this->conversation()->state_version;

        $this->bot()->handle($this->tapRaw('nt:skip~'.base_convert((string) max(0, $current - 1), 10, 36)));

        $this->assertSame('awaiting_optional_note', $this->conversation()->step);
        $this->tg->assertAcknowledged('لم يعد صالحاً');
    }

    // -- helpers ---------------------------------------------------------------

    private function bot(): IntakeBotService
    {
        return $this->app->make(IntakeBotService::class);
    }

    private function driveToNote(string $command): void
    {
        [$menu, $answers] = self::FLOWS[$command];

        $bot = $this->bot();
        $bot->handle($this->tap($menu));
        foreach ($answers as $answer) {
            // The branch is named by its 6-character public code, never by its
            // name — the whole point of the codes. Resolved here because a
            // const cannot hold a value the fixture generates.
            $answer = str_replace('{ENTITY_CODE}', (string) $this->entityCode, $answer);
            $bot->handle(str_starts_with($answer, 'rq:') ? $this->tap($answer) : $this->update($answer));
        }

        $this->assertSame('awaiting_optional_note', $this->conversation()?->step, "{$command} never reached the note step");
    }

    /** How many times the sender has been shown the note question. */
    private function timesAsked(): int
    {
        return count(array_filter(
            $this->tg->renderedTexts(self::CHAT),
            fn (string $text): bool => str_contains($text, 'هل تريد إضافة ملاحظة'),
        ));
    }

    private function conversation(): ?IntakeConversation
    {
        return IntakeConversation::query()->where('telegram_id', self::CHAT)->first();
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
    private function tap(string $bare): array
    {
        return $this->tapRaw($this->customerCallback(self::CHAT, $bare));
    }

    /** @return array<string,mixed> */
    private function tapRaw(string $data): array
    {
        return ['callback_query' => [
            'id' => 'cbq-'.md5($data.microtime()),
            'from' => ['id' => self::CHAT],
            'message' => [
                'message_id' => $this->customerCallbackMessageId(self::CHAT),
                'chat' => ['id' => self::CHAT, 'type' => 'private'],
            ],
            'data' => $data,
        ]];
    }

    private function linkedSender(): void
    {
        config()->set('starlink_intake.entity_bound.enabled', true);
        $classification = Classification::create(['name' => 'تصنيف']);
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => 'جهة'])->save();
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => 'مكان'])->save();
        app(EntityPublicCodeService::class)->backfill(true);
        app(DistributionPlacePublicCodeService::class)->backfill(true);
        $this->entityCode = (string) $entity->fresh()->public_code;

        $user = User::factory()->create([
            'role' => User::ROLE_SENDER,
            'telegram_chat_id' => self::CHAT,
            'telegram_linked_at' => now(),
        ]);
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id,
            'scope_key' => 'e:'.$entity->id,
            'entity_id' => $entity->id,
            'granted_at' => now(),
        ])->save();

        $account = (new StarlinkAccount)->forceFill(['account_number' => '700', 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => DeviceType::Standard,
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
            'is_active' => true,
            // A plan the plan change can name (65 = 100 GB).
            'financial_value_amount' => '65.00',
        ])->save();

        (new IntakeSender)->forceFill([
            'user_id' => $user->id,
            'telegram_id' => self::CHAT,
            'label' => 'مرسل',
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
            'is_active' => true,
        ])->save();
    }
}
