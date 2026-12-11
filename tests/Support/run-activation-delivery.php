<?php

declare(strict_types=1);

/**
 * One delivery retry — or, for an Operator notice, its retirement — for the
 * delivery-claim concurrency test.
 *
 * argv: mode (notice|card) id resultFile startAt
 *
 * Boots the app in its own process so two workers genuinely race on MySQL.
 * Telegram is the recording fake: a worker must never reach a real bot, and
 * must not decide the race on network timing instead of on the row lock.
 */

use App\Modules\StarlinkIntake\Services\ActivationOperatorNoticeService;
use App\Modules\StarlinkIntake\Services\Conversion\ConversionApprovalDeliveryService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use Illuminate\Contracts\Console\Kernel;
use Tests\Support\Telegram\FakeIntakeTelegramClient;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $mode, $id, $resultFile, $startAt] = $argv;

config()->set('starlink_intake.activation_workflow.enabled', true);
$app->singleton(IntakeTelegramClient::class, static fn (): IntakeTelegramClient => new FakeIntakeTelegramClient);

$wait = ((float) $startAt) - microtime(true);
if ($wait > 0) {
    usleep((int) ($wait * 1_000_000));
}

try {
    $status = match ($mode) {
        'notice' => app(ActivationOperatorNoticeService::class)->retire((int) $id)->status,
        'card' => app(ConversionApprovalDeliveryService::class)->retry((int) $id),
        default => throw new RuntimeException('invalid_mode'),
    };
    $payload = ['ok' => true, 'status' => $status];
} catch (Throwable $e) {
    $payload = ['ok' => false, 'exception' => $e::class, 'message' => $e->getMessage()];
}

file_put_contents($resultFile, json_encode($payload, JSON_THROW_ON_ERROR));
