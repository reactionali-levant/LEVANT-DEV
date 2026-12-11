<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\ReactivationPayment;

use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use Throwable;

/**
 * The supplier's «✅ تم الدفع» on a reactivation payment card
 * (`rpf:p:<token>`).
 *
 * It decides nothing itself — `ReactivationPaymentFollowUpService` locks,
 * authorises and records — and it answers every callback, because an
 * unanswered callback is a spinner on the supplier's phone that reads as the
 * bot being down.
 */
final readonly class ReactivationPaymentTelegramHandler
{
    public function __construct(
        private ReactivationPaymentFollowUpService $followUps,
        private ReactivationPaymentCopy $copy,
        private IntakeTelegramClient $telegram,
    ) {}

    public function handles(string $data): bool
    {
        return str_starts_with($data, 'rpf:');
    }

    /** @param array<string,mixed> $callback */
    public function handleCallback(array $callback): bool
    {
        $data = (string) ($callback['data'] ?? '');
        if (! $this->handles($data)) {
            return false;
        }

        $callbackId = (string) ($callback['id'] ?? '');
        $actor = isset($callback['from']['id']) ? (string) $callback['from']['id'] : '';

        try {
            $code = str_starts_with($data, ReactivationPaymentCopy::CALLBACK_PREFIX)
                ? $this->followUps->complete(substr($data, strlen(ReactivationPaymentCopy::CALLBACK_PREFIX)), $actor)
                : 'invalid';
            $this->telegram->answerCallbackQuery($callbackId, $this->copy->callbackAnswer($code));
        } catch (Throwable $e) {
            report($e);
            $this->telegram->answerCallbackQuery($callbackId, 'تعذرت معالجة الطلب حالياً.');
        }

        return true;
    }
}
