<?php

declare(strict_types=1);

/**
 * One «تغيير الباقة» execution claim, for the plan-change execution
 * concurrency test.
 *
 * argv: argsJson resultFile startAt
 *   {user, account, reference, revision, current, target}
 *
 * Boots the app in its own process so two claims genuinely race on MySQL —
 * two browser tabs, or two Operators, both past their read-only preflight —
 * or one waits on the request lock the test holds.
 */

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Exceptions\PlanChangeExecutionRefused;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeExecutionService;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $json, $resultFile, $startAt] = $argv;
$args = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

$wait = ((float) $startAt) - microtime(true);
if ($wait > 0) {
    usleep((int) ($wait * 1_000_000));
}

// This subprocess exercises the automated write path; the master kill-switch
// is on for it, exactly as the parent concurrency test assumes.
config()->set('accounts.automated_plan_change_enabled', true);
if (isset($args['target_plan_id'])) {
    config()->set('accounts.dynamic_plans_enabled', true);
}

try {
    try {
        $execution = app(PlanChangeExecutionService::class)->claim(
            User::query()->findOrFail((int) $args['user']),
            StarlinkAccount::query()->findOrFail((int) $args['account']),
            (string) $args['reference'],
            (int) $args['revision'],
            $args['current'] ?? null,
            $args['target'] ?? null,
            (string) $args['current_product'],
            (string) $args['target_product'],
            serviceLineId: $args['service_line_id'] ?? '',
            subscriptionReferenceId: $args['subscription_reference_id'] ?? '',
            expectedCurrentPlanId: $args['current_plan_id'] ?? null,
            expectedTargetPlanId: $args['target_plan_id'] ?? null,
            eligibility: $args['eligibility'] ?? [],
        );
        $status = 'granted';
    } catch (PlanChangeExecutionRefused $refused) {
        $status = $refused->codeName.':'.$refused->reason;
    }
    $payload = ['ok' => true, 'status' => $status];
} catch (Throwable $e) {
    $payload = ['ok' => false, 'exception' => $e::class, 'message' => $e->getMessage()];
}

file_put_contents($resultFile, json_encode($payload, JSON_THROW_ON_ERROR));
