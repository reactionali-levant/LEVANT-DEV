<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Modules\StarlinkIntake\Data\ActivationDispatchReadiness;
use App\Modules\StarlinkIntake\Enums\ActivationDeliveryStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationDelivery;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class ActivationDispatchReadinessService
{
    /**
     * Must be called inside the workflow transaction after the activation job is locked.
     */
    public function lockAndCheck(IntakeActivationJob $job): ActivationDispatchReadiness
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Dispatch readiness must be checked inside a database transaction.');
        }

        $deliveries = IntakeActivationDelivery::query()
            ->where('activation_job_id', $job->id)
            ->whereIn('destination', ['activation', 'billing'])
            ->orderBy('destination')
            ->lockForUpdate()
            ->get()
            ->keyBy('destination');

        $activation = $deliveries->get('activation');
        $billing = $deliveries->get('billing');
        $activationStatus = $activation?->status?->value;
        $billingStatus = $billing?->status?->value;
        $activationMessagePresent = is_int($activation?->telegram_message_id)
            && $activation->telegram_message_id > 0;

        return new ActivationDispatchReadiness(
            ready: $activationStatus === ActivationDeliveryStatus::Sent->value
                && $billingStatus === ActivationDeliveryStatus::Sent->value
                && $activationMessagePresent,
            activationStatus: $activationStatus,
            billingStatus: $billingStatus,
            activationMessagePresent: $activationMessagePresent,
        );
    }
}
