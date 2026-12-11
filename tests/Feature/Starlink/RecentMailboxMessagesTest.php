<?php

declare(strict_types=1);

namespace Tests\Feature\Starlink;

use App\Models\User;
use App\Modules\StarlinkHelper\Mailbox\Contracts\MailboxReaderContract;
use App\Modules\StarlinkHelper\Services\DTO\CodeResult;
use App\Modules\StarlinkHelper\Services\DTO\MailboxMessageSummary;
use App\Modules\StarlinkHelper\Services\DTO\RecentMessagesResult;
use App\Modules\StarlinkHelper\Services\MailCodeService;
use App\Modules\StarlinkHelper\Services\RecentMailboxMessagesService;
use App\Modules\StarlinkHelper\Services\Telegram\TelegramClient;
use App\Modules\StarlinkHelper\Services\Telegram\TelegramMessageFormatter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Mockery;
use Tests\Support\Mailbox\FakeMailboxReader;
use Tests\TestCase;

/**
 * `/emails <account>` — the newest few messages in a mailbox.
 *
 * Two halves, tested separately because they fail separately: the service,
 * which decides what a summary contains, and the webhook, which decides who
 * is allowed to ask.
 */
final class RecentMailboxMessagesTest extends TestCase
{
    use RefreshDatabase;

    private const IMAP_CONFIG = [
        'host' => 'imap.test',
        'port' => 993,
        'encryption' => 'ssl',
        'mailbox' => 'INBOX',
        'fixed_password' => 'x',
        'open_timeout' => 5,
        'read_timeout' => 5,
        'scan_recent_count' => 5,
    ];

    /** A fixture from tests/Fixtures/mailbox. */
    private function fixture(string $name): string
    {
        return (string) file_get_contents(base_path('tests/Fixtures/mailbox/'.$name));
    }

    /**
     * A minimal single-part raw message.
     *
     * The mailbox hands over whole RFC-822 messages and the service parses
     * them, so a test that passed a bare body would be exercising a shape the
     * server never produces.
     */
    private function plain(string $body, string $contentType = 'text/plain; charset="UTF-8"'): string
    {
        return implode("\r\n", [
            'From: Starlink <no-reply@starlink.com>',
            'Subject: Test',
            'MIME-Version: 1.0',
            'Content-Type: '.$contentType,
            '',
            $body,
            '',
        ]);
    }

    private function html(string $body): string
    {
        return $this->plain($body, 'text/html; charset="UTF-8"');
    }

    private function service(FakeMailboxReader $reader): RecentMailboxMessagesService
    {
        $this->app->bind(MailboxReaderContract::class, static fn (): MailboxReaderContract => $reader);

        return new RecentMailboxMessagesService(self::IMAP_CONFIG, $this->app);
    }

    // ---- the summary ---------------------------------------------------------

    public function test_it_returns_the_newest_messages_first(): void
    {
        $reader = new FakeMailboxReader([
            ['subject' => 'Oldest', 'from' => 'a@x.test', 'udate' => 1_700_000_000, 'raw' => $this->plain('first body')],
            ['subject' => 'Middle', 'from' => 'b@x.test', 'udate' => 1_700_000_100, 'raw' => $this->plain('second body')],
            ['subject' => 'Newest', 'from' => 'c@x.test', 'udate' => 1_700_000_200, 'raw' => $this->plain('third body')],
        ]);

        $result = $this->service($reader)->fetch('m600@example.test');

        $this->assertSame(RecentMessagesResult::STATUS_OK, $result->status);
        $this->assertSame(
            ['Newest', 'Middle', 'Oldest'],
            array_map(static fn ($m): string => $m->subject, $result->messages),
        );
    }

    public function test_it_returns_at_most_five_messages(): void
    {
        $messages = [];
        foreach (range(1, 12) as $i) {
            $messages[] = ['subject' => "Message {$i}", 'from' => 'a@x.test', 'udate' => 1_700_000_000 + $i, 'raw' => $this->plain("body {$i}")];
        }

        $result = $this->service(new FakeMailboxReader($messages))->fetch('m600@example.test');

        $this->assertCount(5, $result->messages);
        $this->assertSame('Message 12', $result->messages[0]->subject);
        $this->assertSame(5, RecentMailboxMessagesService::MESSAGE_LIMIT, 'the limit moved without this test being told');
    }

