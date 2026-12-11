<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\SupplierTask;

use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use Throwable;

/**
 * The supplier's side of a supplier task on Telegram: the two buttons on the
 * card (`sk:y:<token>`, `sk:n:<token>`) and the private reason a «❌» asks for.
 *
 * It decides nothing itself — `SupplierTaskService` locks, authorises and
 * records — and it answers every callback, because an unanswered callback is
 * a spinner on the supplier's phone that reads as the bot being down.
 */
final readonly class SupplierTaskTelegramHandler
{
    public const PREFIX = 'sk:';

    public function __construct(
        private SupplierTaskService $tasks,
        private SupplierTaskCopy $copy,
        private IntakeTelegramClient $telegram,
    ) {}

    /** @param array<string,mixed> $callback */
    public function handleCallback(array $callback): bool
    {
        $data = (string) ($callback['data'] ?? '');
        if (! str_starts_with($data, self::PREFIX)) {
            return false;
        }

        $callbackId = (string) ($callback['id'] ?? '');
        $actor = isset($callback['from']['id']) ? (string) $callback['from']['id'] : '';
        [, $answer, $token] = array_pad(explode(':', $data, 3), 3, '');

        try {
            $code = match ($answer) {
                'y' => $this->tasks->resolve($token, $actor),
                'n' => $this->tasks->requestNote($token, $actor),
                default => 'invalid',
            };
            $this->telegram->answerCallbackQuery($callbackId, $this->copy->callbackAnswer($code));
        } catch (Throwable $e) {
            report($e);
            $this->telegram->answerCallbackQuery($callbackId, 'تعذرت معالجة الطلب حالياً.');
        }

        return true;
    }

    /** A supplier's private line: their «❌» reason, or not ours. */
    public function handlePrivateMessage(string $chatId, string $text): bool
    {
        try {
            $reply = $this->tasks->receiveNote($chatId, $text);
        } catch (Throwable $e) {
            report($e);
            $reply = 'تعذرت معالجة السبب حالياً.';
        }
        if ($reply === null) {
            return false;
        }
        $this->telegram->sendMessage($chatId, $reply);

        return true;
    }
}
