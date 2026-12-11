<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Data;

final readonly class ActivationDispatchReadiness
{
    public function __construct(
        public bool $ready,
        public ?string $activationStatus,
        public ?string $billingStatus,
        public bool $activationMessagePresent,
    ) {}

    /** @return array{activation_status:?string,billing_status:?string,activation_message_present:bool} */
    public function auditMetadata(): array
    {
        return [
            'activation_status' => $this->activationStatus,
            'billing_status' => $this->billingStatus,
            'activation_message_present' => $this->activationMessagePresent,
        ];
    }
}
