<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Services;

use App\Modules\StarlinkHelper\Mailbox\Contracts\MailboxReaderContract;
use App\Modules\StarlinkHelper\Mailbox\MimeMessage;
use App\Modules\StarlinkHelper\Services\DTO\MailboxMessageSummary;
use App\Modules\StarlinkHelper\Services\DTO\RecentMessagesResult;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The newest few messages in a mailbox, summarised for a person.
 *
 * ## Why this is not part of MailCodeService
 *
 * That service answers one question — "is there a verification code here" —
 * and everything about it is shaped by the answer being six digits: it stops
 * at the first match, it only opens a body when
 * {@see VerificationCodeExtractor} says the header looks like Starlink, and
 * the headers it collects along the way exist to explain a MISS.
 *
 * This answers "what has arrived", which is a different question with a
 * different shape: every message counts, no message is filtered by sender,
 * and the body is opened for all of them. Bolting it onto the code path
 * would mean either the code flow starts reading bodies it does not need, or
 * this one inherits a sender filter that would hide exactly the message
 * somebody is asking about.
 *
 * The extractor is not touched. It classifies Starlink verification mail and
 * has no opinion about anything else; teaching it to summarise arbitrary mail
 * would put two unrelated jobs behind one class that several flows depend on.
 *
 * ## The body is chosen by content type, never by position
 *
 * Messages are read whole through `fetchRawMessage()` and walked by
 * {@see MimeMessage}. The obvious alternative, `fetchSmartBody()`, takes the
 * LAST top-level part -- and for the shape a branded transactional email
 * actually has:
 *
 *     multipart/related
 *       |- multipart/alternative
 *       |    |- text/plain
 *       |    `- text/html        <- the body
 *       `- image/png             <- the last top-level part
 *
 * that is the logo. A preview built from it is a base64-decoded PNG rendered
 * as text. This is not a hypothetical: it is the defect that broke the
 * password-reset flow, and it is the reason `MimeMessage` exists at all.
 *
 * ## Reading is not consuming
 *
 * `fetchRawMessage()` peeks. A mailbox this tool reads must look, afterwards,
 * exactly as the person who owns it left it -- the alternative is a bot that
 * silently marks somebody's unread mail read every time a colleague runs a
 * lookup.
 *
 * ## It knows nothing about authorization
 *
 * Same division as MailCodeService: this opens a mailbox it is told to open.
 * Whether the requester may see it is decided BEFORE the call, and the
 * caller is responsible for never reaching this class otherwise.
 */
class RecentMailboxMessagesService
{
    /**
     * How many messages a request returns.
     *
     * Five is the whole answer to "did it arrive", it fits one Telegram
     * message beside five previews, and it bounds the work: each message
     * costs a body fetch, so this number is also the number of round trips.
     */
    public const MESSAGE_LIMIT = 5;

    /**
     * Preview length, in characters.
     *
     * Long enough to carry the opening sentence of a real notification and
     * short enough that five of them plus subjects and dates stay inside
     * Telegram's 4,096-character message limit with room to spare.
     */
    public const PREVIEW_LENGTH = 200;

    /** @param  array<string, mixed>  $imapConfig */
    public function __construct(
        private readonly array $imapConfig,
        private readonly Container $container,
    ) {}

    public function fetch(string $email, int $limit = self::MESSAGE_LIMIT): RecentMessagesResult
    {
        $limit = max(1, min($limit, self::MESSAGE_LIMIT));

        /** @var MailboxReaderContract $reader */
        $reader = $this->container->makeWith(MailboxReaderContract::class, [
            'host' => (string) $this->imapConfig['host'],
            'port' => (int) $this->imapConfig['port'],
            'encryption' => (string) $this->imapConfig['encryption'],
            'mailbox' => (string) $this->imapConfig['mailbox'],
            'openTimeout' => (int) $this->imapConfig['open_timeout'],
            'readTimeout' => (int) $this->imapConfig['read_timeout'],
        ]);

        try {
            if (! $reader->open($email, (string) $this->imapConfig['fixed_password'])) {
                Log::warning('starlink.imap.auth_error', [
                    'email' => $email,
                    'detail' => mb_substr(preg_replace('/\s+/', ' ', $reader->lastError()) ?? '', 0, 200),
                ]);

                return new RecentMessagesResult(
                    status: RecentMessagesResult::STATUS_AUTH_ERROR,
                    internalError: $reader->lastError(),
                );
            }

            if ($reader->numMessages() === 0) {
                return new RecentMessagesResult(status: RecentMessagesResult::STATUS_EMPTY);
            }

            $messages = [];
            foreach ($reader->fetchRecent($limit) as $header) {
                $messages[] = new MailboxMessageSummary(
                    receivedAt: $header->udate,
                    subject: $this->collapse($header->subject),
                    preview: $this->preview(MimeMessage::parse($reader->fetchRawMessage($header->msgNum))),
                );
            }

            // `numMessages()` said there were some and `fetchRecent()` returned
            // none: the folder emptied between the two calls, or the server
            // disagreed with itself. Either way there is nothing to show, and
            // "empty" is the honest word for it.
            if ($messages === []) {
                return new RecentMessagesResult(status: RecentMessagesResult::STATUS_EMPTY);
            }

            return new RecentMessagesResult(
                status: RecentMessagesResult::STATUS_OK,
                messages: $messages,
            );
        } catch (Throwable $e) {
            // The message, never the mail. This log is read by people who are
            // not the mailbox owner.
            Log::error('starlink.imap.service_error', [
                'email' => $email,
                'message' => $e->getMessage(),
            ]);

            return new RecentMessagesResult(
                status: RecentMessagesResult::STATUS_SERVICE_ERROR,
                internalError: $e->getMessage(),
            );
        } finally {
            $reader->close();
        }
    }

