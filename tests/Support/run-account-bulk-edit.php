<?php

declare(strict_types=1);

/**
 * One bulk account edit, for the bulk-edit concurrency test.
 *
 * argv: argsJson resultFile startAt
 *   {user, ids, operation, value}  `AccountBulkEditService::apply()`, the ids
 *                                  in the order given — the order a browser
 *                                  would send them in
 *
 * Boots the app in its own process so the workers genuinely race on MySQL.
 * A refusal is reported by its code; any other failure by its class alone, so
 * nothing about a row reaches a file on disk.
 */

use App\Models\User;
use App\Modules\Accounts\Services\BulkEdit\AccountBulkEditService;
use App\Modules\Accounts\Services\BulkEdit\AccountBulkOperation;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $json, $resultFile, $startAt] = $argv;
$args = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

$actor = User::query()->findOrFail((int) $args['user']);
$service = app(AccountBulkEditService::class);
$operation = AccountBulkOperation::from((string) $args['operation'], $args['value']);

$wait = ((float) $startAt) - microtime(true);
if ($wait > 0) {
    usleep((int) ($wait * 1_000_000));
}

try {
    $result = $service->apply($actor, array_map('intval', $args['ids']), $operation);
    $payload = ['ok' => true, 'status' => 'applied', 'changed' => $result['changed']];
} catch (InvalidArgumentException $refused) {
    $payload = ['ok' => true, 'status' => 'refused', 'reason' => $refused->getMessage()];
} catch (Throwable $e) {
    $payload = ['ok' => false, 'exception' => $e::class];
}

file_put_contents($resultFile, json_encode($payload, JSON_THROW_ON_ERROR));
