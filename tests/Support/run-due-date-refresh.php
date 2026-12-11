<?php

declare(strict_types=1);

/**
 * One side of the due-date rollover race, for the rollover concurrency test.
 *
 * argv: mode argsJson resultFile
 *   refresh:        {}                       `CurrentMonthDueDateRefresher::refresh()` at the real now
 *   provider-write: {account, actor, day, due} Provider Sync's write of the pair,
 *                                             through `ProviderDetailsWriter::apply()`
 *
 * Boots the app in its own process so the two writers genuinely contend on
 * MySQL. A failure is reported by class alone.
 */

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\DueDates\CurrentMonthDueDateRefresher;
use App\Modules\Accounts\Services\ProviderDetailsWriter;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $mode, $json, $resultFile] = $argv;
$args = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

try {
    $payload = match ($mode) {
        'refresh' => ['ok' => true, 'changed' => app(CurrentMonthDueDateRefresher::class)->refresh(CarbonImmutable::now())->changed],
        'provider-write' => (function () use ($args): array {
            app(ProviderDetailsWriter::class)->apply(
                StarlinkAccount::query()->findOrFail((int) $args['account']),
                ['payment_date' => (string) $args['day'], 'payment_due_date' => (string) $args['due']],
                User::query()->findOrFail((int) $args['actor']),
            );

            return ['ok' => true];
        })(),
        default => throw new RuntimeException('invalid_mode'),
    };
} catch (Throwable $e) {
    $payload = ['ok' => false, 'exception' => $e::class];
}

file_put_contents($resultFile, json_encode($payload, JSON_THROW_ON_ERROR));
