<?php

declare(strict_types=1);

/**
 * One direct-sync worker, for the concurrency test.
 *
 * Its own process, so two syncs genuinely race on MySQL rather than taking
 * turns on one connection — inside one process `SELECT … FOR UPDATE` against
 * yourself returns immediately, and neither the operation-id claim nor the
 * row locks could be shown to do anything.
 *
 * argv: actorId payloadFile mode resultFile startAt
 */

use App\Models\User;
use App\Modules\Accounts\Services\ProviderSync\ProviderSnapshot;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncRejected;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $actorId, $payloadFile, $mode, $resultFile, $startAt] = $argv;

$payload = json_decode((string) file_get_contents($payloadFile), true, flags: JSON_THROW_ON_ERROR);

$wait = ((float) $startAt) - microtime(true);
if ($wait > 0) {
    usleep((int) ($wait * 1_000_000));
}

try {
    $actor = User::query()->findOrFail((int) $actorId);
    $result = app(ProviderSyncService::class)->sync($actor, ProviderSnapshot::fromValidated($payload), $mode);

    $out = ['ok' => true, 'outcome' => $result->outcome, 'replayed' => $result->replayed, 'task' => $result->task];
} catch (ProviderSyncRejected $e) {
    $out = ['ok' => false, 'rejected' => $e->code()];
} catch (Throwable $e) {
    // The class only: a database message can carry values, and the test
    // asserts that no raw failure happened at all.
    $out = ['ok' => false, 'error' => $e::class];
    if ($e instanceof PDOException || $e instanceof QueryException) {
        // The driver's error number (1213 deadlock, 1062 duplicate…) says
        // which race lost without printing a value.
        $out['driver_code'] = $e->errorInfo[1] ?? null;
    }
}

file_put_contents($resultFile, json_encode($out, JSON_THROW_ON_ERROR));
