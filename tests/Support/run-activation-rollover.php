<?php

declare(strict_types=1);

/**
 * One «خذ التالي» press, for the rollover concurrency test.
 *
 * Boots the app in its own process so two presses genuinely race on MySQL.
 *
 * argv: telegramActor promptId resultFile startAt
 *
 * Telegram is the recording fake: the rollover dispatches the next attempt
 * after commit, and a worker must never reach a real bot — nor decide the race
 * on network timing instead of on the locks.
 */

use App\Modules\StarlinkIntake\Services\ActivationRolloverService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use Illuminate\Contracts\Console\Kernel;
use Tests\Support\Telegram\FakeIntakeTelegramClient;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $actor, $promptId, $resultFile, $startAt] = $argv;

config()->set('starlink_intake.activation_workflow.enabled', true);
$app->singleton(IntakeTelegramClient::class, static fn (): IntakeTelegramClient => new FakeIntakeTelegramClient);

$wait = ((float) $startAt) - microtime(true);
if ($wait > 0) {
    usleep((int) ($wait * 1_000_000));
}

try {
    $result = app(ActivationRolloverService::class)->takeNext($actor, (int) $promptId);
    $payload = ['ok' => true, 'status' => $result->status, 'next_job_id' => $result->next?->id];
} catch (Throwable $e) {
    $payload = ['ok' => false, 'exception' => $e::class, 'message' => $e->getMessage()];
}

file_put_contents($resultFile, json_encode($payload, JSON_THROW_ON_ERROR));
