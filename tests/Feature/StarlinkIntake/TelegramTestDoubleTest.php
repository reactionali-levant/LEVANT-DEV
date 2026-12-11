<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use PHPUnit\Framework\AssertionFailedError;
use ReflectionMethod;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\TestCase;

/**
 * The recording client, tested like production code.
 *
 * It is the thing 20-odd test files now trust to tell them what the sender saw.
 * An assertion helper that cannot fail is the worst defect in a suite: every
 * test using it goes green and none of them are checking anything. So each
 * assertion here is exercised in both directions — it must pass on the true
 * case and it must *fail* on the false one.
 *
 * The signature test is the other half. A fake whose method drifts from the
 * class it replaces stops being a stand-in and becomes a second implementation
 * that agrees with nothing.
 */
final class TelegramTestDoubleTest extends TestCase
{
    public function test_a_rendered_message_is_matched_whether_it_was_sent_or_edited(): void
    {
        $fake = new FakeIntakeTelegramClient;

        $fake->sendMessage('500', 'أرسل رقم الجهاز');
        $fake->editMessageText('500', 9001, 'ما أولوية الطلب؟');

        // The whole point of the abstraction: neither assertion names a method.
        $fake->assertRendered(fn ($chat, $text) => $chat === '500' && str_contains($text, 'رقم الجهاز'))->once();
        $fake->assertRendered(fn ($chat, $text) => $chat === '500' && str_contains($text, 'أولوية'))->once();
    }

    public function test_assert_rendered_fails_when_nothing_matched(): void
    {
        $fake = new FakeIntakeTelegramClient;
        $fake->sendMessage('500', 'شيء آخر');

        $this->expectException(AssertionFailedError::class);
        $fake->assertRendered(fn ($chat, $text) => str_contains($text, 'لن يوجد'));
    }

    public function test_the_count_is_real(): void
    {
        $fake = new FakeIntakeTelegramClient;
        $fake->sendMessage('500', 'نفس النص');
        $fake->sendMessage('500', 'نفس النص');

        $fake->assertRendered(fn ($chat, $text) => $text === 'نفس النص')->twice();

        // Without this the migration could have quietly turned every `->once()`
        // into "at least one", which is the same shape of weakening the whole
        // exercise was meant to avoid.
        $this->expectException(AssertionFailedError::class);
        $fake->assertRendered(fn ($chat, $text) => $text === 'نفس النص')->once();
    }

    public function test_assert_not_rendered_fails_when_the_sender_did_see_it(): void
    {
        $fake = new FakeIntakeTelegramClient;
        $fake->sendMessage('500', 'ظهرت');

        $fake->assertNotRendered(fn ($chat) => $chat === '999');

        $this->expectException(AssertionFailedError::class);
        $fake->assertNotRendered(fn ($chat, $text) => str_contains($text, 'ظهرت'));
    }

    public function test_message_ids_are_deterministic_and_distinct(): void
    {
        $fake = new FakeIntakeTelegramClient;

        $first = $fake->sendMessageDetailed('500', 'أ');
        $second = $fake->sendMessageDetailed('500', 'ب');

        $this->assertTrue($first->ok);
        $this->assertNotNull($first->messageId);
        $this->assertSame($first->messageId + 1, $second->messageId);
        $this->assertSame($second->messageId, $fake->lastRenderedMessageId('500'));
    }

    public function test_an_unmodified_edit_is_reported_as_success(): void
    {
        $fake = new FakeIntakeTelegramClient;
        $fake->failEditsAsUnmodified();

        $result = $fake->editMessageText('500', 4242, 'نفس النص');

        // Matches the real client, which maps Telegram's "message is not
        // modified" onto success because the screen already says what we wanted.
        $this->assertTrue($result->ok);
        $this->assertSame(4242, $result->messageId);
    }

    public function test_an_uneditable_failure_carries_a_description_the_client_recognises(): void
    {
        $fake = new FakeIntakeTelegramClient;
        $fake->failEditsAsUneditable();

        $result = $fake->editMessageText('500', 4242, 'نص');

        $this->assertFalse($result->ok);
        // The injected failure has to be one the production classifier actually
        // treats as "gone" — otherwise the presenter test would be exercising
        // the unexpected-failure branch while claiming to test the other one.
        $this->assertTrue(IntakeTelegramClient::describesUneditable($result->errorDescription));
    }

    public function test_an_unexpected_edit_failure_is_not_classified_as_uneditable(): void
    {
        $fake = new FakeIntakeTelegramClient;
        $fake->failEditsUnexpectedly();

        $result = $fake->editMessageText('500', 4242, 'نص');

        $this->assertFalse($result->ok);
        $this->assertFalse(IntakeTelegramClient::describesUneditable($result->errorDescription));
    }

    public function test_a_failed_send_reports_failure_and_no_message_id(): void
    {
        $fake = new FakeIntakeTelegramClient;
        $fake->failSends();

        $result = $fake->sendMessageDetailed('500', 'نص');

        $this->assertFalse($result->ok);
        $this->assertNull($result->messageId);
        $this->assertFalse($fake->sendMessage('500', 'نص'));
    }

    public function test_callback_acknowledgements_are_recorded_in_both_directions(): void
    {
        $fake = new FakeIntakeTelegramClient;
        $fake->assertNotAcknowledged();

        $fake->answerCallbackQuery('cb-1', 'انتهى');

        $fake->assertAcknowledged('انتهى', 1);
        $fake->assertAcknowledged(fn ($id, $text) => $id === 'cb-1');
        $this->assertSame('cb-1', $fake->lastCallbackAcknowledgement()['callbackQueryId']);

        $this->expectException(AssertionFailedError::class);
        $fake->assertNotAcknowledged();
    }

    /**
     * Every public method of the real client exists here with the same shape.
     *
     * A fake that has fallen behind is worse than no fake: the container hands
     * it to production code, the missing method resolves to the parent's real
     * implementation, and a test quietly starts making HTTP calls — or the
     * signature differs and the failure surfaces as a TypeError far from here.
     */
    public function test_the_fake_covers_the_real_clients_surface(): void
    {
        $missing = [];
        $mismatched = [];

        foreach ((new \ReflectionClass(IntakeTelegramClient::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isStatic() || $method->isConstructor()) {
                continue;
            }

            $override = new ReflectionMethod(FakeIntakeTelegramClient::class, $method->getName());
            if ($override->getDeclaringClass()->getName() !== FakeIntakeTelegramClient::class) {
                $missing[] = $method->getName();

                continue;
            }

            if ($override->getNumberOfParameters() !== $method->getNumberOfParameters()) {
                $mismatched[] = $method->getName();
            }
        }

        $this->assertSame([], $missing, 'these client methods are not recorded by the fake, so a test would reach the real transport');
        $this->assertSame([], $mismatched, 'these fake methods no longer match the client signature');
    }
}
