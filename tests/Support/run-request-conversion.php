<?php

declare(strict_types=1);

/**
 * One Operator conversion, for the plan-change conversion concurrency test.
 *
 * argv: argsJson resultFile
 *   {operator, submission, revision, target, reason, expected}
 *
 * Boots the app in its own process so it genuinely waits on MySQL's row lock
 * while the test holds it. Telegram is the recording fake: a worker must never
 * reach a real bot.
 */

use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Services\Conversion\RequestConversionService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use Illuminate\Contracts\Console\Kernel;
use Tests\Support\Telegram\FakeIntakeTelegramClient;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $json, $resultFile] = $argv;
$args = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

$app->singleton(IntakeTelegramClient::class, static fn (): IntakeTelegramClient => new FakeIntakeTelegramClient);

try {
    $result = app(RequestConversionService::class)->convert(
        IntakeOperator::query()->findOrFail((int) $args['operator']),
        (int) $args['submission'],
        (int) $args['revision'],
        (string) $args['target'],
        (string) $args['reason'],
        $args['expected'] === null ? null : (string) $args['expected'],
    );
    $payload = ['ok' => true, 'status' => $result->ok() ? 'converted' : (string) $result->refusal];
} catch (Throwable $e) {
    $payload = ['ok' => false, 'exception' => $e::class, 'message' => $e->getMessage()];
}

file_put_contents($resultFile, json_encode($payload, JSON_THROW_ON_ERROR));
