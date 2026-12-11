<?php

declare(strict_types=1);

/**
 * One split-policy change worker, for the concurrency test.
 *
 * Exists so an administrator changing the split can genuinely race a Finance
 * user generating the month that change would govern. Those two writers touch
 * different tables — `provider_billing_invoice_split_policies` and
 * `provider_billing_invoice_months` — and the anchor row is the only thing
 * serialising them, so the race is invisible on one connection.
 *
 * argv: actorId splitDay resultFile startAt
 *
 * The effective month is NOT an argument: `changeSplitDay()` derives it from the
 * clock, and handing it in was the scheduling hole that got removed.
 */

use App\Models\User;
use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoicePeriodPolicy;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $actorId, $splitDay, $resultFile, $startAt] = $argv;

$wait = ((float) $startAt) - microtime(true);
if ($wait > 0) {
    usleep((int) ($wait * 1_000_000));
}

$result = ['ok' => false];

try {
    $actor = User::query()->findOrFail((int) $actorId);

    app(InvoicePeriodPolicy::class)->changeSplitDay((int) $splitDay, $actor);

    $result = [
        'ok' => true,
        'refused' => false,
        'effective_from_month' => InvoicePeriodPolicy::nextEffectiveMonth(),
    ];
} catch (Throwable $e) {
    /*
     * A refusal is a legitimate OUTCOME here, not a failure. When the generation
     * wins the race the month is already anchored, and the correct behaviour is
     * to decline rather than write a policy row that month will never use — so
     * the harness has to be able to tell that apart from a crash.
     */
    $refused = $e->getMessage() === InvoicePeriodPolicy::ERR_MONTH_ALREADY_ANCHORED;

    $result = [
        'ok' => $refused,
        'refused' => $refused,
        'effective_from_month' => InvoicePeriodPolicy::nextEffectiveMonth(),
        'error' => $e->getMessage(),
        'class' => $e::class,
    ];
}

file_put_contents($resultFile, json_encode($result, JSON_THROW_ON_ERROR));
