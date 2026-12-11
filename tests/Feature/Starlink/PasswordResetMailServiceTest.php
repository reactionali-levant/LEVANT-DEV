<?php

declare(strict_types=1);

namespace Tests\Feature\Starlink;

use App\Modules\StarlinkHelper\Mailbox\Contracts\MailboxReaderContract;
use App\Modules\StarlinkHelper\Services\DTO\ResetLinkResult;
use App\Modules\StarlinkHelper\Services\PasswordResetMailService;
use App\Modules\StarlinkHelper\Services\ResetLinkExtractor;
use App\Modules\StarlinkHelper\Services\ResetLinkRoute;
use Tests\Support\Mailbox\FakeMailboxReader;
use Tests\TestCase;

/**
 * The scan itself: which message is chosen, how old it is allowed to be, and
 * what happens to a message whose body will not parse.
 *
 * Runs against whole raw messages through an in-memory mailbox, so it works on
 * a host without `ext-imap` — which is what this repository's test environment
 * is, and part of why this path had no coverage before.
 */
final class PasswordResetMailServiceTest extends TestCase
{
    private const TOKEN = '9f2c1e5a-7b44-4d31-9c0e-2ab8f6d31e07';

    private function fixture(string $name): string
    {
        return (string) file_get_contents(base_path('tests/Fixtures/mailbox/'.$name));
    }

    /** A minimal reset message carrying the token given. */
    private function resetMessage(string $token): string
    {
        return implode("\r\n", [
            'From: Starlink <no-reply@starlink.com>',
            'Subject: Starlink Password Reset',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset="UTF-8"',
            '',
            'https://www.starlink.com/auth/set-password?code='.$token,
            '',
        ]);
    }

    private function service(FakeMailboxReader $reader): PasswordResetMailService
    {
        $this->app->bind(MailboxReaderContract::class, static fn (): MailboxReaderContract => $reader);

        return new PasswordResetMailService(
            imapConfig: [
                'host' => 'imap.test', 'port' => 993, 'encryption' => 'ssl',
                'mailbox' => 'INBOX', 'fixed_password' => 'x',
                'open_timeout' => 5, 'read_timeout' => 5, 'scan_recent_count' => 5,
            ],
            resetConfig: [
                'sender_keywords'  => ['starlink'],
                'subject_keywords' => ['reset', 'password'],
            ],
            extractor: new ResetLinkExtractor(
                hosts: ['starlink.com', 'www.starlink.com'],
                routes: ResetLinkRoute::defaults(),
            ),
            container: $this->app,
        );
    }

    // ---- the happy path, end to end from a raw message -----------------------

    public function test_the_production_message_shape_yields_the_link(): void
    {
        $reader = new FakeMailboxReader([
            ['subject' => 'Welcome to Starlink', 'from' => 'news@starlink.com', 'udate' => time() - 20, 'raw' => 'nothing here'],
            ['subject' => 'Starlink Password Reset', 'from' => 'no-reply@starlink.com', 'udate' => time() - 10,
                'raw' => $this->fixture('reset-related-inline-logo.eml')],
        ]);

        $result = $this->service($reader)->fetchLatest('m600@example.test');

        $this->assertSame(ResetLinkResult::STATUS_FOUND, $result->status);
        $this->assertSame(
            'https://www.starlink.com/auth/set-password?code='.self::TOKEN.'&lang=en',
            $result->link,
        );
        $this->assertSame(ResetLinkResult::REASON_FOUND, $result->reason);
    }

    public function test_the_body_is_read_whole_and_never_through_the_code_paths_reader(): void
    {
        /*
         * `fetchSmartBody()` is the method that picks the last top-level part
         * and so decoded a PNG for the production message. The code flow still
         * uses it and still works; the reset flow must not go near it.
         */
        $reader = new FakeMailboxReader([
            ['subject' => 'Starlink Password Reset', 'from' => 'no-reply@starlink.com', 'udate' => time(),
                'raw' => $this->fixture('reset-related-inline-logo.eml')],
        ]);

        $this->service($reader)->fetchLatest('m600@example.test');

        $this->assertContains('fetchRawMessage', $reader->calls);
        $this->assertNotContains('fetchSmartBody', $reader->calls);
    }

    // ---- freshness -----------------------------------------------------------

