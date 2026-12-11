<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Services\SmartImport\SmartImportApplyService;
use Illuminate\Contracts\Console\Kernel;

/**
 * One Smart Import operation, in its own process, starting at an agreed moment.
 *
 * Two callers in one PHP process are not concurrent — they share a connection,
 * a transaction stack and an identity map, so the very defects worth testing
 * (lost updates, duplicate claims, a second worker taking a batch mid-run)
 * cannot occur. Real processes against real MySQL can produce them.
 *
 * `startAt` is a wall-clock instant every process spins until. Without it the
 * first process would routinely finish before the last had booted Laravel, and
 * the test would pass by accident on a machine that happened to be slow.
 *
 * Results go to a file rather than stdout because Laravel's bootstrap is free to
 * print, and a warning in the middle of the JSON would look like a failure of
 * the thing under test.
 */
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $mode, $reference, $actorId, $resultFile, $startAt] = array_pad($argv, 6, '');

while (microtime(true) < (float) $startAt) {
    usleep(1000);
}

try {
    $actor = User::findOrFail((int) $actorId);

    $result = match ($mode) {
        'apply' => app(SmartImportApplyService::class)->apply($actor, $reference),
        default => throw new RuntimeException('invalid_mode'),
    };

    file_put_contents($resultFile, json_encode(
        ['ok' => true, 'result' => $result],
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
    ));
} catch (Throwable $e) {
    // The message is kept for InvalidArgumentException because that is how this
    // codebase carries refusal reasons — `smart_import_in_progress` and the rest
    // are the assertion targets. Anything else is reported by class alone; an
    // arbitrary exception message could carry row data into a file on disk.
    file_put_contents($resultFile, json_encode([
        'ok' => false,
        'class' => $e::class,
        'reason' => $e instanceof InvalidArgumentException ? $e->getMessage() : 'application_failure',
    ], JSON_THROW_ON_ERROR));
}
