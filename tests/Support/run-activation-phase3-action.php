<?php

declare(strict_types=1);

use App\Modules\StarlinkIntake\Services\ActivationWorkflowService;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $mode, $value, $actor, $resultFile, $startAt] = $argv;
config()->set('starlink_intake.activation_workflow.enabled', true);
$delay = (float) $startAt - microtime(true);
if ($delay > 0) {
    usleep((int) ($delay * 1_000_000));
}

try {
    $workflow = app(ActivationWorkflowService::class);
    $result = match ($mode) {
        'activate' => $workflow->activate($value, $actor),
        'fail_click' => $workflow->startFailure($value, $actor),
        'reason' => $workflow->submitFailureReason($actor, $value),
        default => throw new RuntimeException('invalid_mode'),
    };
    $payload = ['ok' => true, 'status' => $result->status, 'job_id' => $result->job?->id];
} catch (Throwable $e) {
    $payload = ['ok' => false, 'exception' => $e::class];
}
file_put_contents($resultFile, json_encode($payload, JSON_THROW_ON_ERROR));
