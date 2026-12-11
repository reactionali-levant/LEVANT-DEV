<?php

declare(strict_types=1);

namespace Tests\Feature\Starlink;

use App\Modules\StarlinkHelper\Mailbox\Contracts\MailboxReaderContract;
use App\Modules\StarlinkHelper\Services\DTO\CodeResult;
use App\Modules\StarlinkHelper\Services\MailCodeService;
use App\Modules\StarlinkHelper\Services\VerificationCodeExtractor;
use Tests\Support\Mailbox\FakeMailboxReader;
use Tests\TestCase;

/**
 * Two things the reset fix must not have disturbed: the verification-code flow,
 * and the mailbox's own read state.
 */
final class MailboxReadLifecycleTest extends TestCase
{
    private function codeService(FakeMailboxReader $reader): MailCodeService
    {
        $this->app->bind(MailboxReaderContract::class, static fn (): MailboxReaderContract => $reader);

        return new MailCodeService(
            [
                'host' => 'imap.test', 'port' => 993, 'encryption' => 'ssl',
                'mailbox' => 'INBOX', 'fixed_password' => 'x',
                'open_timeout' => 5, 'read_timeout' => 5, 'scan_recent_count' => 5,
            ],
            new VerificationCodeExtractor([
                'sender_keywords'  => ['starlink'],
                'subject_keywords' => ['starlink', 'verification'],
                'code_pattern'     => '/\b(\d{6})\b/',
            ]),
            $this->app,
        );
    }

    public function test_the_verification_code_flow_is_untouched(): void
    {
        /*
         * The code path still reads bodies through `fetchSmartBody()`. It was
         * never broken, and the two flows were deliberately not merged: a
         * six-digit run of digits survives a mangled body and a mangled
         * transfer encoding, and a seventy-character URL survives neither.
         * Same plumbing, very different tolerance.
         */
        $reader = new FakeMailboxReader([
            ['subject' => 'Your Starlink verification code', 'from' => 'no-reply@starlink.com',
                'udate' => time(), 'raw' => 'Your code is 481902 and expires soon.'],
        ]);

        $result = $this->codeService($reader)->fetchLatest('m600@example.test');

        $this->assertSame(CodeResult::STATUS_FOUND, $result->status);
        $this->assertSame('481902', $result->code);

        $this->assertContains('fetchSmartBody', $reader->calls);
        $this->assertNotContains('fetchRawMessage', $reader->calls, 'the code flow must not have changed readers');
    }

    public function test_the_raw_fetch_peeks_rather_than_marking_the_message_read(): void
    {
        /*
         * Asserted on the source, because `ext-imap` is not loaded in this
         * test environment and this line cannot be executed here — the same
         * reason the whole reset body path had no coverage before.
         *
         * `imap_body()` without FT_PEEK sets \Seen as a side effect of
         * reading. That is why the owner's mailbox showed reset emails our
         * system had opened, while the operator was told none had arrived.
         * Reading is not consuming.
         */
        $source = (string) file_get_contents(
            base_path('app/Modules/StarlinkHelper/Mailbox/Native/NativeImapMailboxReader.php'),
        );

        $start = mb_strpos($source, 'public function fetchRawMessage(');
        $this->assertIsInt($start, 'fetchRawMessage is missing from the native reader');

        $end = mb_strpos($source, 'public function lastError(', $start);
        $this->assertIsInt($end);

        $body = mb_substr($source, $start, $end - $start);

        $this->assertStringContainsString('imap_body($this->handle, $msgNum, FT_PEEK)', $body);

        // And it must not reach for the flag API on the way past.
        foreach (['imap_setflag_full', 'imap_clearflag_full', 'imap_delete'] as $mutation) {
            $this->assertStringNotContainsString($mutation, $source);
        }
    }

    public function test_every_body_read_peeks(): void
    {
        /*
         * The general form of the case above, added after the specific one
         * turned out not to be enough.
         *
         * `fetchRawMessage()` was fixed in isolation and `decodePart()` --
         * which is the read `fetchSmartBody()` performs, and therefore the
         * read the verification-code scanner performs on every message it
         * looks at -- was left calling `imap_fetchbody()` with no FT_PEEK. So
         * the tool went on marking mail read in a mailbox the owner also opens
         * by hand, for every message it REJECTED as well as the one it wanted.
         *
         * It survived because nothing about the feature looks wrong when it
         * happens: the code is still found and returned. Only the mailbox
         * shows it.
         *
         * Asserted over EVERY body read in the file rather than over the two
         * that exist today, so a third read path cannot be added without
         * either carrying the flag or failing here. `ext-imap` is not loaded
         * in this environment, which is why this is a source assertion.
         */
        $source = (string) file_get_contents(
            base_path('app/Modules/StarlinkHelper/Mailbox/Native/NativeImapMailboxReader.php'),
        );

        $reads = [];
        preg_match_all('/@?imap_(?:body|fetchbody)\\s*\\([^;]*\\)/', $source, $reads);

        $this->assertNotEmpty($reads[0], 'the native reader no longer reads a body at all');

        foreach ($reads[0] as $call) {
            $this->assertStringContainsString(
                'FT_PEEK',
                $call,
                "a body read without FT_PEEK marks the message \\Seen: {$call}",
            );
        }

        // Two today: imap_body in fetchRawMessage, imap_fetchbody in
        // decodePart. Pinned so ADDING a read is a deliberate act that comes
        // through this test, rather than something the loop above silently
        // absorbs.
        $this->assertCount(2, $reads[0]);
    }

    public function test_nothing_in_the_reset_flow_records_what_it_has_already_seen(): void
    {
        /*
         * The failure mode that turns a bad parse into a permanent timeout:
         * remember the message, fail to read it, skip it forever after. The
         * scan is stateless on purpose — every attempt re-evaluates every
         * candidate.
         */
        $source = (string) file_get_contents(
            base_path('app/Modules/StarlinkHelper/Services/PasswordResetMailService.php'),
        );

        // Storage of any kind, plus the flag API. Prose is deliberately not
        // matched — the word "consumed" appears in this file's own comments.
        foreach (['Cache::', 'DB::', 'Session::', 'imap_setflag_full', 'markSeen('] as $needle) {
            $this->assertStringNotContainsString($needle, $source);
        }
    }
}
