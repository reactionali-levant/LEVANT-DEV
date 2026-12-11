<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use App\Modules\Accounts\Enums\ServiceStatus;

/**
 * What a provider write WOULD change on one account, decided on a locked row.
 *
 * Produced by `ProviderDetailsWriter` for both of its callers-in-waiting: a
 * live write applies exactly this plan, and a shadow sync reports exactly this
 * plan without applying it. One decision, so shadow can never promise a
 * change the live path would not make.
 *
 * Only real changes appear. A value the row already holds — in any spelling
 * the writer treats as the same — is absent from `columns` and from `changes`.
 */
final readonly class ProviderWritePlan
{
    /**
     * @param  array<string,mixed>  $columns  the plain columns to fill, canonical
     * @param  array<string,array{from:mixed,to:mixed}>  $changes  every changed field, status included
     */
    public function __construct(
        public array $columns,
        public ?ServiceStatus $transition,
        public array $changes,
    ) {}

    public function isEmpty(): bool
    {
        return $this->changes === [];
    }

    /** @return list<string> */
    public function changedFields(): array
    {
        return array_keys($this->changes);
    }
}
