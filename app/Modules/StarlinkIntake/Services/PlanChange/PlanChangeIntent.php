<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\PlanChange;

use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\ValueObjects\AccountPackage;

/**
 * Immutable request identity: distinct commercial plan IDs and frozen labels
 * in dynamic mode; the exact two-package payload remains the legacy contract.
 * Provider SKUs and prices are validated separately, never inferred from GB.
 *
 * One more shape (owner, 2026-10-31): a change of a data-block plan's monthly
 * blocks keeps the SAME plan and names two distinct configurations — the one
 * the account was sold (its quote) and the one requested. It is never a
 * plan change between two plans, and a plan id repeated without both
 * configurations is no intent at all.
 */
final readonly class PlanChangeIntent
{
    /** The intake's words for the two packages. */
    public const LABELS = [
        AccountPackage::ONE_HUNDRED_GB => 'باقة 100 GB',
        AccountPackage::UNLIMITED => 'الباقة المفتوحة',
    ];

    /** The one move each package has. */
    private const TARGETS = [
        AccountPackage::ONE_HUNDRED_GB => AccountPackage::UNLIMITED,
        AccountPackage::UNLIMITED => AccountPackage::ONE_HUNDRED_GB,
    ];

    private function __construct(
        public ?string $currentPackage,
        public ?string $targetPackage,
        public ?int $currentPlanId = null,
        public ?int $targetPlanId = null,
        private ?string $currentName = null,
        private ?string $targetName = null,
        public ?int $currentConfigurationId = null,
        public ?int $targetConfigurationId = null,
    ) {}

    /** Commercial identity is the plan ID, never its allowance or selling price. */
    public static function commercial(CommercialPlan $current, CommercialPlan $target): ?self
    {
        return $current->id === $target->id ? null : new self(
            null, null, (int) $current->id, (int) $target->id, $current->name_ar, $target->name_ar,
        );
    }

    /**
     * Another set of monthly blocks on the account's own data-block plan:
     * from the configuration it was sold to another one of the same plan.
     */
    public static function configurationChange(CommercialPlan $plan, int $currentConfigurationId, string $currentName, int $targetConfigurationId, string $targetName): ?self
    {
        return ! $plan->hasDataBlocks() || $currentConfigurationId === $targetConfigurationId ? null : new self(
            null, null, (int) $plan->id, (int) $plan->id, $currentName, $targetName, $currentConfigurationId, $targetConfigurationId,
        );
    }

    public function isCommercial(): bool
    {
        return $this->targetPlanId !== null;
    }

    public function isConfigurationChange(): bool
    {
        return $this->targetConfigurationId !== null && $this->currentPlanId === $this->targetPlanId;
    }

    /** The change away from a known package, or null for anything else. */
    public static function from(string $currentPackage): ?self
    {
        $target = self::TARGETS[$currentPackage] ?? null;

        return $target === null ? null : new self($currentPackage, $target);
    }

    /**
     * The intent a stored request carries, or null when the payload is not a
     * well-formed plan change — a missing key, an unknown value, or a pair
     * that is not the one move its current package has.
     */
    public static function fromPayload(mixed $payload): ?self
    {
        if (! is_array($payload)) {
            return null;
        }
        if (array_key_exists('current_plan_id', $payload) || array_key_exists('target_plan_id', $payload)) {
            $currentId = $payload['current_plan_id'] ?? null;
            $targetId = $payload['target_plan_id'] ?? null;
            $currentName = $payload['current_plan_name'] ?? null;
            $targetName = $payload['target_plan_name'] ?? null;
            $currentConfiguration = $payload['current_configuration_id'] ?? null;
            $targetConfiguration = $payload['target_configuration_id'] ?? null;
            $sameConfiguration = $currentId === $targetId;
            if (! is_int($currentId) || $currentId < 1 || ! is_int($targetId) || $targetId < 1
                || ! is_string($currentName) || trim($currentName) === '' || ! is_string($targetName) || trim($targetName) === ''
                || isset($payload['current_package']) || isset($payload['target_package'])
                || (isset($payload['commercial_selection']) && ($payload['commercial_selection']['plan_id'] ?? null) !== $targetId)) {
                return null;
            }
            // Two plans: no configuration ids. One plan: both, distinct, and
            // — where the payload carries its selection — the selection is the
            // target configuration. `payload()` itself carries none: the
            // intent alone (a Telegram review, an execution's snapshot, a
            // manual completion) must read back as itself.
            if (! $sameConfiguration) {
                return $currentConfiguration === null && $targetConfiguration === null
                    ? new self(null, null, $currentId, $targetId, $currentName, $targetName)
                    : null;
            }
            if (! is_int($currentConfiguration) || $currentConfiguration < 1 || ! is_int($targetConfiguration) || $targetConfiguration < 1
                || $currentConfiguration === $targetConfiguration
                || (isset($payload['commercial_selection']) && ($payload['commercial_selection']['configuration_id'] ?? null) !== $targetConfiguration)) {
                return null;
            }

            return new self(null, null, $currentId, $targetId, $currentName, $targetName, $currentConfiguration, $targetConfiguration);
        }
        $current = $payload['current_package'] ?? null;
        $target = $payload['target_package'] ?? null;
        if (! is_string($current) || ! is_string($target)) {
            return null;
        }
        $intent = self::from($current);

        return $intent !== null && $intent->targetPackage === $target ? $intent : null;
    }

    /** The intake's words for a raw package value, or null for an unknown one. */
    public static function labelOf(?string $package): ?string
    {
        return self::LABELS[(string) $package] ?? null;
    }

    public function currentLabel(): string
    {
        return $this->currentName ?? self::LABELS[$this->currentPackage];
    }

    public function targetLabel(): string
    {
        return $this->targetName ?? self::LABELS[$this->targetPackage];
    }

    /** @return array<string,int|string> */
    public function payload(): array
    {
        if ($this->isCommercial()) {
            return [
                'current_plan_id' => $this->currentPlanId, 'target_plan_id' => $this->targetPlanId,
                'current_plan_name' => $this->currentName, 'target_plan_name' => $this->targetName,
                ...($this->isConfigurationChange() ? [
                    'current_configuration_id' => $this->currentConfigurationId,
                    'target_configuration_id' => $this->targetConfigurationId,
                ] : []),
            ];
        }

        return [
            'current_package' => $this->currentPackage,
            'target_package' => $this->targetPackage,
        ];
    }

    public function equals(self $other): bool
    {
        return $this->currentPackage === $other->currentPackage
            && $this->targetPackage === $other->targetPackage
            && $this->currentPlanId === $other->currentPlanId
            && $this->targetPlanId === $other->targetPlanId
            && $this->currentConfigurationId === $other->currentConfigurationId
            && $this->targetConfigurationId === $other->targetConfigurationId;
    }
}
