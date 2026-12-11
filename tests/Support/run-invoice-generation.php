<?php

declare(strict_types=1);

/**
 * One invoice-generation worker, for the concurrency test.
 *
 * Boots the app in its own process so two Finance users pressing Generate
 * genuinely race on MySQL rather than taking turns on one connection. Two calls
 * inside one PHP process share a connection and a transaction stack, so
 * `SELECT … FOR UPDATE` against yourself returns immediately and the month
 * anchor lock in `InvoicePeriodPolicy::lockMonth()` cannot be shown to do
 * anything at all.
 *
 * argv: actorId billingMonth periodIndex resultFile startAt
 *
 * The split day is deliberately NOT an argument. The generator rebuilds the
 * period from the month's own anchor, so a worker cannot impose a boundary —
 * which is itself one of the things under test.
 */

use App\Models\User;
use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoiceGenerator;
use App\Modules\Accounts\ValueObjects\InvoicePeriod;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $actorId, $billingMonth, $periodIndex, $resultFile, $startAt] = $argv;

$wait = ((float) $startAt) - microtime(true);
if ($wait > 0) {
    usleep((int) ($wait * 1_000_000));
}

$result = ['ok' => false];

try {
    $actor = User::query()->findOrFail((int) $actorId);

    /*
     * Built at the DEFAULT split purely to name the month and half. Whatever is
     * passed here is discarded: the generator resolves the anchor under the lock
     * and rebuilds the period from the split that anchor carries.
     */
    $requested = $periodIndex === InvoicePeriod::INDEX_A
        ? InvoicePeriod::a($billingMonth, 15)
        : InvoicePeriod::b($billingMonth, 15);

    $generated = app(InvoiceGenerator::class)->generate($requested, $actor);

    $result = [
        'ok' => true,
        'batch_id' => (int) $generated->batch->id,
        'invoice_month_id' => (int) $generated->batch->invoice_month_id,
        'revision' => (int) $generated->batch->revision,
        'created' => $generated->created,
        'has_previous_revision' => $generated->hasPreviousRevision,
        'period_index' => $generated->batch->period_index,
        'period_start' => $generated->batch->period_start->toDateString(),
        'period_end' => $generated->batch->period_end->toDateString(),
        'split_day_used' => (int) $generated->batch->split_day_used,
        'entry_count' => (int) $generated->batch->entry_count,
        'entry_ids' => $generated->batch->items()
            ->orderBy('provider_billing_entry_id')
            ->pluck('provider_billing_entry_id')
            ->map(static fn ($id): int => (int) $id)
            ->all(),
    ];
} catch (Throwable $e) {
    $result = ['ok' => false, 'error' => $e->getMessage(), 'class' => $e::class];
}

file_put_contents($resultFile, json_encode($result, JSON_THROW_ON_ERROR));