    public function test_a_reset_email_older_than_the_window_is_not_returned(): void
    {
        /*
         * There was no freshness rule at all: the scan returned the newest
         * reset email among the last five messages, whenever it had arrived.
         * A reset from last week would be handed over as the answer to a
         * request made today, and it would look completely normal.
         */
        $reader = new FakeMailboxReader([
            ['subject' => 'Starlink Password Reset', 'from' => 'no-reply@starlink.com',
                'udate' => time() - 86_400, 'raw' => $this->resetMessage('STALE-TOKEN')],
        ]);

        $result = $this->service($reader)->fetchLatest('m600@example.test', notBefore: time() - 900);

        $this->assertSame(ResetLinkResult::STATUS_NOT_FOUND, $result->status);
        $this->assertNull($result->link);
        $this->assertSame(ResetLinkResult::REASON_EMAIL_NOT_FOUND, $result->reason);
    }

    public function test_a_fresh_email_inside_the_window_is_returned(): void
    {
        // The control for the test above: a freshness rule that refuses
        // everything would pass that one and break the feature.
        $reader = new FakeMailboxReader([
            ['subject' => 'Starlink Password Reset', 'from' => 'no-reply@starlink.com',
                'udate' => time() - 30, 'raw' => $this->resetMessage('FRESH-TOKEN')],
        ]);

        $result = $this->service($reader)->fetchLatest('m600@example.test', notBefore: time() - 900);

        $this->assertSame(ResetLinkResult::STATUS_FOUND, $result->status);
        $this->assertStringContainsString('FRESH-TOKEN', (string) $result->link);
    }

    public function test_the_newest_matching_email_wins(): void
    {
        $reader = new FakeMailboxReader([
            ['subject' => 'Starlink Password Reset', 'from' => 'no-reply@starlink.com',
                'udate' => time() - 300, 'raw' => $this->resetMessage('OLDER-TOKEN')],
            ['subject' => 'Starlink Password Reset', 'from' => 'no-reply@starlink.com',
                'udate' => time() - 5, 'raw' => $this->resetMessage('NEWER-TOKEN')],
        ]);

        $result = $this->service($reader)->fetchLatest('m600@example.test', notBefore: time() - 900);

        $this->assertStringContainsString('NEWER-TOKEN', (string) $result->link);
        $this->assertStringNotContainsString('OLDER-TOKEN', (string) $result->link);
    }

    public function test_a_message_with_no_date_is_refused_while_a_window_is_in_force(): void
    {
        /*
         * Fails closed. An undated message cannot be shown to be this
         * request's, and handing over somebody's previous reset link is worse
         * than saying it has not arrived.
         */
        $reader = new FakeMailboxReader([
            ['subject' => 'Starlink Password Reset', 'from' => 'no-reply@starlink.com',
                'udate' => null, 'raw' => $this->resetMessage('UNDATED')],
        ]);

        $result = $this->service($reader)->fetchLatest('m600@example.test', notBefore: time() - 900);

        $this->assertSame(ResetLinkResult::STATUS_NOT_FOUND, $result->status);
    }

    public function test_no_window_means_no_date_filtering(): void
    {
        // Freshness is the caller's decision, and the Telegram/API callers that
        // do not pass one keep the old behaviour.
        $reader = new FakeMailboxReader([
            ['subject' => 'Starlink Password Reset', 'from' => 'no-reply@starlink.com',
                'udate' => null, 'raw' => $this->resetMessage('UNDATED')],
        ]);

        $result = $this->service($reader)->fetchLatest('m600@example.test');

        $this->assertSame(ResetLinkResult::STATUS_FOUND, $result->status);
    }

    // ---- the read/unread lifecycle ------------------------------------------

    public function test_a_message_that_failed_to_parse_is_still_offered_on_the_next_scan(): void
    {
        /*
         * The failure mode the owner asked about: find the message, mark it
         * consumed, fail to parse it, and then never look at it again — which
         * shows up as a timeout with the mail sitting read in the inbox.
         *
         * Nothing here marks a message consumed, so the same message is
         * re-evaluated on every scan. Two scans over one mailbox, the second
         * with a body that parses.
         */
        $unparseable = new FakeMailboxReader([
            ['subject' => 'Starlink Password Reset', 'from' => 'no-reply@starlink.com',
                'udate' => time(), 'raw' => $this->fixture('reset-no-text-part.eml')],
        ]);

        $first = $this->service($unparseable)->fetchLatest('m600@example.test');
        $this->assertSame(ResetLinkResult::STATUS_NOT_FOUND, $first->status);
        $this->assertSame(ResetLinkResult::REASON_BODY_UNREADABLE, $first->reason);

        // Same mailbox, same message, now readable — as if the earlier fetch
        // had been truncated. It must not have been skipped as already-seen.
        $parseable = new FakeMailboxReader([
            ['subject' => 'Starlink Password Reset', 'from' => 'no-reply@starlink.com',
                'udate' => time(), 'raw' => $this->resetMessage('RECOVERED')],
        ]);

        $second = $this->service($parseable)->fetchLatest('m600@example.test');
        $this->assertSame(ResetLinkResult::STATUS_FOUND, $second->status);
        $this->assertStringContainsString('RECOVERED', (string) $second->link);
    }

