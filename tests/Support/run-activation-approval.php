<?php

declare(strict_types=1);

use App\Modules\StarlinkIntake\Enums\ActivationPackage;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Services\ActivationApprovalService;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $submissionId, $supervisorId, $resultFile, $startAt] = $argv;
config()->set('starlink_intake.activation_workflow.enabled', true);

$delay = (float) $startAt - microtime(true);
if ($delay > 0) {
    usleep((int) ($delay * 1_000_000));
}

try {
    $supervisor = IntakePartySupervisor::findOrFail((int) $supervisorId);
    $result = app(ActivationApprovalService::class)->approve(
        $supervisor,
        (int) $submissionId,
        ActivationPackage::OneHundredGb,
    );
    $payload = [
        'ok' => true,
        'status' => $result->status,
        'job_id' => $result->activationJob?->id,
        'account_id' => $result->activationJob?->starlink_account_id,
        'job_status' => $result->activationJob?->status->value,
    ];
} catch (Throwable $e) {
    $payload = [
        'ok' => false,
        'exception' => $e::class,
        'message' => $e->getMessage(),
    ];
}

file_put_contents($resultFile, json_encode($payload, JSON_THROW_ON_ERROR));
