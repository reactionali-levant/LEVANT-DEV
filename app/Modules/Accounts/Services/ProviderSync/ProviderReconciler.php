<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderSync;

use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\DeviceIdentityResolver;

/**
 * Does the account the company login names hold the device Starlink shows?
 *
 * ## Across the whole estate
 *
 * Every lookup here runs over EVERY account row, never the actor's scope.
 * Scope decides what somebody may operate and what they may be told; it must
 * not decide whether a serial is already registered somewhere, or a device
 * held by an account the employee cannot see would read as "free" and be
 * written onto a second account. Redacting what an actor is TOLD is the
 * renderer's job.
 *
 * ## The order, and why it is this order
 *
 *     alias missing / ambiguous       nothing names an account
 *     the device names two accounts   DEVICE_IDENTITY_CONFLICT
 *     alias number absent in LEVANT   NUMBER_MISMATCH if the device is registered
 *                                     elsewhere, else ACCOUNT_NOT_FOUND
 *     device registered on another    NUMBER_COLLISION
 *     ACC held by another account     IDENTIFIER_CONFLICT
 *     serial type != stored type      DEVICE_TYPE_CONFLICT
 *     activation running              ACTIVATION_IN_PROGRESS
 *     a known device, none of whose   PHYSICAL_DEVICE_MISMATCH
 *       identifiers Starlink shows
 *     otherwise                       proceed — the writer's plan decides
 *                                     EXACT_MATCH or SAFE_PROVIDER_UPDATE
 *
 * The number is the alias's and only the alias's: `271` and `M271` are looked
 * up as the exact strings they are, and a device registered under another
 * number is a case for review — never a renumber, never a second account.
 *
 * It writes nothing. Callers hold the locks and apply the verdict.
 */
