<?php

declare(strict_types=1);

namespace Tests\Feature\Starlink;

use App\Modules\StarlinkHelper\Mailbox\MailboxMessageHeader;
use Tests\TestCase;

class MailboxMessageHeaderTest extends TestCase
{
    public function test_value_object_carries_the_three_named_fields(): void
    {
        $header = new MailboxMessageHeader(msgNum: 42, subject: 'Hello', from: 'a@b');
        $this->assertSame(42,      $header->msgNum);
        $this->assertSame('Hello', $header->subject);
        $this->assertSame('a@b',   $header->from);
    }

    public function test_fields_are_readonly_after_construction(): void
    {
        $header = new MailboxMessageHeader(msgNum: 1, subject: 's', from: 'f');

        $this->expectException(\Error::class);
        // @phpstan-ignore-next-line  intentional readonly violation to pin the discipline
        $header->msgNum = 999;
    }

    public function test_empty_strings_are_acceptable_for_subject_and_from(): void
    {
        // imap_fetch_overview returns rows where subject/from may be
        // missing; the implementation maps those to '' rather than
        // throwing. The contract value object must accept that.
        $header = new MailboxMessageHeader(msgNum: 7, subject: '', from: '');
        $this->assertSame('', $header->subject);
        $this->assertSame('', $header->from);
    }
}