    /**
     * The readable body of a message, as bounded plain text.
     *
     * `text/plain` first, because it IS the readable body -- the sender wrote
     * it for exactly this purpose and nothing has to be un-marked-up to get at
     * it. `text/html` only when there is no plain part, which is common enough
     * in modern transactional mail to be worth the stripping.
     *
     * Neither, and the preview is empty: the message is a bare attachment, or
     * a shape we cannot read. An empty preview renders as no preview line at
     * all, and the subject and date still identify the message.
     *
     * {@see MimeMessage} has already skipped anything marked
     * `Content-Disposition: attachment`, so an attached .txt or .html is a
     * document the sender chose to send and never becomes the body.
     */
    private function preview(MimeMessage $message): string
    {
        $text = $message->text();
        if ($text !== null && trim($text) !== '') {
            return $this->fromPlainText($text);
        }

        $html = $message->html();
        if ($html !== null && trim($html) !== '') {
            return $this->fromHtml($html);
        }

        return '';
    }

    /**
     * A `text/plain` body.
     *
     * Whitespace collapsed and capped, and nothing else. It is deliberately
     * NOT run through the HTML pass below: a plain-text message saying
     * `use <one> of these` or `a &amp; b` means those characters literally,
     * and interpreting them would quietly rewrite what the sender wrote.
     */
    private function fromPlainText(string $body): string
    {
        return $this->cap($this->collapse($body));
    }

    /**
     * A `text/html` body, reduced to readable text.
     *
     * Order matters and each step is here because the one before it creates
     * the problem the next one solves:
     *
     *  1. `<style>`/`<script>` blocks go WHOLE. Stripping tags alone would
     *     leave a CSS rule set as the preview of every HTML newsletter --
     *     technically text, and completely useless.
     *  2. Block-level tags become a space, so `<td>A</td><td>B</td>` reads as
     *     `A B` rather than `AB`.
     *  3. Remaining tags go.
     *  4. Entities are decoded -- AFTER tag stripping, never before: decoding
     *     first turns `&lt;script&gt;` into a tag this function would then
     *     strip, which is a way of processing text that only ever surprises.
     *  5. Whitespace collapses. HTML mail is mostly indentation, and a
     *     preview of forty spaces is not a preview.
     */
    private function fromHtml(string $body): string
    {
        $text = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $body) ?? $body;
        $text = preg_replace('#<(br|/p|/div|/tr|/td|/li|/h[1-6])\b[^>]*>#i', ' ', $text) ?? $text;
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return $this->cap($this->collapse($text));
    }

    private function cap(string $text): string
    {
        if (mb_strlen($text) <= self::PREVIEW_LENGTH) {
            return $text;
        }

        // The ellipsis says the message continues. Without it a truncated
        // sentence reads as the whole of a very strange email.
        return rtrim(mb_substr($text, 0, self::PREVIEW_LENGTH)).'…';
    }

    /**
     * One line, single-spaced, and valid UTF-8.
     *
     * Three things happen here and the order is load-bearing.
     *
     * `mb_scrub` first, because everything after it is a `/u` regex: on
     * invalid UTF-8 those return null, and the `?? ''` fallback below would
     * throw the whole preview away. That was the behaviour before this was
     * written down -- a body with one bad byte silently previewed as nothing,
     * which happened to be safe and was nobody's decision.
     *
     * Then control characters and the replacement character produced by the
     * scrub. A decoded image or PDF reaching this point is mostly C0 bytes
     * with the odd printable run (`PNG`, `IHDR`, `%PDF-1.4`), and neither the
     * bytes nor a row of black diamonds belongs in a chat. A real message that
     * carries one bad byte loses a character rather than the message.
     *
     * Then whitespace. `\s` alone leaves the non-breaking space HTML mail is
     * full of, which survives every collapse and renders as a run of gaps.
     */
    private function collapse(string $value): string
    {
        $value = mb_scrub($value, 'UTF-8');
        $value = preg_replace('/[\x{0000}-\x{0008}\x{000B}\x{000C}\x{000E}-\x{001F}\x{007F}-\x{009F}\x{FFFD}]+/u', ' ', $value) ?? '';

        return trim(preg_replace('/[\s\x{00A0}\x{200B}-\x{200D}\x{FEFF}]+/u', ' ', $value) ?? '');
    }
}