final readonly class ProviderReconciler
{
    public function __construct(private DeviceIdentityResolver $devices) {}

    /**
     * Every account the verdict could rest on, ascending — the rows a caller
     * locks, in the order that cannot deadlock against another sync.
     *
     * @return list<int>
     */
    public function candidateIds(ProviderSyncFacts $facts): array
    {
        $ids = [];

        $number = $facts->alias->accountNumber();
        if ($number !== null) {
            $target = StarlinkAccount::query()->where('account_number', $number)->value('id');
            if ($target !== null) {
                $ids[] = (int) $target;
            }
        }

        if ($facts->device->hasEvidence()) {
            $resolution = $this->devices->resolve(StarlinkAccount::query(), $facts->device);
            foreach ($resolution->ownersByColumn as $owner) {
                $ids[] = $owner;
            }
        }

        $accOwner = $this->accOwner($facts->accountReference);
        if ($accOwner !== null) {
            $ids[] = $accOwner;
        }

        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }

    public function decide(ProviderSyncFacts $facts): ProviderReconciliation
    {
        if ($facts->blockingOutcome !== null) {
            return new ProviderReconciliation($facts->blockingOutcome, null, [], ['reason' => $facts->blockingReason]);
        }

        if ($facts->alias->status === CompanyAliasResolution::AMBIGUOUS) {
            return new ProviderReconciliation(ProviderSyncOutcome::ALIAS_AMBIGUOUS, null, [], [
                'candidate_numbers' => $facts->alias->candidateNumbers,
            ]);
        }
        if (! $facts->alias->isResolved()) {
            return new ProviderReconciliation(ProviderSyncOutcome::ALIAS_MISSING, null);
        }

        $number = (string) $facts->alias->accountNumber();
        $target = StarlinkAccount::query()->where('account_number', $number)->first();

        $owners = [];
        $registeredOn = null;
        if ($facts->device->hasEvidence()) {
            $resolution = $this->devices->resolve(StarlinkAccount::query(), $facts->device);
            $owners = $resolution->ownersByColumn;

            if ($resolution->reason === DeviceIdentityResolver::CONFLICT) {
                return new ProviderReconciliation(
                    ProviderSyncOutcome::DEVICE_IDENTITY_CONFLICT,
                    $target,
                    $this->others($owners, $target),
                    ['identifier_owners' => $owners],
                );
            }

            $registeredOn = $resolution->account;
        }

        if ($target === null) {
            return $registeredOn !== null
                ? new ProviderReconciliation(ProviderSyncOutcome::NUMBER_MISMATCH, null, [(int) $registeredOn->getKey()], [
                    'identifier_owners' => $owners,
                ])
                : new ProviderReconciliation(ProviderSyncOutcome::ACCOUNT_NOT_FOUND, null);
        }

        if ($registeredOn !== null && ! $registeredOn->is($target)) {
            return new ProviderReconciliation(ProviderSyncOutcome::NUMBER_COLLISION, $target, [(int) $registeredOn->getKey()], [
                'identifier_owners' => $owners,
            ]);
        }

        $accOwner = $this->accOwner($facts->accountReference);
        if ($accOwner !== null && $accOwner !== (int) $target->getKey()) {
            return new ProviderReconciliation(ProviderSyncOutcome::IDENTIFIER_CONFLICT, $target, [$accOwner], [
                'column' => 'acc_number',
                'identifier_owners' => ['acc_number' => $accOwner],
            ]);
        }

        $stored = $target->device_type instanceof DeviceType ? $target->device_type : DeviceType::tryFrom((string) $target->device_type);
        if ($facts->detectedDeviceType !== null && $stored !== null && $facts->detectedDeviceType !== $stored) {
            return new ProviderReconciliation(ProviderSyncOutcome::DEVICE_TYPE_CONFLICT, $target, [], [
                'detected_device_type' => $facts->detectedDeviceType->value,
                'stored_device_type' => $stored->value,
            ]);
        }

        if ($target->activeActivationJob()->exists()) {
            return new ProviderReconciliation(ProviderSyncOutcome::ACTIVATION_IN_PROGRESS, $target);
        }

        /*
         * A known device that Starlink does not show.
         *
         * The account already carries physical identity, and not ONE of the
         * incoming serial, KIT and UT positively matches it (none matches any
         * other account either — those refused above). That is a different
         * dish, or stale data on one side, and nothing here can tell which.
         * This used to proceed with an `identifiers_replaced` warning, which
         * let a sync overwrite a device's whole identity on the company
         * login's word alone; it is now refused whole and kept for review.
         *
         * What stays safe: an account with no physical identity yet is
         * populated, and an account matched on ANY one identifier has its
         * stale others refreshed — that positive match is what proves it is
         * the same device. ACC is not physical identity and follows the dish.
         */
        $stored = $this->storedPhysicalColumns($target);
        if ($facts->device->hasEvidence() && $owners === [] && $stored !== []) {
            return new ProviderReconciliation(ProviderSyncOutcome::PHYSICAL_DEVICE_MISMATCH, $target, [], [
                'stored_columns' => $stored,
            ]);
        }

        return new ProviderReconciliation(
            ProviderReconciliation::PROCEED,
            $target,
            [],
            ['identifier_owners' => $owners],
        );
    }

    /**
     * The physical identifier columns this account already fills — names only.
     *
     * @return list<string>
     */
    private function storedPhysicalColumns(StarlinkAccount $target): array
    {
        return array_values(array_filter(
            ['serial_number', 'kit_number', 'ut_number'],
            static fn (string $column): bool => trim((string) $target->getAttribute($column)) !== '',
        ));
    }

    /**
     * @param  array<string,int>  $owners
     * @return list<int>
     */
    private function others(array $owners, ?StarlinkAccount $target): array
    {
        $ids = array_values(array_unique(array_values($owners)));
        if ($target !== null) {
            $ids = array_values(array_filter($ids, static fn (int $id): bool => $id !== (int) $target->getKey()));
        }

        return $ids;
    }

    /** The account holding this ACC, estate-wide. Supplementary evidence, never identity. */
    private function accOwner(?string $acc): ?int
    {
        if ($acc === null || trim($acc) === '') {
            return null;
        }

        $id = StarlinkAccount::query()->whereRaw('LOWER(acc_number) = ?', [mb_strtolower(trim($acc))])->value('id');

        return $id === null ? null : (int) $id;
    }
}
