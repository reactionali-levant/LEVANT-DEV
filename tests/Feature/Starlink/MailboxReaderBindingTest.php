<?php

declare(strict_types=1);

namespace Tests\Feature\Starlink;

use App\Modules\StarlinkHelper\Mailbox\Contracts\MailboxReaderContract;
use App\Modules\StarlinkHelper\Mailbox\Native\NativeImapMailboxReader;
use Tests\TestCase;

/**
 * Pins the StarlinkHelper module's mailbox-reader DI binding:
 *
 *   MailboxReaderContract → NativeImapMailboxReader
 *
 * If a future change accidentally drops the binding, MailCodeService
 * and PasswordResetMailService both blow up at runtime (their
 * `$container->makeWith(MailboxReaderContract::class, [...])` calls
 * fail to resolve the interface). This test catches that at CI time.
 *
 * The construction itself requires `ext-imap` because
 * `NativeImapMailboxReader::__construct` enforces the boot-time
 * guard. We skip on hosts where the extension isn't loaded so the
 * suite is still runnable on PHP 8.4 builds without imap during
 * the migration window.
 */
class MailboxReaderBindingTest extends TestCase
{
    public function test_contract_resolves_to_native_implementation(): void
    {
        if (!function_exists('imap_open')) {
            $this->markTestSkipped('ext-imap not loaded — skipping binding instantiation test.');
        }

        $reader = $this->app->makeWith(MailboxReaderContract::class, [
            'host'         => 'localhost',
            'port'         => 993,
            'encryption'   => 'ssl',
            'mailbox'      => 'INBOX',
            'openTimeout'  => 5,
            'readTimeout'  => 5,
        ]);

        $this->assertInstanceOf(MailboxReaderContract::class, $reader);
        $this->assertInstanceOf(NativeImapMailboxReader::class, $reader);
    }

    public function test_native_reader_throws_clear_error_when_ext_imap_missing(): void
    {
        if (function_exists('imap_open')) {
            $this->markTestSkipped('ext-imap is loaded — cannot exercise the boot guard.');
        }

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('PHP IMAP extension is not installed.');

        new NativeImapMailboxReader(
            host: 'localhost',
            port: 993,
            encryption: 'ssl',
            mailbox: 'INBOX',
        );
    }
}
