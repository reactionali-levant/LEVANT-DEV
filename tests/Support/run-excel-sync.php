<?php

declare(strict_types=1);

/**
 * One Excel-sync worker, for the concurrency test.
 *
 * Boots the app in its own process so two of these genuinely race on MySQL
 * rather than taking turns on one connection. Everything is passed on the
 * command line; the parent reads the JSON result back out of a file.
 *
 * argv: actorId accountNumber base64(fieldsJson) resultFile startAt
 *
 * The fields arrive base64-encoded because Windows' `escapeshellarg` mangles
 * the quotes in a JSON object, and a worker that dies on a shell quoting rule
 * looks exactly like a concurrency defect.
 */

use App\Models\User;
use App\Modules\Accounts\Services\ExcelSync\ExcelAccountSyncService;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $actorId, $accountNumber, $fieldsJson, $resultFile, $startAt] = $argv;

$fields = json_decode((string) base64_decode($fieldsJson, true), true, flags: JSON_THROW_ON_ERROR);

// Both workers wake at the same instant, so the overlap is real rather than
// hoped for.
$wait = ((float) $startAt) - microtime(true);
if ($wait > 0) {
    usleep((int) ($wait * 1_000_000));
}

$result = ['ok' => false];

try {
    $actor = User::query()->findOrFail((int) $actorId);

    $result = app(ExcelAccountSyncService::class)->sync($actor, [
        ['row' => 1, 'account_number' => $accountNumber] + $fields,
    ]);
    $result['ok'] = true;
} catch (Throwable $e) {
    $result = ['ok' => false, 'error' => $e->getMessage()];
}

file_put_contents($resultFile, json_encode($result, JSON_THROW_ON_ERROR));
