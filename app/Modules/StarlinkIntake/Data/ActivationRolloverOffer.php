<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Data;

/**
 * Whether «خذ التالي» may be offered to the supplier who just chose «الايميل
 * مستخدم», and for which open failure prompt. Advisory: the press re-checks
 * everything under the locks.
 */
final readonly class ActivationRolloverOffer
{
    public function __construct(
        public string $status,
        public ?int $promptId = null,
        public ?string $email = null,
    ) {}

    public function available(): bool
    {
        return $this->status === 'available' && $this->promptId !== null;
    }
}
