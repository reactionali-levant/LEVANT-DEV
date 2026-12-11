<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\SupplierHandoff;

use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use Throwable;

/**
 * The supplier's side of a handoff on Telegram: the two buttons on the card
 * (`sh:y:<token>`, `sh:n:<token>`) and the private note a «❌» asks for.
 *
 * It decides nothing itself — `SupplierHandoffService` locks, authorises and
 * records — and it answers every callback, because an unanswered callback is a
 * spinner on the supplier's phone that reads as the bot being down.
 */
final readonly class SupplierHandoffTelegramHandler
{
    public function __construct(
        private SupplierHandoffService $handoffs,
        private SupplierHandoffCopy $copy,
        private IntakeTelegramClient $telegram,
    ) {}

    /** @param array<string,mixed> $callback */
    public function handleCallback(array $callback): bool
    {
        $data = (string) ($callback['data'] ?? '');
        if (! str_starts_with($data, 'sh:')) {
            return false;
        }

        $callbackId = (string) ($callback['id'] ?? '');
        $actor = isset($callback['from']['id']) ? (string) $callback['from']['id'] : '';
        [, $answer, $token] = array_pad(explode(':', $data, 3), 3, '');

        try {
            $code = match ($answer) {
                'y' => $this->handoffs->resolve($token, $actor),
                'n' => $this->handoffs->requestNote($token, $actor),
                default => 'invalid',
            };
            $this->telegram->answerCallbackQuery($callbackId, $this->copy->callbackAnswer($code));
        } catch (Throwable $e) {
            report($e);
            $this->telegram->answerCallbackQuery($callbackId, 'تعذرت معالجة الطلب حالياً.');
        }

        return true;
    }

    /** A supplier's private line: their «❌» note, or not ours. */
    public function handlePrivateMessage(string $chatId, string $text): bool
    {
        try {
            $reply = $this->handoffs->receiveNote($chatId, $text);
        } catch (Throwable $e) {
            report($e);
            $reply = 'تعذرت معالجة الملاحظة حالياً.';
        }
        if ($reply === null) {
            return false;
        }
        $this->telegram->sendMessage($chatId, $reply);

        return true;
    }
}
