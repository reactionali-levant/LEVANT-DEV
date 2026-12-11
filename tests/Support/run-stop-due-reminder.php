<?php

declare(strict_types=1);

/**
 * One side of a near-due stop reminder race, for the reminder concurrency test.
 *
 * argv: mode argsJson resultFile
 *   remind: {reminder, hold?}     `StopDueReminderService::remind()` at the real now;
 *                                  with `hold`, every Telegram send waits until that
 *                                  file exists — a worker caught mid-send
 *   finish: {operator, submission} the Operator's «إنهاء», through
 *                                  `RequestCompletionService::finish()`
 *   approve: {supervisor, submission}
 *                                  the Supervisor's approval of the request
 *                                  as it stands (a conversion included),
 *                                  through `IntakeApprovalService::approve()`;
 *                                  also reports the first line of every
 *                                  warning it sent, so the test can read the
 *                                  type it named
 *
 * Boots the app in its own process so the reminder genuinely contends with
 * the other writer on MySQL. Telegram is the recording fake: a worker must
 * never reach a real bot, and what it would have sent is reported back so the
 * test can count messages across processes.
 */

use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeApprovalService;
use App\Modules\StarlinkIntake\Services\Lifecycle\RequestCompletionService;
use App\Modules\StarlinkIntake\Services\StopDueReminder\StopDueReminderService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Modules\StarlinkIntake\Services\Telegram\TelegramSendResult;
use Illuminate\Contracts\Console\Kernel;
use Tests\Support\Telegram\FakeIntakeTelegramClient;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $mode, $json, $resultFile] = $argv;
$args = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

$telegram = new FakeIntakeTelegramClient;
$hold = isset($args['hold']) ? (string) $args['hold'] : null;
$app->instance(IntakeTelegramClient::class, $hold === null ? $telegram : new class($telegram, $hold) extends IntakeTelegramClient
{
    public function __construct(private readonly FakeIntakeTelegramClient $fake, private readonly string $hold) {}

    // The parent's full signature: a narrower one is a fatal in the child.
    public function sendMessageDetailed(int|string $chatId, string $text, ?int $threadId = null, ?array $inlineKeyboard = null, bool $mirrorToRelay = false, ?int $replyToMessageId = null): TelegramSendResult
    {
        $until = microtime(true) + 20;
        while (! file_exists($this->hold) && microtime(true) < $until) {
            usleep(20_000);
        }

        return $this->fake->sendMessageDetailed($chatId, $text, $threadId, $inlineKeyboard, $mirrorToRelay, $replyToMessageId);
    }
});

try {
    $payload = match ($mode) {
        'remind' => ['ok' => true, 'status' => app(StopDueReminderService::class)->remind((int) $args['reminder'])->status],
        'finish' => (static function () use ($args): array {
            $operator = IntakeOperator::query()->findOrFail((int) $args['operator']);
            $finished = app(RequestCompletionService::class)->finish(
                $operator,
                (string) $operator->telegram_id,
                IntakeSubmission::query()->findOrFail((int) $args['submission']),
            );

            return ['ok' => true, 'status' => $finished === null ? 'not_finished' : 'finished'];
        })(),
        'approve' => (static function () use ($args): array {
            // The revision the Supervisor's card was drawn for: read without a
            // lock, before the approval takes one.
            $submission = IntakeSubmission::query()->findOrFail((int) $args['submission']);
            $result = app(IntakeApprovalService::class)->approve(
                IntakePartySupervisor::query()->findOrFail((int) $args['supervisor']),
                (int) $submission->id,
                (int) $submission->command_revision,
            );

            return ['ok' => true, 'status' => $result->status];
        })(),
        default => throw new RuntimeException('invalid_mode'),
    };
} catch (Throwable $e) {
    $payload = ['ok' => false, 'exception' => $e::class, 'message' => $e->getMessage()];
}

$warnings = array_values(array_filter(
    $telegram->renderHistory(),
    static fn ($message): bool => str_contains($message->text, 'تاريخ استحقاق') || str_starts_with($message->text, '⚠️ تذكير'),
));
$payload['sent_to'] = array_map(static fn ($message): string => $message->chatId, $warnings);
if ($mode === 'approve') {
    $payload['warnings'] = array_map(static fn ($message): string => strtok($message->text, "\n"), $warnings);
}

file_put_contents($resultFile, json_encode($payload, JSON_THROW_ON_ERROR));
