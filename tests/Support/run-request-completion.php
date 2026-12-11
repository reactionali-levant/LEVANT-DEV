<?php

declare(strict_types=1);

/**
 * One completion worker, for the concurrency test.
 *
 * Boots the app in its own process so two presses of إنهاء genuinely race on
 * MySQL rather than taking turns on one connection — which is the only way the
 * `lockForUpdate()` in `RequestCompletionService::commit()` can be shown to do
 * anything at all.
 *
 * argv: operatorId submissionId resultFile startAt
 *
 * Telegram is replaced with a client that does nothing: this measures the
 * transaction, and a worker blocking on a real HTTP call would decide the race
 * on network timing instead of on the lock.
 */

use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Lifecycle\RequestCompletionService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $operatorId, $submissionId, $resultFile, $startAt] = $argv;

$app->singleton(IntakeTelegramClient::class, static fn (): IntakeTelegramClient => new class extends IntakeTelegramClient
{
    public function __construct() {}

    // Kept in step with `IntakeTelegramClient::sendMessage` by hand, because a
    // subclass with a narrower signature is a FATAL, not a test failure — the
    // child process dies before it reaches the code under test and the
    // concurrency assertion reports a puzzling "two strings are not identical".
    // `$replyToMessageId` was added to the parent and not to this stub.
    public function sendMessage(int|string $chatId, string $text, ?int $threadId = null, ?array $inlineKeyboard = null, bool $mirrorToRelay = false, ?int $replyToMessageId = null): bool
    {
        return true;
    }
});

$wait = ((float) $startAt) - microtime(true);
if ($wait > 0) {
    usleep((int) ($wait * 1_000_000));
}

/*
 * Hold the race window open. Both workers start at the same instant, but
 * the completion transaction is a few milliseconds long and process start-up
 * jitter is larger, so without this the two rarely overlapped: removing every
 * lockForUpdate() from RequestCompletionService left the race tests green in
 * 8 runs out of 8. Sleeping right after the request row is read INSIDE the
 * transaction keeps a correct (locked) reader holding the lock while the other
 * waits on it, and lets an unlocked reader see `pending` alongside the other —
 * which is exactly the double finish these tests exist to catch.
 */
$widened = false;
DB::listen(static function (QueryExecuted $query) use (&$widened): void {
    if (! $widened && DB::transactionLevel() > 0 && str_contains($query->sql, 'intake_submissions')) {
        $widened = true;
        usleep(400_000);
    }
});

$result = ['ok' => false];

try {
    $operator = IntakeOperator::query()->findOrFail((int) $operatorId);
    $submission = IntakeSubmission::query()->findOrFail((int) $submissionId);

    $finalised = app(RequestCompletionService::class)->finish($operator, (string) $operator->telegram_id, $submission);

    $result = ['ok' => true, 'finalised' => $finalised];
} catch (Throwable $e) {
    $result = ['ok' => false, 'error' => $e->getMessage()];
}

file_put_contents($resultFile, json_encode($result, JSON_THROW_ON_ERROR));
