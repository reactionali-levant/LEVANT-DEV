<?php

declare(strict_types=1);

/**
 * One billing-mailbox reservation worker, for the concurrency test.
 *
 * Boots the app in its own process so two employees pressing "add billing
 * account" genuinely race on MySQL rather than taking turns on one connection.
 * Two calls inside one PHP process share a connection and a transaction stack:
 * `SELECT … FOR UPDATE` against yourself returns immediately, so the family
 * lock in `BillingAccountAllocator::reserve()` cannot be shown to do anything
 * at all without real processes.
 *
 * argv: actorId accountId billingDay resultFile startAt capacity
 *
 * `capacity` is the test seam. Eight workers cannot cross 75, and a race test
 * that never reaches the boundary proves nothing about it — so the harness
 * binds an allocator with a small ceiling. It is passed as an argument rather
 * than as configuration on purpose: the 75 is a business invariant with no
 * production override, and giving one to a test would have handed one to
 * production too.
 */

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\Billing\BillingAccountAllocator;
use App\Modules\Accounts\Services\ProviderDetailsWriter;
use App\Platform\Audit\AuditLogger;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $actorId, $accountId, $billingDay, $resultFile, $startAt, $capacity] = $argv;

// The only place a ceiling other than the constant can enter the allocator.
$app->bind(BillingAccountAllocator::class, static fn ($container): BillingAccountAllocator => new BillingAccountAllocator(
    $container->make(AuditLogger::class),
    $container->make(ProviderDetailsWriter::class),
    (int) $capacity,
));

$wait = ((float) $startAt) - microtime(true);
if ($wait > 0) {
    usleep((int) ($wait * 1_000_000));
}

$result = ['ok' => false];

try {
    $actor = User::query()->findOrFail((int) $actorId);
    $account = StarlinkAccount::query()->findOrFail((int) $accountId);

    $allocation = app(BillingAccountAllocator::class)->reserve($actor, $account, (int) $billingDay);

    $result = [
        'ok' => true,
        'outcome' => $allocation->outcome,
        'billing_account' => $allocation->billingAccount,
        'billing_email' => $allocation->billingEmail,
        'reservation_id' => $allocation->reservation?->public_id,
        'capacity' => $allocation->capacity,
    ];
} catch (Throwable $e) {
    $result = ['ok' => false, 'error' => $e->getMessage()];
}

file_put_contents($resultFile, json_encode($result, JSON_THROW_ON_ERROR));
