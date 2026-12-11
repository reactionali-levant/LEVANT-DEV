<?php

declare(strict_types=1);

/**
 * One two-factor verification, for the two-factor single-use concurrency test.
 *
 * argv: mode argsJson resultFile startAt
 *   totp:     {user, code}  the challenge's TOTP check
 *   recovery: {user, code}  the challenge's recovery-code check
 *   confirm:  {user, code}  the enrolment screen's confirmation
 *
 * Boots the app in its own process so the workers genuinely race on MySQL.
 */

use App\Models\User;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $mode, $json, $resultFile, $startAt] = $argv;
$args = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

$user = User::query()->findOrFail((int) $args['user']);
$service = app(TwoFactorService::class);

$wait = ((float) $startAt) - microtime(true);
if ($wait > 0) {
    usleep((int) ($wait * 1_000_000));
}

try {
    $status = match ($mode) {
        'totp' => $service->verifyTotp($user, (string) $args['code']) ? 'accepted' : 'refused',
        'recovery' => $service->verifyRecoveryCode($user, (string) $args['code']) ? 'accepted' : 'refused',
        'confirm' => $service->confirmSetup($user, (string) $args['code']) !== null ? 'accepted' : 'refused',
        default => throw new RuntimeException('invalid_mode'),
    };
    $payload = ['ok' => true, 'status' => $status];
} catch (Throwable $e) {
    $payload = ['ok' => false, 'exception' => $e::class, 'message' => $e->getMessage()];
}

file_put_contents($resultFile, json_encode($payload, JSON_THROW_ON_ERROR));