    public function test_a_caller_cannot_ask_for_more_than_the_limit(): void
    {
        // The parameter narrows and never widens. A `/emails m600 500` that
        // ever reached the service must not turn one command into five hundred
        // body fetches against somebody's mailbox.
        $messages = [];
        foreach (range(1, 20) as $i) {
            $messages[] = ['subject' => "M{$i}", 'from' => 'a@x.test', 'udate' => 1_700_000_000 + $i, 'raw' => $this->plain('b')];
        }

        $result = $this->service(new FakeMailboxReader($messages))->fetch('m600@example.test', 500);

        $this->assertCount(5, $result->messages);
    }

    public function test_an_empty_mailbox_is_reported_as_empty(): void
    {
        $result = $this->service(new FakeMailboxReader([]))->fetch('m600@example.test');

        $this->assertSame(RecentMessagesResult::STATUS_EMPTY, $result->status);
        $this->assertSame([], $result->messages);
    }

    public function test_a_failed_login_is_an_auth_error_and_not_an_empty_mailbox(): void
    {
        // The two read identically to a user and mean opposite things: one says
        // "nothing has arrived yet", the other says "this account does not work".
        $reader = new FakeMailboxReader([], authSucceeds: false, error: 'AUTHENTICATE failed');

        $result = $this->service($reader)->fetch('m600@example.test');

        $this->assertSame(RecentMessagesResult::STATUS_AUTH_ERROR, $result->status);
        $this->assertFalse($result->isSuccess());
    }

    public function test_the_connection_is_always_closed(): void
    {
        $reader = new FakeMailboxReader([['subject' => 'x', 'from' => 'a@x.test', 'udate' => 1, 'raw' => $this->plain('y')]]);

        $this->service($reader)->fetch('m600@example.test');

        $this->assertContains('close', $reader->calls);
    }

    // ---- which MIME part is the body -------------------------------------------

    public function test_the_related_inline_logo_shape_shows_the_text_body(): void
    {
        /*
         * THE case this service was rewritten for.
         *
         *     multipart/related
         *       |- multipart/alternative
         *       |    |- text/plain
         *       |    `- text/html
         *       `- image/png          <- the LAST top-level part
         *
         * `fetchSmartBody()` indexes the last top-level part and calls it the
         * body, so for this extremely ordinary branded email it returns the
         * logo: a base64 PNG, decoded, rendered into a chat as the preview of
         * somebody's statement. This shape is why `MimeMessage` exists -- it
         * is the defect that broke the password-reset flow -- and a feature
         * whose entire job is to preview a message must not use the reader the
         * repository already documents as inadequate for it.
         */
        $reader = new FakeMailboxReader([[
            'subject' => 'Your September statement is ready',
            'from' => 'no-reply@starlink.com',
            'udate' => 1_758_268_800,
            'raw' => $this->fixture('preview-related-inline-logo.eml'),
        ]]);

        $preview = $this->service($reader)->fetch('m600@example.test')->messages[0]->preview;

        $this->assertStringContainsString('Your September statement is ready to view.', $preview);
        $this->assertStringContainsString('95.00 EUR', $preview);

        // None of the wreckage the positional reader produced.
        $this->assertStringNotContainsString('iVBORw0KGgo', $preview, 'the base64 PNG reached the preview');
        $this->assertStringNotContainsString('PNG', $preview);
        $this->assertStringNotContainsString('OUTER-r1', $preview, 'a MIME boundary reached the preview');
        $this->assertStringNotContainsString('INNER-r2', $preview);
        $this->assertStringNotContainsString('Content-Type', $preview);
        $this->assertStringNotContainsString('cid:logo', $preview);

        // And nothing unprintable: a decoded PNG is mostly control bytes, so
        // this fails loudly for any binary that got through by another route.
        $this->assertSame(0, preg_match('/[\\x00-\\x08\\x0E-\\x1F]/', $preview), 'binary bytes reached the preview');
    }