    public function test_the_scan_keeps_going_past_a_reset_email_that_carries_no_link(): void
    {
        // A "your password was changed" notice matches the subject keywords
        // and carries no reset link. It must not end the scan.
        $reader = new FakeMailboxReader([
            ['subject' => 'Starlink Password Reset', 'from' => 'no-reply@starlink.com',
                'udate' => time() - 60, 'raw' => $this->resetMessage('WANTED')],
            ['subject' => 'Your Starlink password was reset', 'from' => 'no-reply@starlink.com',
                'udate' => time() - 5, 'raw' => $this->fixture('reset-footer-links-only.eml')],
        ]);

        $result = $this->service($reader)->fetchLatest('m600@example.test', notBefore: time() - 900);

        $this->assertSame(ResetLinkResult::STATUS_FOUND, $result->status);
        $this->assertStringContainsString('WANTED', (string) $result->link);
    }

    // ---- reasons -------------------------------------------------------------

    public function test_no_matching_email_is_named_as_such(): void
    {
        $reader = new FakeMailboxReader([
            ['subject' => 'Your Starlink invoice', 'from' => 'billing@starlink.com', 'udate' => time(), 'raw' => 'x'],
        ]);

        $result = $this->service($reader)->fetchLatest('m600@example.test');

        $this->assertSame(ResetLinkResult::STATUS_NOT_FOUND, $result->status);
        $this->assertSame(ResetLinkResult::REASON_EMAIL_NOT_FOUND, $result->reason);
    }

    public function test_a_moved_reset_page_is_named_rather_than_reported_as_missing(): void
    {
        /*
         * The reason that makes the next occurrence of this outage a
         * five-minute diagnosis instead of a months-long one.
         */
        $reader = new FakeMailboxReader([
            ['subject' => 'Starlink Password Reset', 'from' => 'no-reply@starlink.com',
                'udate' => time(), 'raw' => $this->fixture('reset-wrong-path.eml')],
        ]);

        $result = $this->service($reader)->fetchLatest('m600@example.test');

        $this->assertSame(ResetLinkResult::STATUS_NOT_FOUND, $result->status);
        $this->assertSame(ResetLinkResult::REASON_PATH_NOT_ALLOWED, $result->reason);
        $this->assertContains('www.starlink.com/account/recover-password', $result->candidates);
    }

    public function test_a_phishing_link_in_the_mailbox_is_never_returned(): void
    {
        $reader = new FakeMailboxReader([
            ['subject' => 'Starlink Password Reset', 'from' => 'no-reply@starlink.com',
                'udate' => time(), 'raw' => $this->fixture('reset-lookalike-host.eml')],
        ]);

        $result = $this->service($reader)->fetchLatest('m600@example.test');

        $this->assertNull($result->link);
        $this->assertSame(ResetLinkResult::REASON_HOST_NOT_ALLOWED, $result->reason);
    }

    public function test_an_empty_mailbox_and_an_auth_failure_keep_their_statuses(): void
    {
        $this->assertSame(
            ResetLinkResult::STATUS_EMPTY,
            $this->service(new FakeMailboxReader([]))->fetchLatest('m600@example.test')->status,
        );

        $this->assertSame(
            ResetLinkResult::STATUS_AUTH_ERROR,
            $this->service(new FakeMailboxReader([], authSucceeds: false, error: 'AUTHENTICATIONFAILED'))
                ->fetchLatest('m600@example.test')->status,
        );
    }

    // ---- privacy -------------------------------------------------------------

    public function test_the_link_and_its_token_never_reach_the_scan_summary(): void
    {
        $reader = new FakeMailboxReader([
            ['subject' => 'Starlink Password Reset', 'from' => 'no-reply@starlink.com',
                'udate' => time(), 'raw' => $this->fixture('reset-related-inline-logo.eml')],
        ]);

        $result  = $this->service($reader)->fetchLatest('m600@example.test');
        $encoded = json_encode($result->scanned, JSON_THROW_ON_ERROR);

        $this->assertStringNotContainsString(self::TOKEN, $encoded);
        $this->assertStringNotContainsString('set-password', $encoded);
        $this->assertSame([], $result->candidates, 'a success must publish no candidate diagnostics');
    }
}
