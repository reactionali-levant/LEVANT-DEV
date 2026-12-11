<?php

declare(strict_types=1);

/**
 * One «📌 حجز الطلب» action, for the claim concurrency test.
 *
 * argv: mode argsJson resultFile startAt
 *   claim:   {operator, submission}  RequestClaimService::claim(); status is its outcome
 *   release: {operator}              the Operator is switched off: their pending
 *                                    requests are released; status is `released:N`
 *   complete: {operator, submission} the owner finishes it `not_done` through the
 *                                    ordinary completion; `completed` or `refused`
 *
 * Boots the app in its own process so two workers genuinely race on MySQL.
 * Telegram is the recording fake: a worker must never reach a real bot, and
 * must not decide the race on network timing instead of on the row lock.
 */

use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Claim\RequestClaimService;
use App\Modules\StarlinkIntake\Services\Claim\RequestOwnershipReleaseService;
use App\Modules\StarlinkIntake\Services\Lifecycle\RequestCompletionService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use Illuminate\Contracts\Console\Kernel;
use Tests\Support\Telegram\FakeIntakeTelegramClient;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $mode, $json, $resultFile, $startAt] = $argv;
$args = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

$app->singleton(IntakeTelegramClient::class, static fn (): IntakeTelegramClient => new FakeIntakeTelegramClient);

$wait = ((float) $startAt) - microtime(true);
if ($wait > 0) {
    usleep((int) ($wait * 1_000_000));
}

try {
    $operator = IntakeOperator::query()->findOrFail((int) $args['operator']);
    $status = match ($mode) {
        'claim' => app(RequestClaimService::class)->claim($operator, (int) $args['submission'])['outcome'],
        'release' => 'released:'.count(app(RequestOwnershipReleaseService::class)->release(
            $operator,
            null,
            RequestOwnershipReleaseService::REASON_OPERATOR_INACTIVE,
            null,
        )),
        'complete' => app(RequestCompletionService::class)->complete(
            $operator,
            IntakeSubmission::query()->findOrFail((int) $args['submission']),
            IntakeSubmission::STATUS_NOT_DONE,
        ) === null ? 'refused' : 'completed',
        default => throw new RuntimeException('invalid_mode'),
    };
    $payload = ['ok' => true, 'status' => $status];
} catch (Throwable $e) {
    $payload = ['ok' => false, 'exception' => $e::class, 'message' => $e->getMessage()];
}

file_put_contents($resultFile, json_encode($payload, JSON_THROW_ON_ERROR));