    public function test_the_plain_part_wins_over_the_html_part(): void
    {
        // Both exist, and text/plain IS the readable body -- the sender wrote
        // it for exactly this purpose and nothing has to be un-marked-up.
        $reader = new FakeMailboxReader([[
            'subject' => 'Service update', 'from' => 'a@x.test', 'udate' => 1,
            'raw' => $this->fixture('preview-alternative.eml'),
        ]]);

        $preview = $this->service($reader)->fetch('m600@example.test')->messages[0]->preview;

        $this->assertSame('The plain part, which is the one a preview should show.', $preview);
        $this->assertStringNotContainsString('The HTML part.', $preview);
    }

    public function test_a_plain_text_only_message_reads_straight_through(): void
    {
        $reader = new FakeMailboxReader([[
            'subject' => 'Password changed', 'from' => 'a@x.test', 'udate' => 1,
            'raw' => $this->fixture('preview-plain-only.eml'),
        ]]);

        $this->assertSame(
            'The password for your Starlink account was changed on 19 September.',
            $this->service($reader)->fetch('m600@example.test')->messages[0]->preview,
        );
    }

    public function test_an_html_only_message_is_reduced_to_its_text(): void
    {
        $reader = new FakeMailboxReader([[
            'subject' => 'Welcome', 'from' => 'a@x.test', 'udate' => 1,
            'raw' => $this->fixture('preview-html-only.eml'),
        ]]);

        $preview = $this->service($reader)->fetch('m600@example.test')->messages[0]->preview;

        $this->assertSame('Welcome to Starlink. Your kit ships next week.', $preview);

        // The stylesheet is the case a bare strip_tags() gets wrong: CSS is
        // text, so it survives, and becomes the preview of every HTML email.
        $this->assertStringNotContainsString('color:#ff0000', $preview);
        $this->assertStringNotContainsString('<', $preview);
    }

    public function test_an_attachment_after_the_body_is_not_the_body(): void
    {
        // multipart/mixed[ alternative[plain, html], application/pdf ]. The PDF
        // is again the LAST top-level part.
        $reader = new FakeMailboxReader([[
            'subject' => 'Invoice INV-8842', 'from' => 'a@x.test', 'udate' => 1,
            'raw' => $this->fixture('preview-attachment-after-body.eml'),
        ]]);

        $preview = $this->service($reader)->fetch('m600@example.test')->messages[0]->preview;

        $this->assertSame('Invoice INV-8842 is attached.', $preview);
        $this->assertStringNotContainsString('JVBERi0', $preview, 'the base64 PDF reached the preview');
        $this->assertStringNotContainsString('MIX-m1', $preview);
    }

    public function test_an_attached_text_document_is_never_the_body(): void
    {
        /*
         * The attachment protection, proved from this consumer.
         *
         * The message body is HTML and the ATTACHMENT is text/plain, so
         * plain-first precedence would reach for the attachment -- and an
         * implementation that ignored `Content-Disposition` would preview
         * whatever a stranger chose to attach instead of what they wrote.
         * `MimeMessage` already skips it; this asserts the service is actually
         * getting that protection rather than reimplementing the walk.
         */
        $reader = new FakeMailboxReader([[
            'subject' => 'Your requested export', 'from' => 'a@x.test', 'udate' => 1,
            'raw' => $this->fixture('preview-attached-text-document.eml'),
        ]]);

        $preview = $this->service($reader)->fetch('m600@example.test')->messages[0]->preview;

        $this->assertSame('The export you asked for is attached.', $preview);
        $this->assertStringNotContainsString('account,serial,status', $preview);
        $this->assertStringNotContainsString('4PBA068083778CT', $preview);
    }

    public function test_a_message_with_no_readable_part_previews_nothing(): void
    {
        // A bare attachment, or a shape we cannot read. The subject and date
        // still identify the message; inventing a preview would not.
        $reader = new FakeMailboxReader([[
            'subject' => 'Scan', 'from' => 'a@x.test', 'udate' => 1,
            'raw' => implode("\r\n", [
                'From: a@x.test',
                'Subject: Scan',
                'MIME-Version: 1.0',
                'Content-Type: image/png; name="scan.png"',
                'Content-Transfer-Encoding: base64',
                '',
                'iVBORw0KGgoAAAANSUhEUg==',
                '',
            ]),
        ]]);

        $this->assertSame('', $this->service($reader)->fetch('m600@example.test')->messages[0]->preview);
    }

    public function test_one_bad_byte_costs_a_character_and_not_the_message(): void
    {
        /*
         * A body labelled UTF-8 that is not quite UTF-8 -- a mislabelled
         * charset, a truncated multi-byte sequence at a line break.
         *
         * Every step of the preview is a `/u` regex, and those return NULL on
         * invalid input, so before `collapse()` scrubbed its input this
         * previewed as an empty string: the whole message lost to one byte,
         * silently, and looking exactly like an email with no body.
         */
        $reader = new FakeMailboxReader([[
            'subject' => 's', 'from' => 'a@x.test', 'udate' => 1,
            'raw' => $this->plain("Balance due: 95.00 \xC3\x28 EUR"),
        ]]);

        $preview = $this->service($reader)->fetch('m600@example.test')->messages[0]->preview;

        $this->assertStringContainsString('Balance due: 95.00', $preview);
        $this->assertStringContainsString('EUR', $preview);
        $this->assertTrue(mb_check_encoding($preview, 'UTF-8'), 'the preview is not valid UTF-8');

        // And no row of black diamonds where the bad byte was: a replacement
        // character is the scrub's artefact, not something the sender wrote.
        $this->assertStringNotContainsString("\u{FFFD}", $preview);
    }

    public function test_a_binary_body_cannot_render_as_text(): void
    {
        /*
         * The control that makes the "no PNG bytes" assertions above mean
         * something.
         *
         * A decoded image is mostly C0 control bytes with printable runs in
         * it -- `PNG`, `IHDR`, `IDAT`, `IEND` are all ASCII and all survive a
         * naive whitespace collapse. This asserts what happens if such a body
         * ever reaches the preview by any route: the control bytes go, and
         * nothing is rendered that reads as a message.
         */
        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==',
            true,
        );

        $reader = new FakeMailboxReader([[
            'subject' => 's', 'from' => 'a@x.test', 'udate' => 1, 'raw' => $this->plain((string) $png),
        ]]);

        $preview = $this->service($reader)->fetch('m600@example.test')->messages[0]->preview;

        $this->assertTrue(mb_check_encoding($preview, 'UTF-8'));
        $this->assertSame(0, preg_match('/[\\x00-\\x08\\x0E-\\x1F]/', $preview), 'control bytes reached the preview');
        $this->assertStringNotContainsString("\u{FFFD}", $preview);
    }

    // ---- the preview ---------------------------------------------------------

    public function test_adjacent_blocks_do_not_run_together(): void
    {
        $reader = new FakeMailboxReader([
            ['subject' => 's', 'from' => 'a@x.test', 'udate' => 1, 'raw' => $this->html('<td>Account</td><td>M600</td>')],
        ]);

        $this->assertSame(
            'Account M600',
            $this->service($reader)->fetch('m600@example.test')->messages[0]->preview,
        );
    }

    public function test_entities_are_decoded_and_whitespace_collapsed_in_html(): void
    {
        $reader = new FakeMailboxReader([
            ['subject' => 's', 'from' => 'a@x.test', 'udate' => 1,
                'raw' => $this->html("Ben &amp; Jerry&#39;s\n\n\t   bill   is&nbsp;due")],
        ]);

        $this->assertSame(
            "Ben & Jerry's bill is due",
            $this->service($reader)->fetch('m600@example.test')->messages[0]->preview,
        );
    }

    public function test_plain_text_is_not_interpreted_as_html(): void
    {
        /*
         * A plain-text message means its characters literally. Running it
         * through the HTML pass would strip `<one>` as a tag and turn `&amp;`
         * into `&`, quietly rewriting what the sender wrote -- so the two
         * bodies take deliberately different routes.
         */
        $reader = new FakeMailboxReader([
            ['subject' => 's', 'from' => 'a@x.test', 'udate' => 1,
                'raw' => $this->plain('Pick <one> of these: a &amp; b')],
        ]);

        $this->assertSame(
            'Pick <one> of these: a &amp; b',
            $this->service($reader)->fetch('m600@example.test')->messages[0]->preview,
        );
    }

    public function test_a_long_body_is_capped_and_marked_as_continuing(): void
    {
        $reader = new FakeMailboxReader([
            ['subject' => 's', 'from' => 'a@x.test', 'udate' => 1, 'raw' => $this->plain(str_repeat('a', 900))],
        ]);

        $preview = $this->service($reader)->fetch('m600@example.test')->messages[0]->preview;

        $this->assertSame(RecentMailboxMessagesService::PREVIEW_LENGTH + 1, mb_strlen($preview));
        $this->assertStringEndsWith('…', $preview);
        $this->assertGreaterThanOrEqual(140, RecentMailboxMessagesService::PREVIEW_LENGTH);
        $this->assertLessThanOrEqual(200, RecentMailboxMessagesService::PREVIEW_LENGTH);
    }

    public function test_a_long_html_body_is_capped_too(): void
    {
        // The cap is on the READABLE text, not on the markup: an HTML body is
        // mostly tags, so capping before stripping would cut a 900-character
        // message down to nothing in particular.
        $reader = new FakeMailboxReader([
            ['subject' => 's', 'from' => 'a@x.test', 'udate' => 1,
                'raw' => $this->html('<p>'.str_repeat('b', 900).'</p>')],
        ]);

        $preview = $this->service($reader)->fetch('m600@example.test')->messages[0]->preview;

        $this->assertSame(RecentMailboxMessagesService::PREVIEW_LENGTH + 1, mb_strlen($preview));
        $this->assertStringEndsWith('…', $preview);
    }

    public function test_a_short_body_is_not_marked_as_continuing(): void
    {
        // The control for the case above. A rule that always appended the
        // ellipsis would pass that test and lie on every short message.
        $reader = new FakeMailboxReader([
            ['subject' => 's', 'from' => 'a@x.test', 'udate' => 1, 'raw' => $this->plain('Short.')],
        ]);

        $this->assertSame(
            'Short.',
            $this->service($reader)->fetch('m600@example.test')->messages[0]->preview,
        );
    }

    public function test_a_message_with_no_arrival_time_keeps_a_null(): void
    {
        // Rendered as a dash. The alternative is inventing "now" for a message
        // that may be weeks old.
        $reader = new FakeMailboxReader([
            ['subject' => 's', 'from' => 'a@x.test', 'udate' => null, 'raw' => $this->plain('b')],
        ]);

        $this->assertNull($this->service($reader)->fetch('m600@example.test')->messages[0]->receivedAt);
    }

    // ---- reading is not consuming ---------------------------------------------

    public function test_nothing_in_the_flow_marks_a_message_read(): void
    {
        $reader = new FakeMailboxReader([['subject' => 's', 'from' => 'a@x.test', 'udate' => 1, 'raw' => $this->plain('b')]]);

        $this->service($reader)->fetch('m600@example.test');

        /*
         * Messages are read whole through `fetchRawMessage()`, which peeks --
         * and NOT through `fetchSmartBody()`, which both guesses at the body
         * by position and (until the decodePart fix) marked the message read.
         * A colleague running a lookup must not silently mark somebody else's
         * unread mail as read.
         */
        $this->assertContains('fetchRawMessage', $reader->calls);
        $this->assertNotContains('fetchSmartBody', $reader->calls, 'the preview must not use the positional reader');

        $source = (string) file_get_contents(
            base_path('app/Modules/StarlinkHelper/Services/RecentMailboxMessagesService.php'),
        );
        foreach (['imap_setflag_full', 'imap_clearflag_full', 'imap_delete', 'imap_'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $source, 'the service must go through MailboxReaderContract');
        }
    }

    // ---- the reply has to fit in a Telegram message ---------------------------

    public function test_the_worst_possible_reply_still_fits_in_one_telegram_message(): void
    {
        /*
         * The preview was capped and the SUBJECT was not.
         *
         * Nothing in SMTP bounds a subject line, so five messages carrying
         * four-thousand-character subjects would build a reply past Telegram's
         * 4,096 limit -- and Telegram does not truncate, it REFUSES. `/emails`
         * would answer nothing at all, on exactly the one mailbox that has the
         * problem, and read as the bot being down.
         *
         * Every character here is a backtick because `escape()` doubles it.
         * That is not a message anybody will send; it is the ceiling, and the
         * ceiling is what a bound has to survive.
         */
        $worst = str_repeat('`', 4000);

        $messages = [];
        foreach (range(1, RecentMailboxMessagesService::MESSAGE_LIMIT) as $ignored) {
            $messages[] = new MailboxMessageSummary(
                receivedAt: 1_758_290_400,
                subject: $worst,
                // Already at the service's cap, ellipsis included.
                preview: str_repeat('`', RecentMailboxMessagesService::PREVIEW_LENGTH).'…',
            );
        }

        $formatted = (new TelegramMessageFormatter)->recentMessages(
            // A valid address may be 254 characters, and this one is all
            // underscores, which escape() doubles as well.
            str_repeat('_', 254).'@example.test',
            new RecentMessagesResult(status: RecentMessagesResult::STATUS_OK, messages: $messages),
        );

        $this->assertLessThanOrEqual(
            TelegramMessageFormatter::TELEGRAM_MESSAGE_LIMIT,
            mb_strlen($formatted),
            'the worst-case reply would be refused by Telegram',
        );

        // Headroom, not a near miss. Asserted so that raising MESSAGE_LIMIT or
        // either field bound has to come back through this test rather than
        // quietly spending the margin.
        $this->assertLessThanOrEqual(3900, mb_strlen($formatted));

        // Bytes too: the limit is counted in characters, but a reply that is
        // fine on one count and enormous on the other is worth knowing about.
        $this->assertLessThanOrEqual(4096, strlen($formatted));
    }

    public function test_a_long_subject_is_bounded_and_marked(): void
    {
        $formatted = (new TelegramMessageFormatter)->recentMessages('m600@example.test', new RecentMessagesResult(
            status: RecentMessagesResult::STATUS_OK,
            messages: [new MailboxMessageSummary(
                receivedAt: 1_758_290_400,
                subject: str_repeat('S', 500),
                preview: 'body',
            )],
        ));

        $this->assertStringContainsString(str_repeat('S', TelegramMessageFormatter::SUBJECT_LENGTH).'…', $formatted);
        $this->assertStringNotContainsString(str_repeat('S', TelegramMessageFormatter::SUBJECT_LENGTH + 1), $formatted);

        // Within the range the bound is allowed to take, so shrinking it to
        // something useless is a deliberate act.
        $this->assertGreaterThanOrEqual(120, TelegramMessageFormatter::SUBJECT_LENGTH);
        $this->assertLessThanOrEqual(160, TelegramMessageFormatter::SUBJECT_LENGTH);
    }

    public function test_an_ordinary_subject_is_not_marked_as_truncated(): void
    {
        // The control. A bound that always appended the ellipsis would satisfy
        // the case above while lying about every normal subject.
        $formatted = (new TelegramMessageFormatter)->recentMessages('m600@example.test', new RecentMessagesResult(
            status: RecentMessagesResult::STATUS_OK,
            messages: [new MailboxMessageSummary(
                receivedAt: 1_758_290_400,
                subject: 'Your September statement is ready',
                preview: 'body',
            )],
        ));

        $this->assertStringContainsString('*Your September statement is ready*', $formatted);
    }

    public function test_the_stored_subject_is_not_mutated_by_display(): void
    {
        // The bound is presentation. The summary keeps what the server sent,
        // so a future consumer is not handed a silently shortened header.
        $summary = new MailboxMessageSummary(receivedAt: 1, subject: str_repeat('S', 500), preview: '');

        (new TelegramMessageFormatter)->recentMessages('m600@example.test', new RecentMessagesResult(
            status: RecentMessagesResult::STATUS_OK,
            messages: [$summary],
        ));

        $this->assertSame(500, mb_strlen($summary->subject));
    }

    // ---- the command ----------------------------------------------------------

    public function test_the_command_returns_the_messages_to_an_authorized_user(): void
    {
        User::factory()->create(['is_admin' => true, 'telegram_chat_id' => '777']);

        $sent = [];
        $this->app->instance(TelegramClient::class, $this->recordingClient($sent));

        $this->app->instance(RecentMailboxMessagesService::class, $this->serviceReturning(
            new RecentMessagesResult(
                status: RecentMessagesResult::STATUS_OK,
                messages: [
                    new MailboxMessageSummary(
                        receivedAt: 1_758_000_000,
                        subject: 'Starlink invoice',
                        preview: 'Your September invoice is ready.',
                    ),
                ],
            ),
        ));

        $this->postUpdate(777, '/emails m600')->assertOk();

        $reply = end($sent);
        $this->assertStringContainsString('Starlink invoice', $reply);
        $this->assertStringContainsString('Your September invoice is ready.', $reply);
        $this->assertStringContainsString('foo600@example.test', $reply);
    }

    public function test_the_alias_works_the_same_way(): void
    {
        User::factory()->create(['is_admin' => true, 'telegram_chat_id' => '778']);

        $sent = [];
        $this->app->instance(TelegramClient::class, $this->recordingClient($sent));
        $this->app->instance(RecentMailboxMessagesService::class, $this->serviceReturning(
            new RecentMessagesResult(status: RecentMessagesResult::STATUS_EMPTY),
        ));

        $this->postUpdate(778, '/messages m600')->assertOk();

        $this->assertStringContainsString('صندوق الوارد فارغ', end($sent));
    }

    public function test_a_full_email_address_is_accepted(): void
    {
        User::factory()->create(['is_admin' => true, 'telegram_chat_id' => '779']);

        $sent = [];
        $this->app->instance(TelegramClient::class, $this->recordingClient($sent));

        $service = Mockery::mock(RecentMailboxMessagesService::class);
        $service->shouldReceive('fetch')->once()->with('someone@example.test')
            ->andReturn(new RecentMessagesResult(status: RecentMessagesResult::STATUS_EMPTY));
        $this->app->instance(RecentMailboxMessagesService::class, $service);

        $this->postUpdate(779, '/emails someone@example.test')->assertOk();
    }

    public function test_an_unauthorized_account_never_opens_the_mailbox(): void
    {
        /*
         * The control that matters. `allowed_aliases` grants this user one
         * mailbox and they ask for another: the refusal has to come BEFORE any
         * IMAP login, or a person outside the allow-list learns which mailboxes
         * exist from how long the refusal takes.
         */
        $user = User::factory()->create([
            'is_admin' => false,
            'telegram_chat_id' => '780',
            'allowed_aliases' => ['mine600@example.test'],
        ]);

        $sent = [];
        $this->app->instance(TelegramClient::class, $this->recordingClient($sent));

        $service = Mockery::mock(RecentMailboxMessagesService::class);
        $service->shouldNotReceive('fetch');
        $this->app->instance(RecentMailboxMessagesService::class, $service);

        $this->postUpdate(780, '/emails m600')->assertOk();

        $this->assertStringContainsString('غير مضاف ضمن صلاحياتك', end($sent));
        $this->assertDatabaseHas('code_request_logs', [
            'user_id' => $user->id,
            'email' => 'foo600@example.test',
            'success' => false,
            'status' => 'forbidden_account',
        ]);
    }

    public function test_the_same_user_can_still_read_their_own_mailbox(): void
    {
        // The other half of the test above: a refusal that refused everything
        // would satisfy it while breaking the feature.
        User::factory()->create([
            'is_admin' => false,
            'telegram_chat_id' => '781',
            'allowed_aliases' => ['foo600@example.test'],
        ]);

        $sent = [];
        $this->app->instance(TelegramClient::class, $this->recordingClient($sent));
        $this->app->instance(RecentMailboxMessagesService::class, $this->serviceReturning(
            new RecentMessagesResult(status: RecentMessagesResult::STATUS_EMPTY),
        ));

        $this->postUpdate(781, '/emails m600')->assertOk();

        $this->assertStringNotContainsString('غير مضاف ضمن صلاحياتك', end($sent));
    }

    public function test_an_unknown_chat_is_refused_before_anything_else(): void
    {
        $sent = [];
        $this->app->instance(TelegramClient::class, $this->recordingClient($sent));

        $service = Mockery::mock(RecentMailboxMessagesService::class);
        $service->shouldNotReceive('fetch');
        $this->app->instance(RecentMailboxMessagesService::class, $service);

        $this->postUpdate(99123, '/emails m600')->assertOk();

        $this->assertStringContainsString('غير مصرح', end($sent));
        $this->assertDatabaseCount('code_request_logs', 0);
    }

    public function test_the_command_with_no_account_asks_for_one(): void
    {
        User::factory()->create(['is_admin' => true, 'telegram_chat_id' => '782']);

        $sent = [];
        $this->app->instance(TelegramClient::class, $this->recordingClient($sent));

        $service = Mockery::mock(RecentMailboxMessagesService::class);
        $service->shouldNotReceive('fetch');
        $this->app->instance(RecentMailboxMessagesService::class, $service);

        $this->postUpdate(782, '/emails')->assertOk();

        // It asks for the device number (2026-10-15). Until then it answered
        // «صيغة غير مقبولة», which is what the slash menu — it sends the
        // command alone — got every time. The two-step flow is
        // MailBotEmailsPromptTest's.
        $this->assertSame(app(TelegramMessageFormatter::class)->askAccountForMessages(), end($sent));
        $this->assertStringNotContainsString('صيغة غير مقبولة', end($sent));
        $this->assertDatabaseCount('code_request_logs', 0);
    }

    public function test_the_command_never_reaches_the_code_path(): void
    {
        // Ordering: without the command branch, "/emails m600" is sanitized
        // into an alias and looked up as a mailbox called "emailsm600".
        User::factory()->create(['is_admin' => true, 'telegram_chat_id' => '783']);

        $sent = [];
        $this->app->instance(TelegramClient::class, $this->recordingClient($sent));

        $mail = Mockery::mock(MailCodeService::class);
        $mail->shouldNotReceive('fetchLatest');
        $this->app->instance(MailCodeService::class, $mail);

        $this->app->instance(RecentMailboxMessagesService::class, $this->serviceReturning(
            new RecentMessagesResult(status: RecentMessagesResult::STATUS_EMPTY),
        ));

        $this->postUpdate(783, '/emails m600')->assertOk();
    }

    public function test_an_ordinary_alias_still_fetches_a_code(): void
    {
        // The control for the ordering test: a dispatch that swallowed every
        // message would pass it.
        User::factory()->create(['is_admin' => true, 'telegram_chat_id' => '784']);

        $sent = [];
        $this->app->instance(TelegramClient::class, $this->recordingClient($sent));

        $mail = Mockery::mock(MailCodeService::class);
        $mail->shouldReceive('fetchLatest')->once()->with('foo600@example.test', null)
            ->andReturn(new CodeResult(
                status: CodeResult::STATUS_FOUND,
                code: '123456',
            ));
        $this->app->instance(MailCodeService::class, $mail);

        $this->postUpdate(784, 'm600')->assertOk();
    }

    public function test_the_help_text_documents_the_command(): void
    {
        User::factory()->create(['is_admin' => true, 'telegram_chat_id' => '785']);

        $sent = [];
        $this->app->instance(TelegramClient::class, $this->recordingClient($sent));

        $this->postUpdate(785, '/help')->assertOk();

        $this->assertStringContainsString('/emails', end($sent));
    }

    // ---- helpers ---------------------------------------------------------------

    private function serviceReturning(RecentMessagesResult $result): RecentMailboxMessagesService
    {
        $service = Mockery::mock(RecentMailboxMessagesService::class);
        $service->shouldReceive('fetch')->andReturn($result);

        /** @var RecentMailboxMessagesService $service */
        return $service;
    }

    /**
     * @param  list<string>  $sent
     */
    private function recordingClient(array &$sent): TelegramClient
    {
        $client = Mockery::mock(TelegramClient::class);
        $client->shouldReceive('sendMessage')->andReturnUsing(
            static function ($chatId, $text) use (&$sent): bool {
                $sent[] = (string) $text;

                return true;
            },
        );

        /** @var TelegramClient $client */
        return $client;
    }

    private function postUpdate(int $chatId, string $text): TestResponse
    {
        return $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => 'test-webhook-secret'])
            ->postJson('/api/starlink/telegram/webhook', [
                'update_id' => 1,
                'message' => [
                    'message_id' => 1,
                    'date' => time(),
                    'chat' => ['id' => $chatId, 'type' => 'private'],
                    'from' => ['id' => $chatId, 'is_bot' => false, 'first_name' => 'T'],
                    'text' => $text,
                ],
            ]);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}
